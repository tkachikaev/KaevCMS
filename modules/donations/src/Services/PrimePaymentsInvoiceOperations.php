<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Exceptions\PrimePaymentsApiException;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use LogicException;
use RuntimeException;

/** Deferred invoice creation. Only settlement may credit wallets. */
final class PrimePaymentsInvoiceOperations
{
    private const TABLE = 'module_donation_primepayments_attempts';

    public function __construct(
        private readonly PrimePaymentsInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** Read-only gate: a page render must never create a remote invoice. */
    public function assertOpenable(DonationPaymentPreparation $preparation, string $projectId): void
    {
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null) {
            return;
        }
        if ($attempt->project_id !== $projectId || $attempt->status !== 'created'
            || $attempt->order_uuid !== $preparation->provider_label
            || (int) $attempt->amount_minor !== $preparation->payer_amount_minor
            || $attempt->currency_code !== $preparation->currency_code
            || PrimePaymentsInvoiceApi::canonicalId($attempt->provider_order_id) === null
            || ! is_string($attempt->checkout_url) || ! PrimePaymentsInvoiceApi::validCheckoutUrl($attempt->checkout_url)
            || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()) {
            throw new LogicException('PrimePayments invoice requires reconciliation or has expired.');
        }
    }

    /** @param array<string,string> $credentials */
    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $order = DonationOrder::query()->where('order_uuid', $reference)->firstOrFail();
        $order->bonusSnapshot();
        $user = User::query()->whereKey($order->user_id)->firstOrFail();
        $prepared = DonationPaymentPreparation::query()->where('order_id', $order->id)->firstOrFail();
        $attempt = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->first();
        if (! $user->is_active || ! DonationPaymentCheckout::enabled() || ! DonationPaymentCheckout::allowedForUser($user)
            || ! app(DonationSettings::class)->isVisibleToPlayers()
            || ! $this->settings->isAvailableForLivePayment('primepayments', $order->currency_code)
            || $this->settings->credentialsForDriver('primepayments') !== $credentials
            || $reference !== $intent->orderUuid || $prepared->provider_code !== 'primepayments'
            || $prepared->mode !== 'live' || $prepared->provider_label !== $reference || $prepared->checkout_method !== 'GET'
            || $prepared->payer_amount_minor !== $order->total_minor || $prepared->currency_code !== $order->currency_code
            || $intent->amountMinor !== $order->total_minor || $intent->currencyCode !== $order->currency_code
            || $intent->currencyExponent !== $order->exponent || $intent->coins !== $order->coins
            || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()
            || $attempt === null || $checkout->method !== 'GET' || $checkout->fields !== []
            || $checkout->providerPaymentId === null || $attempt->provider_order_id !== $checkout->providerPaymentId
            || $attempt->checkout_url !== $checkout->redirectUrl) {
            throw new LogicException('Untrusted or unavailable PrimePayments checkout.');
        }
        $this->assertOpenable($prepared, $credentials['project_id']);
    }

    /** @param array<string,string> $credentials */
    public function create(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials): PaymentCheckout
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('PrimePayments requires a committed order.');
        }
        $candidate = DonationOrder::query()->findOrFail($preparation->order_id);
        $claim = DB::transaction(function () use ($candidate, $preparation, $intent, $credentials): array {
            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $provider = DonationProviderSetting::query()->whereKey('primepayments')->lockForUpdate()->firstOrFail();
            $order->bonusSnapshot();
            $email = (string) $user->email;
            $this->api->assertTerms($intent, $credentials, $email);
            if (! $user->is_active
                || ! DonationPaymentCheckout::enabled() || ! DonationPaymentCheckout::allowedForUser($user)
                || ! app(DonationSettings::class)->isVisibleToPlayers()
                || ! $this->settings->isAvailableForLivePayment('primepayments', $order->currency_code)
                || ! in_array($provider->getRawOriginal('enabled'), [true, 1, '1'], true)
                || $provider->mode !== 'live' || ! in_array($order->currency_code, $provider->currency_codes ?? [], true)
                || $this->settings->credentialsForDriver('primepayments') !== $credentials
                || $prepared->provider_code !== 'primepayments' || $prepared->mode !== 'live'
                || $prepared->checkout_method !== 'GET' || $prepared->order_id !== $order->id
                || $prepared->provider_label !== $order->order_uuid || $intent->orderUuid !== $order->order_uuid
                || $prepared->currency_code !== $order->currency_code || $intent->currencyCode !== $order->currency_code
                || ! PrimePaymentsInvoiceApi::supportsCurrency($order->currency_code) || $order->exponent !== 2 || $intent->currencyExponent !== $order->exponent
                || $intent->coins !== $order->coins || $intent->amountMinor !== $order->total_minor
                || $prepared->payer_amount_minor !== $order->total_minor
                || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
                || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()) {
                throw new LogicException('PrimePayments checkout is unavailable.');
            }

            $existing = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->status !== 'created' || $existing->project_id !== $credentials['project_id']
                    || $existing->order_uuid !== $order->order_uuid || (int) $existing->amount_minor !== $order->total_minor
                    || $existing->currency_code !== $order->currency_code || CarbonImmutable::parse((string) $existing->checkout_until)->isPast()
                    || PrimePaymentsInvoiceApi::canonicalId($existing->provider_order_id) === null
                    || ! is_string($existing->checkout_url) || ! PrimePaymentsInvoiceApi::validCheckoutUrl($existing->checkout_url)) {
                    throw new LogicException('PrimePayments invoice requires reconciliation; another Create is forbidden.');
                }

                return ['id' => (int) $existing->id, 'email' => $email,
                    'checkout' => new PaymentCheckout((string) $existing->provider_order_id, $existing->checkout_url)];
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'preparation_id' => $prepared->id, 'order_uuid' => $order->order_uuid,
                'project_id' => $credentials['project_id'], 'amount_minor' => $order->total_minor,
                'currency_code' => $order->currency_code, 'status' => 'creating', 'checkout_until' => $order->expires_at,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($this->audit->system('module', 'donations.primepayments_create_claimed', 'donation-order', [
                'order_uuid' => $order->order_uuid,
            ]) === null) {
                throw new RuntimeException('Unable to audit PrimePayments invoice claim.');
            }

            return ['id' => $id, 'email' => $email, 'checkout' => null];
        }, 3);

        if ($claim['checkout'] instanceof PaymentCheckout) {
            return $claim['checkout'];
        }

        try {
            $invoice = $this->api->initPayment($intent, $credentials, $claim['email']);
        } catch (RuntimeException|LogicException $error) {
            $status = $error instanceof PrimePaymentsApiException && $error->definitelyRejectedCreate()
                ? 'create_rejected' : 'create_unknown';
            DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')
                ->update(['status' => $status, 'updated_at' => now()]);
            throw $error;
        }

        // Save the provider ID BEFORE the second network request. Even if the
        // URL or subsequent API lookup fails, known evidence is not discarded.
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')->update([
            'provider_order_id' => $invoice['id'], 'checkout_url' => $invoice['url'], 'signed_create_confirmed' => true,
            'status' => 'created_unverified', 'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('PrimePayments invoice claim changed.');
        }

        $remote = $this->api->lookup($invoice['id'], $intent->orderUuid, $intent->amountMinor, $credentials, $intent->currencyCode);
        if ($remote['status'] !== '0' || $invoice['url'] === null) {
            throw new RuntimeException('PrimePayments invoice requires reconciliation.');
        }

        // This is checkout evidence, NOT evidence of a successful payment.
        $checkout = DB::transaction(function () use ($candidate, $claim, $invoice, $credentials): PaymentCheckout {
            User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('id', $claim['id'])->lockForUpdate()->first();
            if ($attempt === null || $attempt->status !== 'created_unverified'
                || $attempt->provider_order_id !== $invoice['id'] || $attempt->checkout_url !== $invoice['url']
                || $attempt->project_id !== $credentials['project_id']
                || $attempt->order_uuid !== $order->order_uuid || (int) $attempt->amount_minor !== $order->total_minor
                || $attempt->currency_code !== $order->currency_code) {
                throw new LogicException('PrimePayments invoice evidence changed.');
            }
            DB::table(self::TABLE)->where('id', $claim['id'])->update(['status' => 'created', 'updated_at' => now()]);
            if ($this->audit->system('module', 'donations.primepayments_invoice_created', 'donation-order', [
                'order_uuid' => $order->order_uuid, 'provider_order_id' => $invoice['id'],
            ]) === null) {
                throw new RuntimeException('Unable to audit PrimePayments invoice.');
            }

            return new PaymentCheckout($invoice['id'], $invoice['url']);
        }, 3);
        $order = DonationOrder::query()->findOrFail($candidate->id);
        $user = User::query()->whereKey($order->user_id)->firstOrFail();
        $provider = DonationProviderSetting::query()->whereKey('primepayments')->firstOrFail();
        if ($order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || ! $user->is_active || ! DonationPaymentCheckout::enabled()
            || ! DonationPaymentCheckout::allowedForUser($user) || ! app(DonationSettings::class)->isVisibleToPlayers()
            || ! in_array($provider->getRawOriginal('enabled'), [true, 1, '1'], true) || $provider->mode !== 'live'
            || ! in_array($order->currency_code, $provider->currency_codes ?? [], true)
            || $this->settings->isAvailableForLivePayment('primepayments', $order->currency_code) === false
            || $this->settings->credentialsForDriver('primepayments') !== $credentials
            || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()) {
            throw new LogicException('PrimePayments checkout is no longer available.');
        }

        return $checkout;
    }
}
