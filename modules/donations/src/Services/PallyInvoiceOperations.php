<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Exceptions\PallyCreateRejected;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use LogicException;
use RuntimeException;

/** One durable remote create claim per immutable checkout. */
final class PallyInvoiceOperations
{
    private const TABLE = 'module_donation_pally_attempts';

    public function __construct(
        private readonly PallyInvoiceApi $api,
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
            throw new LogicException('Pally checkout requires a committed order.');
        }
        $this->api->preflight($intent, $credentials, 60);
        $claim = $this->claim($preparation, $intent, $credentials);
        if ($claim['checkout'] !== null) {
            $this->assertCheckout($claim['checkout'], $intent, $credentials, $intent->orderUuid);

            return $claim['checkout'];
        }

        // HTTP runs strictly after the claim commits. Even a crash after a
        // successful POST leaves a durable creating record, not another POST.
        try {
            $invoice = $this->api->createInvoice($intent, $credentials, $claim['seconds']);
        } catch (RuntimeException $error) {
            DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')
                ->update(['status' => $error instanceof PallyCreateRejected ? 'create_rejected' : 'create_unknown', 'updated_at' => now()]);
            throw $error;
        }

        // Persist the original bill ID before status lookup, even if the link is invalid.
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')->update([
            'status' => 'created_unverified', 'invoice_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
            'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('Pally invoice claim changed.');
        }
        $remote = $this->api->lookup($intent, $credentials, $invoice['id']);
        if ($remote['status'] !== 'NEW' || ! $remote['active'] || $invoice['url'] === null) {
            throw new RuntimeException('Pally invoice requires reconciliation.');
        }
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'created_unverified')
            ->where('invoice_id', $invoice['id'])->update(['status' => 'created', 'updated_at' => now()]) !== 1) {
            throw new LogicException('Pally invoice evidence changed.');
        }

        // Persist provider evidence even if the player cancelled while HTTP
        // was in flight, but never offer an already closed/expired checkout.
        $order = DonationOrder::query()->findOrFail($preparation->order_id);
        $attempt = DB::table(self::TABLE)->where('id', $claim['id'])->first();
        if ($order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || $attempt === null || $attempt->status !== 'created' || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()) {
            throw new LogicException('Pally checkout expired or closed.');
        }

        $checkout = new PaymentCheckout($invoice['id'], $invoice['url']);
        $this->assertCheckout($checkout, $intent, $credentials, $intent->orderUuid);

        return $checkout;
    }

    /** Read-only checks used when displaying an order, never sends HTTP. */
    public function assertOpenable(DonationPaymentPreparation $preparation, string $shopId): void
    {
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null) {
            return;
        }

        if (
            $attempt->shop_id !== $shopId || $attempt->status !== 'created'
            || $attempt->order_uuid !== $preparation->provider_label
            || (int) $attempt->amount_minor !== $preparation->payer_amount_minor
            || $attempt->currency_code !== $preparation->currency_code
            || ! is_string($attempt->invoice_id) || ! is_string($attempt->checkout_url)
            || ! PallyInvoiceApi::validCheckoutUrl($attempt->checkout_url, $attempt->invoice_id)
            || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()
        ) {
            throw new LogicException('Pally invoice requires reconciliation or has expired.');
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
        if ($reference !== $intent->orderUuid || $prepared->provider_code !== 'pally' || $prepared->mode !== 'live'
            || $prepared->provider_label !== $reference || $prepared->checkout_method !== 'GET'
            || $prepared->payer_amount_minor !== $order->total_minor || $prepared->currency_code !== $order->currency_code
            || $intent->amountMinor !== $order->total_minor || $intent->currencyCode !== $order->currency_code
            || $intent->currencyExponent !== $order->exponent || $intent->coins !== $order->coins
            || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()
            || $attempt === null || $attempt->status !== 'created' || $attempt->order_uuid !== $reference
            || $attempt->shop_id !== $credentials['shop_id'] || (int) $attempt->amount_minor !== $intent->amountMinor
            || $attempt->currency_code !== $intent->currencyCode || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()
            || $checkout->method !== 'GET' || $checkout->fields !== [] || $checkout->providerPaymentId === null
            || ! PallyInvoiceApi::validId($checkout->providerPaymentId) || $attempt->invoice_id !== $checkout->providerPaymentId
            || $attempt->checkout_url !== $checkout->redirectUrl || ! PallyInvoiceApi::validCheckoutUrl($checkout->redirectUrl, $checkout->providerPaymentId)) {
            throw new LogicException('Untrusted or unavailable Pally checkout.');
        }
    }

    /** @param array<string,string> $credentials */
    private function assertNewCheckoutAllowed(User $user, DonationOrder $order, array $credentials): void
    {
        if (! $user->is_active || ! DonationPaymentCheckout::enabled() || ! DonationPaymentCheckout::allowedForUser($user)
            || ! app(DonationSettings::class)->isVisibleToPlayers()
            || ! $this->settings->isAvailableForLivePayment('pally', $order->currency_code)
            || $this->settings->credentialsForDriver('pally') !== $credentials) {
            throw new LogicException('Pally checkout configuration changed or is disabled.');
        }
    }

    /**
     * @param  array<string,string>  $credentials
     * @return array{id:int,seconds:int,checkout:PaymentCheckout|null}
     */
    private function claim(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials): array
    {
        $candidate = DonationOrder::query()->findOrFail($preparation->order_id);

        return DB::transaction(function () use ($preparation, $intent, $credentials, $candidate): array {
            $shopId = $credentials['shop_id'];
            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $order->bonusSnapshot();
            $this->assertNewCheckoutAllowed($user, $order, $credentials);
            if ($prepared->provider_code !== 'pally' || $prepared->mode !== 'live'
                || $prepared->checkout_method !== 'GET' || $prepared->order_id !== $order->id
                || $prepared->provider_label !== $order->order_uuid || $intent->orderUuid !== $order->order_uuid
                || $prepared->payer_amount_minor !== $order->total_minor || $prepared->currency_code !== $order->currency_code
                || $intent->amountMinor !== $order->total_minor || $intent->currencyCode !== $order->currency_code
                || $intent->currencyExponent !== $order->exponent || $intent->coins !== $order->coins
                || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
                || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()) {
                throw new LogicException('Pally preparation does not match the order.');
            }
            $existing = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->order_uuid !== $order->order_uuid || $existing->shop_id !== $shopId
                    || (int) $existing->amount_minor !== $order->total_minor || $existing->currency_code !== $order->currency_code
                    || $existing->status !== 'created' || ! is_string($existing->invoice_id)
                    || ! PallyInvoiceApi::validId($existing->invoice_id) || ! is_string($existing->checkout_url)
                    || ! PallyInvoiceApi::validCheckoutUrl($existing->checkout_url, $existing->invoice_id)
                    || CarbonImmutable::parse((string) $existing->checkout_until)->isPast()) {
                    throw new LogicException('Pally invoice requires reconciliation; a new POST is forbidden.');
                }

                return [
                    'id' => (int) $existing->id,
                    'seconds' => 0,
                    'checkout' => new PaymentCheckout($existing->invoice_id, $existing->checkout_url),
                ];
            }
            // The provider accepts whole seconds. Leave room for network latency
            // so the remote invoice lifetime fits inside the local order window.
            $seconds = min(3600, $order->expires_at->getTimestamp() - now()->getTimestamp() - 20);
            if ($seconds < 60 || $seconds > 3600) {
                throw new LogicException('Pally order is too close to expiry.');
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'preparation_id' => $prepared->id, 'order_uuid' => $order->order_uuid,
                'shop_id' => $shopId, 'amount_minor' => $order->total_minor,
                'currency_code' => $order->currency_code, 'status' => 'creating',
                'checkout_until' => now()->addSeconds($seconds), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['id' => $id, 'seconds' => $seconds, 'checkout' => null];
        }, 3);
    }
}
