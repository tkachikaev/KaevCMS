<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Contracts\WalletGateway;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Wallet\WalletSource;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\RoutablePaymentProvider;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Data\VerifiedReceiptEnvelope;
use KaevCMS\Modules\Donations\Exceptions\InvalidPaymentSignature;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Models\PayPalAttempt;
use LogicException;
use RuntimeException;

/**
 * Durable verification + single-effect settlement. Trusted callback/credit
 * guards are independent of the database switch that closes new checkout.
 * No HTTP parameter is an authority for recipient, price, wallet or source.
 */
final class DonationPaymentSettlements
{
    public function __construct(
        private readonly DonationProviderRegistry $registry,
        private readonly DonationProviderSettings $providerSettings,
        private readonly WalletGateway $wallets,
        private readonly AuditLogger $audit,
    ) {}

    public function receive(ProviderCallback $callback, string $providerCode = 'yoomoney'): string
    {
        if (strlen($callback->rawBody) < 1 || strlen($callback->rawBody) > 16384) {
            throw new InvalidArgumentException('Invalid signed notification.');
        }
        // The endpoint supplies the installed provider code. Never infer the
        // driver class from a request parameter or unverified callback field.
        $driver = $this->registry->get($providerCode);
        if (! $driver instanceof RoutablePaymentProvider) {
            throw new InvalidArgumentException('Provider has no reviewed payment callback contract.');
        }
        $reference = $driver->referenceFromCallback($callback); // UNTRUSTED routing hint
        $preparation = DonationPaymentPreparation::query()->where('provider_code', $providerCode)
            ->where('provider_label', $reference)->first();
        if ($preparation === null) {
            throw new InvalidArgumentException('Unknown payment reference.');
        }
        $verified = null;
        // One current key, then only bounded historical keys eligible for this
        // preparation. Do not fall back after malformed payload/amount/label.
        foreach ($this->providerSettings->notificationVerificationCredentials($preparation) as $credentials) {
            try {
                $verified = $driver->verifyCallback($callback, $credentials, (string) $preparation->mode);
                break;
            } catch (InvalidPaymentSignature) {
                // Only invalid signatures may try the bounded retired keys.
                // Invalid amounts, malformed payloads and references must fail closed.
            }
        }
        if ($verified === null) {
            throw new InvalidPaymentSignature('Invalid payment signature.');
        }

        return $this->record($preparation, $verified, $callback->rawBody);
    }

    /** Called ONLY with a verified PayPal API capture, never with browser or unverified webhook data.
     * The verifying service must first confirm original order, payee, amount and capture ID.
     */
    public function recordVerifiedPayPal(PayPalAttempt $attempt, VerifiedPayment $payment): string
    {
        if ($attempt->purpose !== 'player' || $attempt->environment !== 'live'
            || $attempt->order_id === null || $attempt->preparation_id === null
            || $attempt->paypal_order_id === null || $attempt->paypal_capture_id === null
            || $attempt->paypal_capture_id !== $payment->providerPaymentId
            || $attempt->currency_code !== $payment->currencyCode
            || (int) $attempt->gross_amount_minor !== $payment->amountMinor
            || $payment->status !== 'received_unsettled' || $payment->environment !== 'live'
            || $payment->testNotification) {
            throw new InvalidArgumentException('PayPal receipt does not match verified attempt.');
        }
        $preparation = DonationPaymentPreparation::query()->whereKey($attempt->preparation_id)->firstOrFail();
        if ($preparation->provider_code !== 'paypal' || $preparation->mode !== 'live'
            || (int) $preparation->order_id !== (int) $attempt->order_id) {
            throw new InvalidArgumentException('PayPal receipt has no live preparation.');
        }
        // Authentication is via the verified remote order+capture, not raw event fields.
        $evidence = 'paypal-api-verified:'.$attempt->paypal_order_id.':'.$attempt->paypal_capture_id;

        return $this->record($preparation, $payment, $evidence);
    }

    /** Re-verifies encrypted originals before activating any retained evidence. */
    public function retryPending(int $limit = 50): int
    {
        if (config('donation-payments.credits_enabled') !== true || config('wallet.enabled_sources.donations') !== true) {
            return 0;
        }
        $ids = DB::table('module_donation_payment_receipts')
            ->where('status', 'pending')->orderBy('id')->limit(max(1, min(200, $limit)))->pluck('id');
        $completed = 0;
        foreach ($ids as $id) {
            $receipt = DB::table('module_donation_payment_receipts')->where('id', $id)->first();
            if ($receipt === null || $receipt->status !== 'pending') {
                continue;
            }
            try {
                $body = Crypt::decryptString($receipt->encrypted_notification);
                $envelope = VerifiedReceiptEnvelope::restore($body);
                if ($envelope === null) {
                    // Legacy C3/C4 receipts only carried the signed original. They
                    // still need a currently eligible provider key to be verified.
                    if ($receipt->provider_code !== 'yoomoney') {
                        throw new InvalidArgumentException('Unsupported legacy receipt provider.');
                    }
                    $result = $this->receive(new ProviderCallback($body, [], ''), 'yoomoney');
                } else {
                    // The original callback was already verified before we stored
                    // this authenticated Laravel-Crypt envelope. Rotating the
                    // provider's HMAC key cannot erase that historical evidence.
                    // Bind it to the exact existing receipt; never trust an
                    // unsigned provider-history candidate for this path.
                    $verified = $envelope['verified'];
                    if ($receipt->provider_code !== $envelope['providerCode']
                        || $receipt->provider_payment_id !== $verified->providerPaymentId
                        || $receipt->currency_code !== $verified->currencyCode
                        || (int) $receipt->payer_amount_minor !== $verified->amountMinor
                        || ($receipt->received_amount_minor === null ? null : (int) $receipt->received_amount_minor) !== $verified->receivedAmountMinor
                        || ($receipt->received_currency_code ?? null) !== $verified->receivedCurrencyCode
                        || ($receipt->fee_amount_minor === null ? null : (int) $receipt->fee_amount_minor) !== $verified->feeAmountMinor
                        || ($receipt->fee_currency_code ?? null) !== $verified->feeCurrencyCode
                        || ! hash_equals((string) $receipt->notification_sha256,
                            VerifiedReceiptEnvelope::fingerprint($verified))) {
                        throw new InvalidArgumentException('Stored payment evidence mismatch.');
                    }
                    $preparation = DonationPaymentPreparation::query()->whereKey($receipt->preparation_id)->firstOrFail();
                    $driver = $this->registry->get((string) $receipt->provider_code);
                    if (! $driver instanceof RoutablePaymentProvider
                        || (int) $preparation->order_id !== (int) $receipt->order_id
                        || $preparation->provider_code !== $receipt->provider_code
                        || $preparation->provider_label !== $driver->referenceForOrder($verified->orderUuid)) {
                        throw new InvalidArgumentException('Stored payment reference mismatch.');
                    }
                    $result = match ($receipt->provider_code) {
                        'enot' => app(EnotPaymentVerification::class)->recover($verified->orderUuid),
                        'lava' => app(LavaPaymentVerification::class)->recover($verified->orderUuid),
                        'primepayments' => app(PrimePaymentsVerification::class)->recover($verified->orderUuid),
                        'pally' => app(PallyVerification::class)->recover($verified->orderUuid, $verified->providerPaymentId),
                        'antilopay' => app(AntilopayVerification::class)->recover($verified->orderUuid, $verified->providerPaymentId),
                        'betatransfer' => app(BetaTransferVerification::class)->recover($verified->orderUuid, $verified->providerPaymentId),
                        default => $this->record($preparation, $verified, $envelope['rawBody']),
                    };
                }
                if ($result === 'credited') {
                    $completed++;
                }
            } catch (\Throwable) {
                // Preserve evidence, report unprocessed count; never trust a stale
                // receipt without rechecking its authenticated original.
                continue;
            }
        }

        return $completed;
    }

    /**
     * Operator-initiated recovery when SCI callbacks were lost. This must only
     * be called by an authorized administrative action, never from a public
     * user-supplied order UUID. All financial data comes from the locked,
     * immutable CMS order and from FreeKassa's authenticated merchant API.
     * An API outage or ambiguous response cannot create payment evidence.
     */
    public function recoverFreeKassaByApi(string $orderUuid): string
    {
        if (! preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D', $orderUuid)) {
            throw new InvalidArgumentException('Invalid recovery order UUID.');
        }
        $order = DonationOrder::query()->where('order_uuid', $orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()
            ->where('order_id', $order->getKey())->where('provider_code', 'freekassa')->firstOrFail();
        if ($preparation->mode !== 'live' || $preparation->provider_label !== $orderUuid
            || $preparation->currency_code !== $order->currency_code
            || (int) $preparation->payer_amount_minor !== (int) $order->total_minor
            || (int) $order->exponent !== 2 || (int) $order->total_minor < 1
            || $order->status === 'credited') {
            throw new LogicException('Order is not eligible for FreeKassa API recovery.');
        }
        // This may succeed after the provider is disabled for NEW purchases.
        // Use currently valid encrypted API credentials and fail closed if gone.
        $credentials = $this->providerSettings->credentialsForDriver('freekassa');
        if (! preg_match('/\A[1-9][0-9]{0,17}\z/D', $credentials['merchant_id'] ?? '')
            || ! is_string($credentials['api_key'] ?? null) || strlen($credentials['api_key']) < 8) {
            throw new LogicException('FreeKassa merchant API credentials are unavailable.');
        }
        $canonicalId = app(FreeKassaOrderApi::class)->assertPaid(
            $credentials['merchant_id'], $credentials['api_key'], $orderUuid, null,
            (int) $order->total_minor, (string) $order->currency_code,
        );
        $verified = new VerifiedPayment(
            orderUuid: $orderUuid,
            providerPaymentId: $canonicalId,
            status: 'received_unsettled',
            currencyCode: (string) $order->currency_code,
            amountMinor: (int) $order->total_minor,
            receivedAmountMinor: (int) $order->total_minor,
            testNotification: false,
            environment: 'live',
        );

        // This is explicitly API-confirmed evidence, NOT a forged SCI callback.
        // Its encrypted v2 receipt can still be replayed by retryPending().
        return $this->record($preparation, $verified, 'freekassa-api-recovery:'.$orderUuid.':'.$canonicalId);
    }

    /** Called only by the authenticated ENOT merchant API recovery service. */
    public function recordVerifiedEnot(VerifiedPayment $payment): string
    {
        $order = DonationOrder::query()->where('order_uuid', $payment->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'enot')->firstOrFail();
        if ($preparation->mode !== 'live' || $payment->status !== 'received_unsettled'
            || $payment->testNotification || $payment->environment !== 'live') {
            throw new InvalidArgumentException('Invalid ENOT recovery evidence.');
        }

        return $this->record($preparation, $payment, 'enot-api-verified:'.$payment->providerPaymentId);
    }

    /** Called only by the authenticated LAVA merchant API recovery service. */
    public function recordVerifiedLava(VerifiedPayment $payment): string
    {
        $order = DonationOrder::query()->where('order_uuid', $payment->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'lava')->firstOrFail();
        if ($preparation->mode !== 'live' || $payment->status !== 'received_unsettled'
            || $payment->testNotification || $payment->environment !== 'live') {
            throw new InvalidArgumentException('Invalid LAVA recovery evidence.');
        }

        return $this->record($preparation, $payment, 'lava-api-verified:'.$payment->providerPaymentId);
    }

    /** Called only by the authenticated PrimePayments merchant API verifier.
     * @param  array<string,string>  $credentials
     */
    public function recordVerifiedPrimePayments(VerifiedPayment $payment, array $credentials, bool $apiCurrencyConfirmed): string
    {
        $order = DonationOrder::query()->where('order_uuid', $payment->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'primepayments')->firstOrFail();
        if ($preparation->mode !== 'live' || $payment->status !== 'received_unsettled'
            || $payment->testNotification || $payment->environment !== 'live' || ! PrimePaymentsInvoiceApi::supportsCurrency($payment->currencyCode)
            || $payment->currencyCode !== $order->currency_code) {
            throw new InvalidArgumentException('Invalid PrimePayments recovery evidence.');
        }

        return $this->record($preparation, $payment, 'primepayments-api-verified:'.$payment->providerPaymentId, $credentials, $apiCurrencyConfirmed);
    }

    /** @param array<string,string> $credentials */
    public function recordVerifiedPally(VerifiedPayment $payment, array $credentials, string $billId, bool $releaseHold = false): string
    {
        $order = DonationOrder::query()->where('order_uuid', $payment->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'pally')->firstOrFail();
        if ($preparation->mode !== 'live' || $payment->status !== 'received_unsettled'
            || $payment->testNotification || $payment->environment !== 'live' || ! PallyInvoiceApi::supportsCurrency($payment->currencyCode)
            || $payment->currencyCode !== $order->currency_code) {
            throw new InvalidArgumentException('Invalid Pally recovery evidence.');
        }

        return $this->record($preparation, $payment, 'pally-api-verified:'.$billId.':'.$payment->providerPaymentId,
            pallyCredentials: $credentials, pallyBillId: $billId, pallyReleaseHold: $releaseHold);
    }

    /** @param array<string,string> $credentials */
    public function recordVerifiedAntilopay(VerifiedPayment $payment, array $credentials): string
    {
        $order = DonationOrder::query()->where('order_uuid', $payment->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'antilopay')->firstOrFail();
        if ($preparation->mode !== 'live' || $payment->status !== 'received_unsettled'
            || $payment->testNotification || $payment->environment !== 'live' || $payment->currencyCode !== 'RUB') {
            throw new InvalidArgumentException('Invalid Antilopay recovery evidence.');
        }

        return $this->record($preparation, $payment, 'antilopay-api-verified:'.$payment->providerPaymentId,
            antilopayCredentials: $credentials);
    }

    /** @param array<string,string> $credentials */
    public function recordVerifiedBetaTransfer(VerifiedPayment $payment, array $credentials): string
    {
        $order = DonationOrder::query()->where('order_uuid', $payment->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'betatransfer')->firstOrFail();
        if ($preparation->mode !== 'live' || $payment->status !== 'received_unsettled'
            || $payment->testNotification || $payment->environment !== 'live') {
            throw new InvalidArgumentException('Invalid BetaTransfer recovery evidence.');
        }

        return $this->record($preparation, $payment, 'betatransfer-api-verified:'.$payment->providerPaymentId,
            betaTransferCredentials: $credentials);
    }

    /** @param array<string,string>|null $primePaymentsCredentials
     * @param  array<string,string>|null  $pallyCredentials
     * @param  array<string,string>|null  $antilopayCredentials
     * @param  array<string,string>|null  $betaTransferCredentials
     */
    private function record(DonationPaymentPreparation $initialPreparation, VerifiedPayment $verified, string $rawBody, ?array $primePaymentsCredentials = null, bool $primePaymentsApiCurrencyConfirmed = false, ?array $pallyCredentials = null, ?string $pallyBillId = null, bool $pallyReleaseHold = false, ?array $antilopayCredentials = null, ?array $betaTransferCredentials = null): string
    {
        $providerCode = (string) $initialPreparation->provider_code;
        $driver = $this->registry->get($providerCode);
        if (! $driver instanceof RoutablePaymentProvider) {
            throw new InvalidArgumentException('Unreviewed payment provider.');
        }
        $hash = VerifiedReceiptEnvelope::fingerprint($verified);
        $candidate = DonationOrder::query()->whereKey($initialPreparation->order_id)->first();
        if ($candidate === null) {
            throw new InvalidArgumentException('Unknown payment reference.');
        }

        return DB::transaction(function () use ($initialPreparation, $verified, $hash, $candidate, $rawBody, $providerCode, $driver, $primePaymentsCredentials, $primePaymentsApiCurrencyConfirmed, $pallyCredentials, $pallyBillId, $pallyReleaseHold, $antilopayCredentials, $betaTransferCredentials): string {
            // Same lock ordering as core Wallet: user -> optional settings -> order -> provider event -> wallet.
            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            if (in_array($providerCode, ['lava', 'primepayments', 'pally', 'antilopay', 'betatransfer'], true)) {
                DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            }
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $preparation = DonationPaymentPreparation::query()->whereKey($initialPreparation->id)->firstOrFail();
            if ((int) $preparation->order_id !== (int) $order->id
                || $preparation->provider_code !== $providerCode
                || $preparation->provider_label !== $driver->referenceForOrder($verified->orderUuid)
                || $order->order_uuid !== $verified->orderUuid) {
                throw new InvalidArgumentException('Mismatched payment reference.');
            }
            $enotRefundNotified = false;
            if ($providerCode === 'enot') {
                $attempt = DB::table('module_donation_enot_attempts')->where('preparation_id', $preparation->id)
                    ->lockForUpdate()->first();
                if ($attempt === null || $attempt->order_uuid !== $order->order_uuid
                    || (int) $attempt->amount_minor !== $order->total_minor
                    || $attempt->currency_code !== $order->currency_code
                    || $verified->amountMinor !== $order->total_minor || $verified->currencyCode !== $order->currency_code
                    || ! Str::isUuid($verified->providerPaymentId)
                    || ($attempt->invoice_id !== null && $attempt->invoice_id !== $verified->providerPaymentId)
                    || ! in_array($attempt->status, ['creating', 'create_unknown', 'created', 'confirmed', 'refund_notified', 'closed'], true)) {
                    throw new InvalidArgumentException('ENOT settlement has no matching attempt.');
                }
                $enotRefundNotified = $attempt->status === 'refund_notified';
                if (! $enotRefundNotified && $attempt->status !== 'confirmed') {
                    DB::table('module_donation_enot_attempts')->where('id', $attempt->id)->update([
                        'status' => 'confirmed', 'invoice_id' => $verified->providerPaymentId, 'updated_at' => now(),
                    ]);
                }
            }
            $lavaRefundNotified = false;
            if ($providerCode === 'lava') {
                $attempt = DB::table('module_donation_lava_attempts')->where('preparation_id', $preparation->id)
                    ->lockForUpdate()->first();
                if ($attempt === null || $attempt->order_uuid !== $order->order_uuid
                    || $attempt->shop_id !== strtolower($this->providerSettings->credentialsForDriver('lava')['shop_id'] ?? '')
                    || $preparation->mode !== 'live' || $preparation->checkout_method !== 'GET'
                    || $order->currency_code !== 'RUB' || $order->exponent !== 2
                    || (int) $attempt->amount_minor !== $order->total_minor
                    || $attempt->currency_code !== $order->currency_code
                    || $verified->amountMinor !== $order->total_minor || $verified->currencyCode !== $order->currency_code
                    || ! Str::isUuid($verified->providerPaymentId)
                    || ($attempt->invoice_id !== null && $attempt->invoice_id !== $verified->providerPaymentId)
                    || ! in_array($attempt->status, ['creating', 'create_unknown', 'created', 'confirmed', 'refund_notified', 'closed'], true)) {
                    throw new InvalidArgumentException('LAVA settlement has no matching attempt.');
                }
                $lavaRefundNotified = $attempt->status === 'refund_notified';
                if (! $lavaRefundNotified && $attempt->status !== 'confirmed') {
                    DB::table('module_donation_lava_attempts')->where('id', $attempt->id)->update([
                        'status' => 'confirmed', 'invoice_id' => $verified->providerPaymentId, 'updated_at' => now(),
                    ]);
                }
            }
            $primeRefundNotified = false;
            if ($providerCode === 'primepayments') {
                $attempt = DB::table('module_donation_primepayments_attempts')->where('preparation_id', $preparation->id)
                    ->lockForUpdate()->first();
                if ($primePaymentsCredentials === null || config('donation-payments.callbacks_enabled') !== true
                    || $this->providerSettings->credentialsForDriver('primepayments') !== $primePaymentsCredentials
                    || $attempt === null || $attempt->project_id !== ($primePaymentsCredentials['project_id'] ?? '')
                    || $attempt->order_uuid !== $order->order_uuid || $preparation->mode !== 'live'
                    || $preparation->checkout_method !== 'GET' || $order->exponent !== 2
                    || ! PrimePaymentsInvoiceApi::supportsCurrency($order->currency_code) || $preparation->currency_code !== $order->currency_code
                    || $attempt->currency_code !== $order->currency_code || (int) $attempt->amount_minor !== $order->total_minor
                    || $preparation->payer_amount_minor !== $order->total_minor || $verified->amountMinor !== $order->total_minor
                    || $verified->currencyCode !== $order->currency_code || PrimePaymentsInvoiceApi::canonicalId($verified->providerPaymentId) !== $verified->providerPaymentId
                    || $attempt->provider_order_id !== $verified->providerPaymentId
                    || (! $primePaymentsApiCurrencyConfirmed && ! in_array($attempt->signed_create_confirmed ?? false, [true, 1, '1'], true))
                    || ! in_array($attempt->status, ['created_unverified', 'created', 'currency_unverified', 'confirmed', 'closed', 'refund_notified'], true)) {
                    throw new InvalidArgumentException('PrimePayments settlement has no matching attempt.');
                }
                $primeRefundNotified = $attempt->status === 'refund_notified';
                if (! $primeRefundNotified && $attempt->status !== 'confirmed') {
                    DB::table('module_donation_primepayments_attempts')->where('id', $attempt->id)->update([
                        'status' => 'confirmed', 'updated_at' => now(),
                    ]);
                }
            }
            if ($providerCode === 'betatransfer') {
                $attempt = DB::table('module_donation_betatransfer_attempts')->where('preparation_id', $preparation->id)->lockForUpdate()->first();
                if ($betaTransferCredentials === null || config('donation-payments.callbacks_enabled') !== true
                    || $this->providerSettings->credentialsForDriver('betatransfer') !== $betaTransferCredentials
                    || $attempt === null || $attempt->merchant_key_hash !== hash('sha256', $betaTransferCredentials['api_key'])
                    || $attempt->payment_id !== $verified->providerPaymentId || ! BetaTransferInvoiceApi::validId($verified->providerPaymentId)
                    || (Schema::hasTable('module_donation_betatransfer_admin_tests')
                        && DB::table('module_donation_betatransfer_admin_tests')->where('payment_id', $verified->providerPaymentId)->exists())
                    || $attempt->order_uuid !== $order->order_uuid || $attempt->merchant_reference !== $preparation->provider_label
                    || $preparation->mode !== 'live' || $preparation->checkout_method !== 'GET'
                    || $attempt->currency_code !== $order->currency_code || $verified->currencyCode !== $order->currency_code
                    || $preparation->currency_code !== $order->currency_code || (int) $attempt->currency_exponent !== $order->exponent
                    || (int) $attempt->amount_minor !== $order->total_minor || $preparation->payer_amount_minor !== $order->total_minor
                    || $verified->amountMinor !== $order->total_minor || $attempt->remote_status !== 'success'
                    || ! in_array($attempt->reference_confirmed, [true, 1, '1'], true)
                    || $attempt->reported_currency_code !== $order->currency_code
                    || $attempt->reported_amount_minor === null || (int) $attempt->reported_amount_minor !== $order->total_minor
                    || $attempt->reported_paid_minor === null || (int) $attempt->reported_paid_minor !== $order->total_minor
                    || ($attempt->reported_order_minor !== null && (int) $attempt->reported_order_minor !== $order->total_minor)
                    || ! in_array($attempt->status, ['payment_verified', 'confirmed'], true)) {
                    throw new InvalidArgumentException('BetaTransfer settlement has no matching verified attempt.');
                }
            }
            if ($providerCode === 'antilopay') {
                $attempt = DB::table('module_donation_antilopay_attempts')->where('preparation_id', $preparation->id)
                    ->lockForUpdate()->first();
                if ($antilopayCredentials === null || config('donation-payments.callbacks_enabled') !== true
                    || $this->providerSettings->credentialsForDriver('antilopay') !== $antilopayCredentials
                    || $attempt === null || $attempt->project_id !== ($antilopayCredentials['project_id'] ?? '')
                    || $attempt->payment_id !== $verified->providerPaymentId || ! AntilopayInvoiceApi::validId($verified->providerPaymentId)
                    || $attempt->order_uuid !== $order->order_uuid || $preparation->mode !== 'live'
                    || $preparation->checkout_method !== 'GET' || $order->exponent !== 2
                    || $order->currency_code !== 'RUB' || $preparation->currency_code !== 'RUB'
                    || $attempt->currency_code !== 'RUB' || (int) $attempt->amount_minor !== $order->total_minor
                    || $preparation->payer_amount_minor !== $order->total_minor || $verified->amountMinor !== $order->total_minor
                    || $verified->currencyCode !== 'RUB' || $attempt->remote_status !== 'SUCCESS'
                    || ! in_array($attempt->status, ['payment_verified', 'confirmed'], true)
                    || app(AntilopayRefundInbox::class)->state($attempt->project_id, $verified->providerPaymentId) !== 'none') {
                    throw new InvalidArgumentException('Antilopay settlement has no matching attempt.');
                }
            }
            if ($providerCode === 'pally') {
                $attempt = DB::table('module_donation_pally_attempts')->where('preparation_id', $preparation->id)
                    ->lockForUpdate()->first();
                if ($pallyCredentials === null || $pallyBillId === null || config('donation-payments.callbacks_enabled') !== true
                    || $this->providerSettings->credentialsForDriver('pally') !== $pallyCredentials
                    || $attempt === null || $attempt->shop_id !== ($pallyCredentials['shop_id'] ?? '')
                    || $attempt->invoice_id !== $pallyBillId || ! PallyInvoiceApi::validId($pallyBillId)
                    || $attempt->order_uuid !== $order->order_uuid || $preparation->mode !== 'live'
                    || $preparation->checkout_method !== 'GET' || $order->exponent !== 2
                    || ! PallyInvoiceApi::supportsCurrency($order->currency_code) || $preparation->currency_code !== $order->currency_code
                    || $attempt->currency_code !== $order->currency_code || (int) $attempt->amount_minor !== $order->total_minor
                    || $preparation->payer_amount_minor !== $order->total_minor || $verified->amountMinor !== $order->total_minor
                    || $verified->currencyCode !== $order->currency_code || ! PallyInvoiceApi::validId($verified->providerPaymentId)
                    || (! in_array($attempt->status, ['created_unverified', 'created', 'confirmed', 'closed', 'underpaid', 'overpaid'], true)
                        && ! ($attempt->status === 'reversal_pending' && $pallyReleaseHold))) {
                    throw new InvalidArgumentException('Pally settlement has no matching attempt.');
                }
                if ($attempt->status === 'reversal_pending') {
                    $this->auditOrFail('donations.pally_reversal_cleared', $order, ['invoice_id' => $pallyBillId]);
                }
                if ($attempt->status !== 'confirmed') {
                    DB::table('module_donation_pally_attempts')->where('id', $attempt->id)->update([
                        'status' => 'confirmed', 'updated_at' => now(),
                    ]);
                }
            }
            $existing = DB::table('module_donation_payment_receipts')
                ->where('provider_code', $providerCode)->where('provider_payment_id', $verified->providerPaymentId)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->order_id !== (int) $order->id || ! hash_equals($existing->notification_sha256, $hash)) {
                    // A provider operation ID cannot be reassigned to another order or amount.
                    throw new LogicException('Conflicting signed provider operation.');
                }
                if ($existing->status !== 'pending') {
                    return $existing->status;
                }
                $id = (int) $existing->id;
            } else {
                $id = DB::table('module_donation_payment_receipts')->insertGetId([
                    'order_id' => $order->id, 'preparation_id' => $preparation->id,
                    'provider_code' => $providerCode, 'provider_payment_id' => $verified->providerPaymentId,
                    'currency_code' => $verified->currencyCode,
                    'payer_amount_minor' => $verified->amountMinor,
                    'received_amount_minor' => $verified->receivedAmountMinor,
                    'received_currency_code' => $verified->receivedCurrencyCode,
                    'fee_amount_minor' => $verified->feeAmountMinor,
                    'fee_currency_code' => $verified->feeCurrencyCode,
                    'notification_sha256' => $hash,
                    'encrypted_notification' => Crypt::encryptString(VerifiedReceiptEnvelope::seal($verified, $rawBody, $providerCode)),
                    'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->auditOrFail('donations.payment_verified', $order, [
                    'provider_code' => $providerCode, 'payment_event_id' => $id,
                ]);
            }
            // Honor the immutable preparation snapshot: disabling a provider or
            // switching test/live later closes NEW checkouts, not signed receipts
            // already attached to an order. Credential rotation is a separate
            // concern and must retain the ability to verify prior signatures.
            $reason = null;
            if ($enotRefundNotified) {
                $reason = 'enot_refund_notified';
            } elseif ($lavaRefundNotified) {
                $reason = 'lava_refund_notified';
            } elseif ($primeRefundNotified) {
                $reason = 'primepayments_refund_notified';
            } elseif ($verified->testNotification || $preparation->mode !== 'live' || $verified->environment !== 'live') {
                $reason = 'test_notification';
            } elseif ($verified->status !== 'received_unsettled' || $verified->currencyCode !== $order->currency_code
                || $verified->currencyCode !== $preparation->currency_code
                || (int) $preparation->payer_amount_minor !== (int) $order->total_minor
                || $verified->amountMinor !== (int) $order->total_minor
                || ($verified->receivedAmountMinor !== null && $verified->receivedAmountMinor < 0)
                || ($verified->receivedCurrencyCode !== null && ($verified->receivedAmountMinor === null
                    || ! preg_match('/\A[A-Z]{3}\z/D', $verified->receivedCurrencyCode)))
                || ($verified->receivedAmountMinor !== null
                    && ($verified->receivedCurrencyCode === null || $verified->receivedCurrencyCode === $verified->currencyCode)
                    && $verified->receivedAmountMinor > $verified->amountMinor)
                || ($verified->feeAmountMinor === null) !== ($verified->feeCurrencyCode === null)
                || ($verified->feeAmountMinor !== null && $verified->feeAmountMinor < 0)
                || ($verified->feeCurrencyCode !== null && ! preg_match('/\A[A-Z]{3}\z/D', $verified->feeCurrencyCode))) {
                $reason = 'amount_or_currency_mismatch';
            } elseif (! in_array($order->status, [
                DonationOrder::DRAFT, DonationOrder::EXPIRED, DonationOrder::CANCELLED,
            ], true)) {
                // A second genuine transfer cannot credit an already settled order.
                $reason = 'order_not_payable';
            }
            if ($reason !== null) {
                $status = $reason === 'test_notification' ? 'test' : 'review';
                DB::table('module_donation_payment_receipts')->where('id', $id)
                    ->update(['status' => $status, 'review_reason' => $reason, 'updated_at' => now()]);
                $this->auditOrFail('donations.payment_'.$status, $order, ['payment_event_id' => $id, 'reason' => $reason]);

                return $status;
            }
            if (config('donation-payments.credits_enabled') !== true || config('wallet.enabled_sources.donations') !== true) {
                return 'pending'; // Preserve signed evidence while a trusted credit guard is closed.
            }
            // Unique per order AND wallet source-key: DB constraints plus Wallet's own
            // idempotency make the effect exactly once under concurrent deliveries.
            $bonus = $order->bonusSnapshot();
            $entry = $this->wallets->creditFromModule(
                WalletSource::Donations, $user, $bonus['total_coins'],
                'donation:'.$order->order_uuid, 'Donation order '.$order->order_uuid,
            );
            // Verify the actual persisted credit before marking the payment settled.
            // Any mismatch rolls back the wallet and receipt in this transaction.
            $entry = $entry->fresh();
            if ($entry === null || $entry->amount !== $bonus['total_coins']
                || $entry->direction !== 'credit' || $entry->source !== WalletSource::Donations->value
                || $entry->source_key !== 'donation:'.$order->order_uuid
                || ! $entry->wallet()->where('user_id', $user->id)->exists()) {
                throw new RuntimeException('Donation settlement wallet credit mismatch.');
            }
            DB::table('module_donation_payment_settlements')->insert([
                'order_id' => $order->id, 'receipt_id' => $id,
                'wallet_entry_id' => $entry->id, 'created_at' => now(),
            ]);
            $previousStatus = $order->status;
            $updated = DB::table('module_donation_orders')->where('id', $order->id)
                ->whereIn('status', [DonationOrder::DRAFT, DonationOrder::EXPIRED, DonationOrder::CANCELLED])
                ->update([
                    'status' => 'credited', 'provider_code' => $providerCode,
                    'provider_payment_id' => $verified->providerPaymentId,
                    'checkout_total_minor' => $verified->amountMinor,
                    'paid_at' => now(), 'credited_at' => now(), 'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new RuntimeException('Donation order settlement conflict.');
            }
            DB::table('module_donation_order_events')->insert([
                'order_id' => $order->id, 'from_status' => $previousStatus,
                'to_status' => 'credited', 'kind' => 'payment_credited', 'created_at' => now(),
            ]);
            DB::table('module_donation_payment_receipts')->where('id', $id)
                ->update(['status' => 'credited', 'credited_at' => now(), 'updated_at' => now()]);
            if ($providerCode === 'betatransfer') {
                $bound = DB::table('module_donation_betatransfer_attempts')->where('preparation_id', $preparation->id)
                    ->where('payment_id', $verified->providerPaymentId)->where('status', 'payment_verified')
                    ->update(['status' => 'confirmed', 'updated_at' => now()]);
                if ($bound !== 1) {
                    throw new RuntimeException('BetaTransfer settlement has no matching verified attempt.');
                }
            }
            if ($providerCode === 'antilopay') {
                $bound = DB::table('module_donation_antilopay_attempts')->where('preparation_id', $preparation->id)
                    ->where('payment_id', $verified->providerPaymentId)->where('status', 'payment_verified')
                    ->update(['status' => 'confirmed', 'updated_at' => now()]);
                if ($bound !== 1) {
                    throw new RuntimeException('Antilopay settlement has no matching verified attempt.');
                }
            }
            if ($providerCode === 'paypal') {
                // Keep the derived attempt state in the same commit as Wallet,
                // including deferred receipt replay after the credit guard reopens.
                $bound = DB::table('module_donation_paypal_attempts')
                    ->where('preparation_id', $preparation->id)->where('order_id', $order->id)
                    ->where('purpose', 'player')->where('environment', 'live')
                    ->where('paypal_capture_id', $verified->providerPaymentId)
                    ->update(['status' => 'settled', 'updated_at' => now()]);
                if ($bound !== 1) {
                    throw new RuntimeException('PayPal settlement has no matching player attempt.');
                }
            }
            $this->auditOrFail('donations.payment_credited', $order, [
                'provider_code' => $providerCode, 'payment_event_id' => $id,
                'wallet_entry_id' => $entry->id,
                'coins' => $order->coins, ...$bonus,
            ]);

            return 'credited';
        }, 3);
    }

    /** @param array<string,scalar> $details */
    private function auditOrFail(string $action, DonationOrder $order, array $details): void
    {
        if ($this->audit->system('module', $action, 'donation-order', [
            'order_uuid' => $order->order_uuid,
            ...$details,
        ]) === null) {
            throw new RuntimeException('Unable to record verified Donations event.');
        }
    }
}
