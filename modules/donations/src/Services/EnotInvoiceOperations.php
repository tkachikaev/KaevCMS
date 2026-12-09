<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use LogicException;
use RuntimeException;

/** Internal checkout preparation; no player route or settlement until ENOT is reviewed. */
final class EnotInvoiceOperations
{
    private const TABLE = 'module_donation_enot_attempts';

    public function __construct(private readonly EnotInvoiceApi $api) {}

    /**
     * One durable create claim per CMS order. ENOT does not document POST
     * idempotency; an uncertain result can only be investigated by GET.
     *
     * @param array<string,string> $credentials
     */
    public function create(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials): PaymentCheckout
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ENOT checkout requires a committed order.');
        }
        $this->api->preflight($intent, $credentials, 1);
        $claim = $this->claim($preparation, $intent, $credentials['shop_id']);
        if ($claim['checkout'] !== null) {
            return $claim['checkout'];
        }

        // HTTP runs strictly after the claim commits. Even a crash after a
        // successful POST leaves a durable creating record, not another POST.
        try {
            $invoice = $this->api->createInvoice($intent, $credentials, $claim['minutes']);
            $remote = $this->api->lookup($intent, $credentials, $invoice['id']);
            if ($remote['status'] !== 'created') {
                throw new RuntimeException('ENOT invoice requires reconciliation.');
            }
        } catch (RuntimeException $error) {
            DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')
                ->update(['status' => 'create_unknown', 'updated_at' => now()]);
            throw $error;
        }

        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('status', 'creating')->update([
            'status' => 'created', 'invoice_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
            'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('ENOT invoice claim changed.');
        }

        // Persist provider evidence even if the player cancelled while HTTP
        // was in flight, but never offer an already closed/expired checkout.
        $order = DonationOrder::query()->findOrFail($preparation->order_id);
        $attempt = DB::table(self::TABLE)->where('id', $claim['id'])->first();
        if ($order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || $attempt === null || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()) {
            throw new LogicException('ENOT checkout expired or closed.');
        }

        return new PaymentCheckout($invoice['id'], $invoice['url']);
    }

    /** @return array{id:int,minutes:int,checkout:PaymentCheckout|null} */
    private function claim(DonationPaymentPreparation $preparation, PaymentIntent $intent, string $shopId): array
    {
        return DB::transaction(function () use ($preparation, $intent, $shopId): array {
            $candidate = DonationOrder::query()->findOrFail($preparation->order_id);
            User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $order->bonusSnapshot();
            if ($prepared->provider_code !== 'enot' || $prepared->mode !== 'live'
                || $prepared->checkout_method !== 'GET' || $prepared->order_id !== $order->id
                || $prepared->provider_label !== $order->order_uuid || $intent->orderUuid !== $order->order_uuid
                || $prepared->payer_amount_minor !== $order->total_minor || $prepared->currency_code !== $order->currency_code
                || $intent->amountMinor !== $order->total_minor || $intent->currencyCode !== $order->currency_code
                || $intent->currencyExponent !== $order->exponent || $intent->coins !== $order->coins
                || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
                || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()) {
                throw new LogicException('ENOT preparation does not match the order.');
            }
            $existing = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->order_uuid !== $order->order_uuid || $existing->shop_id !== strtolower($shopId)
                    || (int) $existing->amount_minor !== $order->total_minor || $existing->currency_code !== $order->currency_code
                    || $existing->status !== 'created' || ! is_string($existing->invoice_id)
                    || ! Str::isUuid($existing->invoice_id) || ! is_string($existing->checkout_url)
                    || ! EnotInvoiceApi::validCheckoutUrl($existing->checkout_url)
                    || CarbonImmutable::parse((string) $existing->checkout_until)->isPast()) {
                    throw new LogicException('ENOT invoice requires reconciliation; a new POST is forbidden.');
                }

                return ['id' => (int) $existing->id, 'minutes' => 0,
                    'checkout' => new PaymentCheckout($existing->invoice_id, $existing->checkout_url)];
            }
            // The provider accepts whole minutes. Leave room for network latency
            // so the remote invoice lifetime fits inside the local order window.
            $minutes = intdiv($order->expires_at->getTimestamp() - now()->getTimestamp() - 20, 60);
            if ($minutes < 1 || $minutes > 60) {
                throw new LogicException('ENOT order is too close to expiry.');
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'preparation_id' => $prepared->id, 'order_uuid' => $order->order_uuid,
                'shop_id' => strtolower($shopId), 'amount_minor' => $order->total_minor,
                'currency_code' => $order->currency_code, 'status' => 'creating',
                'checkout_until' => now()->addMinutes($minutes), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['id' => $id, 'minutes' => $minutes, 'checkout' => null];
        }, 3);
    }
}
