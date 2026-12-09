<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use LogicException;
use RuntimeException;

/** One durable remote create claim per immutable checkout. */
final class AntilopayInvoiceOperations
{
    private const TABLE = 'module_donation_antilopay_attempts';

    public function __construct(
        private readonly AntilopayInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
    ) {}

    /**
     * One durable create claim per CMS order. An uncertain Create result must
     * be reconciled by known bill ID or merchant-scoped evidence; never retry Create.
     *
     * @param  array<string,string>  $credentials
     */
    public function create(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials): PaymentCheckout
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Antilopay checkout requires a committed order.');
        }
        $claim = $this->claim($preparation, $intent, $credentials);
        if ($claim['checkout'] !== null) {
            $this->assertCheckout($claim['checkout'], $intent, $credentials, $intent->orderUuid);

            return $claim['checkout'];
        }

        // HTTP runs strictly after the claim commits. Even a crash after a
        // successful POST leaves a durable creating record, not another POST.
        try {
            $invoice = $this->api->createInvoice($intent, $credentials, $claim['email']);
        } catch (\Throwable $error) {
            DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')
                ->update(['status' => 'create_unknown', 'updated_at' => now()]);
            throw $error;
        }

        // Persist the original bill ID before status lookup, even if the link is invalid.
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')->update([
            'status' => 'created_unverified', 'payment_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
            'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('Antilopay invoice claim changed.');
        }
        $remote = $this->api->lookup($intent, $credentials, $invoice['id']);
        $url = $remote['url'] ?? $invoice['url'];
        $this->recordStatus($preparation, $intent, $credentials, $remote, $url, 'created_unverified', $invoice['id']);
        if ($remote['status'] !== 'PENDING' || $remote['reversal'] !== 'none' || $url === null) {
            throw new RuntimeException('Antilopay invoice requires reconciliation.');
        }

        // Persist provider evidence even if the player cancelled while HTTP
        // was in flight, but never offer an already closed/expired checkout.
        $order = DonationOrder::query()->findOrFail($preparation->order_id);
        $attempt = DB::table(self::TABLE)->where('id', $claim['id'])->first();
        if ($order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || $attempt === null || $attempt->status !== 'created' || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()) {
            throw new LogicException('Antilopay checkout expired or closed.');
        }

        $checkout = new PaymentCheckout($invoice['id'], $url);
        $this->assertCheckout($checkout, $intent, $credentials, $intent->orderUuid);

        return $checkout;
    }

    /** Read-only checks used when displaying an order, never sends HTTP. */
    public function assertOpenable(DonationPaymentPreparation $preparation, string $projectId): void
    {
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null) {
            return;
        }

        if (
            $attempt->project_id !== $projectId || $attempt->status !== 'created'
            || $attempt->order_uuid !== $preparation->provider_label
            || (int) $attempt->amount_minor !== $preparation->payer_amount_minor
            || $attempt->currency_code !== $preparation->currency_code
            || ! AntilopayInvoiceApi::validId($attempt->payment_id) || ! is_string($attempt->checkout_url)
            || ! AntilopayInvoiceApi::validCheckoutUrl($attempt->checkout_url)
            || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()
        ) {
            throw new LogicException('Antilopay invoice requires reconciliation or has expired.');
        }
    }

    /** @param array<string,string> $credentials */
    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $order = DonationOrder::query()->where('order_uuid', $reference)->firstOrFail();
        $user = User::query()->whereKey($order->user_id)->firstOrFail();
        $order->bonusSnapshot();
        $this->assertNewCheckoutAllowed($user, $order, $credentials);
        $prepared = DonationPaymentPreparation::query()->where('order_id', $order->id)->firstOrFail();
        $attempt = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->first();
        if ($reference !== $intent->orderUuid || $prepared->provider_code !== 'antilopay' || $prepared->mode !== 'live'
            || $prepared->provider_label !== $reference || $prepared->checkout_method !== 'GET'
            || $prepared->payer_amount_minor !== $order->total_minor || $prepared->currency_code !== $order->currency_code
            || $intent->amountMinor !== $order->total_minor || $intent->currencyCode !== $order->currency_code
            || $intent->currencyExponent !== $order->exponent || $intent->coins !== $order->coins
            || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()
            || $attempt === null || $attempt->status !== 'created' || $attempt->order_uuid !== $reference
            || $attempt->project_id !== $credentials['project_id'] || (int) $attempt->amount_minor !== $intent->amountMinor
            || $attempt->currency_code !== $intent->currencyCode || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()
            || $checkout->method !== 'GET' || $checkout->fields !== [] || $checkout->providerPaymentId === null
            || ! AntilopayInvoiceApi::validId($checkout->providerPaymentId) || $attempt->payment_id !== $checkout->providerPaymentId
            || $attempt->checkout_url !== $checkout->redirectUrl || ! AntilopayInvoiceApi::validCheckoutUrl($checkout->redirectUrl)) {
            throw new LogicException('Untrusted or unavailable Antilopay checkout.');
        }
    }

    /** @param array<string,string> $credentials */
    private function assertNewCheckoutAllowed(User $user, DonationOrder $order, array $credentials): void
    {
        if (! $user->is_active || ! DonationPaymentCheckout::enabled() || ! DonationPaymentCheckout::allowedForUser($user)
            || ! app(DonationSettings::class)->isVisibleToPlayers()
            || ! $this->settings->isAvailableForLivePayment('antilopay', $order->currency_code)
            || $this->settings->credentialsForDriver('antilopay') !== $credentials) {
            throw new LogicException('Antilopay checkout configuration changed or is disabled.');
        }
    }

    /**
     * @param  array<string,string>  $credentials
     * @return array{id:int,email:string,checkout:PaymentCheckout|null}
     */
    private function claim(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials): array
    {
        $candidate = DonationOrder::query()->findOrFail($preparation->order_id);

        return DB::transaction(function () use ($preparation, $intent, $credentials, $candidate): array {
            $projectId = $credentials['project_id'];
            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $order->bonusSnapshot();
            $this->assertNewCheckoutAllowed($user, $order, $credentials);
            if ($prepared->provider_code !== 'antilopay' || $prepared->mode !== 'live'
                || $prepared->checkout_method !== 'GET' || $prepared->order_id !== $order->id
                || $prepared->provider_label !== $order->order_uuid || $intent->orderUuid !== $order->order_uuid
                || $prepared->payer_amount_minor !== $order->total_minor || $prepared->currency_code !== $order->currency_code
                || $intent->amountMinor !== $order->total_minor || $intent->currencyCode !== $order->currency_code
                || $intent->currencyExponent !== $order->exponent || $intent->coins !== $order->coins
                || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
                || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()) {
                throw new LogicException('Antilopay preparation does not match the order.');
            }
            $email = (string) $user->email;
            $this->api->preflight($intent, $credentials, $email);
            $existing = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->order_uuid !== $order->order_uuid || $existing->project_id !== $projectId
                    || (int) $existing->amount_minor !== $order->total_minor || $existing->currency_code !== $order->currency_code
                    || $existing->status !== 'created' || ! is_string($existing->payment_id)
                    || ! AntilopayInvoiceApi::validId($existing->payment_id) || ! is_string($existing->checkout_url)
                    || ! AntilopayInvoiceApi::validCheckoutUrl($existing->checkout_url)
                    || CarbonImmutable::parse((string) $existing->checkout_until)->isPast()) {
                    throw new LogicException('Antilopay invoice requires reconciliation; a new POST is forbidden.');
                }

                return [
                    'id' => (int) $existing->id,
                    'email' => $email,
                    'checkout' => new PaymentCheckout($existing->payment_id, $existing->checkout_url),
                ];
            }
            // No remote TTL is documented. Bound the local checkout window without
            // assuming that a remote invoice expires at the same time.
            if ($order->expires_at->getTimestamp() - now()->getTimestamp() < 30) {
                throw new LogicException('Antilopay order is too close to expiry.');
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'preparation_id' => $prepared->id, 'order_uuid' => $order->order_uuid,
                'project_id' => $projectId, 'amount_minor' => $order->total_minor,
                'currency_code' => $order->currency_code, 'status' => 'creating',
                'checkout_until' => $order->expires_at, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['id' => $id, 'email' => $email, 'checkout' => null];
        }, 3);
    }

    /**
     * Reconcile a committed attempt by project and CMS order ID. Never Create.
     * Called by the authenticated A3/A4 verification path, not by player GETs.
     * @param array<string,string> $credentials
     * @return array{id:string,url:?string,status:string,originalMinor:int,amountMinor:int,feeMinor:?int,reversal:string,refundsChecked:bool,localStatus:string}
     */
    public function reconcile(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials, ?string $notificationId = null, bool $reversalNotice = false): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Antilopay recovery requires a committed order.');
        }
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null || $preparation->provider_code !== 'antilopay' || $preparation->mode !== 'live'
            || $preparation->provider_label !== $intent->orderUuid || $attempt->order_uuid !== $intent->orderUuid
            || $attempt->project_id !== ($credentials['project_id'] ?? '')
            || (int) $attempt->amount_minor !== $intent->amountMinor || $attempt->currency_code !== 'RUB'
            || $this->settings->credentialsForDriver('antilopay') !== $credentials
            || ($notificationId !== null && (! AntilopayInvoiceApi::validId($notificationId)
                || ($attempt->payment_id !== null && $attempt->payment_id !== $notificationId)))) {
            throw new LogicException('Antilopay attempt cannot be reconciled.');
        }
        if ($attempt->status === 'creating' && CarbonImmutable::parse((string) $attempt->created_at)->greaterThan(now()->subMinutes(2))) {
            throw new RuntimeException('Antilopay creation is still in progress.');
        }
        $remote = $this->api->lookup($intent, $credentials, $attempt->payment_id ?? $notificationId);
        // A signed reversal notice can arrive before the status API catches up.
        // Hold only this payment, never new checkout or other payments.
        $evidence = $remote;
        if ($reversalNotice && $evidence['reversal'] === 'none') {
            $evidence['reversal'] = 'pending';
        }
        $url = $remote['url'] ?? (AntilopayInvoiceApi::validCheckoutUrl($attempt->checkout_url) ? $attempt->checkout_url : null);
        $state = $this->recordStatus($preparation, $intent, $credentials, $evidence, $url, $attempt->status, $attempt->payment_id);

        return [...$remote, 'localStatus' => $state];
    }

    /**
     * Update only attempt evidence; no wallet credits or order settlement here.
     * @param array<string,string> $credentials
     * @param array{id:string,url:?string,status:string,originalMinor:int,amountMinor:int,feeMinor:?int,reversal:string,refundsChecked:bool} $remote
     */
    private function recordStatus(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials, array $remote, ?string $url, string $expectedStatus, ?string $expectedId): string
    {
        return DB::transaction(function () use ($preparation, $intent, $credentials, $remote, $url, $expectedStatus, $expectedId): string {
            $candidate = DonationOrder::query()->findOrFail($preparation->order_id);
            User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($row === null || $prepared->provider_code !== 'antilopay' || $prepared->mode !== 'live'
                || $prepared->provider_label !== $order->order_uuid || $row->order_uuid !== $order->order_uuid
                || $intent->orderUuid !== $order->order_uuid || $prepared->order_id !== $order->id
                || $row->project_id !== $credentials['project_id'] || $this->settings->credentialsForDriver('antilopay') !== $credentials
                || (int) $row->amount_minor !== $order->total_minor || $prepared->payer_amount_minor !== $order->total_minor
                || $row->currency_code !== 'RUB' || $order->currency_code !== 'RUB' || $prepared->currency_code !== 'RUB'
                || $intent->amountMinor !== $order->total_minor || $remote['originalMinor'] !== $order->total_minor
                || $prepared->checkout_method !== 'GET' || $intent->currencyExponent !== $order->exponent
                || $intent->coins !== $order->coins || $order->exponent !== 2
                || $row->status !== $expectedStatus || $row->payment_id !== $expectedId
                || ($row->payment_id !== null && $row->payment_id !== $remote['id'])) {
                throw new RuntimeException('Antilopay payment evidence changed.');
            }
            $state = match (true) {
                $remote['reversal'] === 'confirmed', $row->status === 'refund_notified' => 'refund_notified',
                $remote['reversal'] === 'pending', $row->status === 'reversal_pending' => 'reversal_pending',
                $remote['status'] === 'SUCCESS' => 'payment_verified',
                $remote['status'] === 'PENDING' => $url !== null ? 'created' : 'created_unverified',
                default => 'closed',
            };
            // A confirmed reversal is permanent evidence. Do not overwrite it with an older status response.
            if ($row->status === 'refund_notified' && $remote['reversal'] !== 'confirmed') {
                return (string) $row->status;
            }
            // Do not reopen a confirmed or closed attempt based on stale PENDING data.
            if ($remote['status'] === 'PENDING' && $remote['reversal'] === 'none'
                && in_array($row->status, ['payment_verified', 'confirmed', 'closed', 'reversal_pending'], true)) {
                return (string) $row->status;
            }
            if (in_array($row->status, ['payment_verified', 'confirmed'], true)
                && ! in_array($state, ['refund_notified', 'reversal_pending'], true)
                && ($row->status === 'confirmed' || $remote['status'] !== 'SUCCESS')) {
                return (string) $row->status;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'payment_id' => $remote['id'], 'checkout_url' => $url,
                'status' => $state, 'remote_status' => $remote['status'],
                'remote_amount_minor' => $remote['amountMinor'], 'remote_fee_minor' => $remote['feeMinor'],
                'updated_at' => now(),
            ]);

            if ($state === 'refund_notified') {
                DB::table('module_donation_payment_receipts')->where('order_id', $order->id)
                    ->where('provider_code', 'antilopay')->where('status', 'pending')
                    ->update(['status' => 'review', 'review_reason' => 'antilopay_refund_notified', 'updated_at' => now()]);
            }
            if ($row->status !== $state || $row->payment_id === null) {
                if (app(\App\Services\AuditLogger::class)->system('module', 'donations.antilopay_'.$state, 'donation-order', [
                    'order_uuid' => $order->order_uuid, 'payment_id' => $remote['id'],
                ]) === null) {
                    throw new RuntimeException('Unable to audit Antilopay evidence.');
                }
            }

            return $state;
        }, 3);
    }
}
