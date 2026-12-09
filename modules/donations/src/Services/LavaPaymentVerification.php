<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Exceptions\InvalidPaymentSignature;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\LavaProvider;
use LogicException;
use RuntimeException;
use stdClass;

/** Signed notifications and merchant-authenticated reconciliation, never checkout creation. */
final class LavaPaymentVerification
{
    private const TABLE = 'module_donation_lava_attempts';

    public function __construct(
        private readonly LavaInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string,mixed> */
    public static function payload(ProviderCallback $callback): array
    {
        if ($callback->rawBody === '' || strlen($callback->rawBody) > 16384 || $callback->queryString !== '') {
            throw new InvalidArgumentException('Invalid LAVA notification.');
        }
        try {
            $object = json_decode($callback->rawBody, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid LAVA notification.');
        }
        if (! $object instanceof stdClass) {
            throw new InvalidArgumentException('Invalid LAVA notification.');
        }
        $data = get_object_vars($object);
        $order = $data['order_id'] ?? null;
        $invoice = $data['invoice_id'] ?? null;
        $status = $data['status'] ?? null;
        if (
            ! is_string($order) || ! LavaInvoiceApi::validReference($order)
            || ! is_string($invoice) || ! Str::isUuid($invoice)
            || ! is_string($status) || ! in_array($status, ['success', 'fail', 'expired', 'refund'], true)
            || ($data['type'] ?? null) !== 1
            || ! is_string($data['amount'] ?? null)
            || (array_key_exists('currency', $data) && $data['currency'] !== 'RUB')
        ) {
            throw new InvalidArgumentException('Invalid LAVA invoice event.');
        }

        return $data;
    }

    public static function assertSignature(ProviderCallback $callback, string $key): void
    {
        $signature = $callback->headers['signature'] ?? '';
        if ($key === '' || preg_match('/\A[0-9a-f]{64}\z/iD', $signature) !== 1
            || ! hash_equals(hash_hmac('sha256', $callback->rawBody, $key), strtolower($signature))) {
            throw new InvalidPaymentSignature('Invalid LAVA signature.');
        }
    }

    /** @param array<string,string> $credentials */
    public function verifySuccess(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        $data = self::payload($callback);
        self::assertSignature($callback, $credentials['webhook_key'] ?? '');
        if ($mode !== 'live' || $data['status'] !== 'success') {
            throw new InvalidArgumentException('LAVA event is not a successful live payment.');
        }

        return $this->confirm((string) $data['order_id'], $credentials, $data);
    }

    public function receive(ProviderCallback $callback): string
    {
        $data = self::payload($callback);
        if (LavaInvoiceApi::isTestReference((string) $data['order_id'])) {
            return app(LavaAdminTests::class)->receive($callback, $data);
        }
        if ($data['status'] === 'success') {
            return app(DonationPaymentSettlements::class)->receive($callback, 'lava');
        }
        $candidate = DonationPaymentPreparation::query()->where('provider_code', 'lava')
            ->where('provider_label', $data['order_id'])->first();
        if ($candidate === null) {
            throw new InvalidArgumentException('Unknown LAVA preparation.');
        }
        $credentials = null;
        foreach ($this->settings->notificationVerificationCredentials($candidate) as $keys) {
            try {
                self::assertSignature($callback, $keys['webhook_key'] ?? '');
                $credentials = $keys;
                break;
            } catch (InvalidPaymentSignature) {
                continue;
            }
        }
        if ($credentials === null) {
            throw new InvalidPaymentSignature('Invalid LAVA signature.');
        }
        [$order, $preparation, , $intent] = $this->terms((string) $data['order_id'], $credentials, $data);
        $invoice = strtolower((string) $data['invoice_id']);
        // Non-success events cannot credit or close an order by themselves.
        $remote = $this->api->lookup($intent, $credentials, $invoice);
        if ($remote['status'] === 'refund') {
            $this->markRefund($order, $preparation, $remote['id']);

            return 'refund_notified';
        }
        if ($data['status'] === 'refund') {
            throw new RuntimeException('LAVA API has not confirmed the refund.');
        }

        return 'ignored';
    }

    /** Preserve financial history; never automatically debit an existing wallet. */
    private function markRefund(DonationOrder $order, DonationPaymentPreparation $preparation, string $invoice): void
    {
        DB::transaction(function () use ($order, $preparation, $invoice): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->lockForUpdate()->first();
            if ($attempt === null || $attempt->shop_id !== strtolower($this->settings->credentialsForDriver('lava')['shop_id'] ?? '')
                || $attempt->order_uuid !== $locked->order_uuid || (int) $attempt->amount_minor !== $locked->total_minor
                || $attempt->currency_code !== $locked->currency_code
                || ($attempt->invoice_id !== null && $attempt->invoice_id !== $invoice)) {
                throw new LogicException('Conflicting LAVA refund reference.');
            }
            if ($attempt->status === 'refund_notified') {
                return;
            }
            DB::table(self::TABLE)->where('id', $attempt->id)->update([
                'invoice_id' => $invoice, 'status' => 'refund_notified', 'updated_at' => now(),
            ]);
            DB::table('module_donation_payment_receipts')->where('order_id', $locked->id)
                ->where('provider_code', 'lava')->where('provider_payment_id', $invoice)->where('status', 'pending')
                ->update(['status' => 'review', 'review_reason' => 'lava_refund_notified', 'updated_at' => now()]);
            if ($this->audit->system('module', 'donations.lava_refund_notified', 'donation-order', [
                'order_uuid' => $locked->order_uuid, 'invoice_id' => $invoice,
            ]) === null) {
                throw new RuntimeException('Unable to audit LAVA refund notice.');
            }
        }, 3);
    }

    /** Admin-authorized recovery only. No new invoice and no browser authority. */
    public function recover(string $orderUuid): string
    {
        if (config('donation-payments.callbacks_enabled') !== true) {
            throw new LogicException('LAVA confirmation is unavailable.');
        }
        $credentials = $this->settings->credentialsForDriver('lava');
        [$order, $preparation, $attempt, $intent] = $this->terms($orderUuid, $credentials, null);
        $remote = $this->api->lookup($intent, $credentials, $attempt->invoice_id);
        if ($remote['status'] === 'refund') {
            $this->markRefund($order, $preparation, $remote['id']);

            return 'review';
        }
        if ($remote['status'] !== 'success') {
            if (in_array($remote['status'], ['fail', 'expired'], true)) {
                $this->markClosed($order, $preparation, $remote['id']);
            } elseif ($remote['status'] === 'created') {
                $this->restoreOpenInvoice($order, $preparation, $remote['id']);
            }

            return 'unpaid';
        }
        $payment = new VerifiedPayment($order->order_uuid, $remote['id'], 'received_unsettled',
            $order->currency_code, $order->total_minor);

        return app(DonationPaymentSettlements::class)->recordVerifiedLava($payment);
    }

    /** Restore only an independently confirmed, still-open original invoice. */
    private function restoreOpenInvoice(DonationOrder $order, DonationPaymentPreparation $preparation, string $invoice): void
    {
        DB::transaction(function () use ($order, $preparation, $invoice): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->lockForUpdate()->first();
            if ($attempt === null || $attempt->shop_id !== strtolower($this->settings->credentialsForDriver('lava')['shop_id'] ?? '')
                || $attempt->order_uuid !== $locked->order_uuid || (int) $attempt->amount_minor !== $locked->total_minor
                || $attempt->currency_code !== $locked->currency_code
                || ($attempt->invoice_id !== null && $attempt->invoice_id !== $invoice)) {
                throw new LogicException('Conflicting LAVA invoice reference.');
            }
            if (! in_array($attempt->status, ['creating', 'create_unknown', 'created'], true)
                || $locked->status !== DonationOrder::DRAFT || $locked->expires_at === null || $locked->expires_at->isPast()
                || CarbonImmutable::parse((string) $attempt->checkout_until)->isPast()
                || DB::table('module_donation_payment_receipts')->where('order_id', $locked->id)->exists()) {
                return;
            }
            $url = LavaInvoiceApi::checkoutUrl($invoice);
            if ($attempt->status === 'created' && $attempt->invoice_id === $invoice && $attempt->checkout_url === $url) {
                return;
            }
            DB::table(self::TABLE)->where('id', $attempt->id)->update([
                'invoice_id' => $invoice, 'checkout_url' => $url, 'status' => 'created', 'updated_at' => now(),
            ]);
            if ($this->audit->system('module', 'donations.lava_invoice_recovered', 'donation-order', [
                'order_uuid' => $locked->order_uuid, 'invoice_id' => $invoice,
            ]) === null) {
                throw new RuntimeException('Unable to audit LAVA invoice recovery.');
            }
        }, 3);
    }

    private function markClosed(DonationOrder $order, DonationPaymentPreparation $preparation, string $invoice): void
    {
        DB::transaction(function () use ($order, $preparation, $invoice): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->lockForUpdate()->first();
            if ($attempt === null || $attempt->shop_id !== strtolower($this->settings->credentialsForDriver('lava')['shop_id'] ?? '')
                || $attempt->order_uuid !== $locked->order_uuid || (int) $attempt->amount_minor !== $locked->total_minor
                || $attempt->currency_code !== $locked->currency_code
                || ($attempt->invoice_id !== null && $attempt->invoice_id !== $invoice)) {
                throw new LogicException('Conflicting LAVA invoice reference.');
            }
            if (! in_array($attempt->status, ['creating', 'create_unknown', 'created'], true)) {
                return; // Never downgrade a confirmed payment or refund.
            }
            DB::table(self::TABLE)->where('id', $attempt->id)->update([
                'invoice_id' => $invoice, 'status' => 'closed', 'updated_at' => now(),
            ]);
            if ($this->audit->system('module', 'donations.lava_invoice_closed', 'donation-order', [
                'order_uuid' => $locked->order_uuid, 'invoice_id' => $invoice,
            ]) === null) {
                throw new RuntimeException('Unable to audit LAVA closure.');
            }
        }, 3);
    }

    /**
     * @param  array<string,string>  $credentials
     * @param  array<string,mixed>  $data
     */
    private function confirm(string $orderUuid, array $credentials, array $data): VerifiedPayment
    {
        [$order, $preparation, , $intent] = $this->terms($orderUuid, $credentials, $data);
        $invoice = strtolower((string) $data['invoice_id']);
        $remote = $this->api->lookup($intent, $credentials, $invoice);
        if ($remote['status'] === 'refund') {
            $this->markRefund($order, $preparation, $remote['id']);
        }
        if ($remote['status'] !== 'success') {
            // A provider state can lag its webhook. Retry rather than acknowledge.
            throw new RuntimeException('LAVA API has not confirmed payment.');
        }

        // Gross RUB amount was independently confirmed by the merchant API.
        // Never infer fees or net proceeds from the callback.
        return new VerifiedPayment($order->order_uuid, $remote['id'], 'received_unsettled',
            $order->currency_code, $order->total_minor);
    }

    /**
     * @param  array<string,string>  $credentials
     * @param  array<string,mixed>|null  $data
     * @return array{DonationOrder,DonationPaymentPreparation,stdClass,PaymentIntent}
     */
    private function terms(string $orderUuid, array $credentials, ?array $data): array
    {
        if (DB::transactionLevel() !== 0 || ! Str::isUuid($orderUuid) || $orderUuid !== strtolower($orderUuid)) {
            throw new InvalidArgumentException('Invalid LAVA order reference.');
        }
        app(LavaProvider::class)->assertConfiguration($credentials, 'live');
        $order = DonationOrder::query()->where('order_uuid', $orderUuid)->first();
        if ($order === null) {
            throw new InvalidArgumentException('Unknown LAVA order.');
        }
        $order->bonusSnapshot();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'lava')->first();
        if ($preparation === null || $preparation->mode !== 'live'
            || $preparation->provider_label !== $orderUuid || $preparation->checkout_method !== 'GET'
            || $preparation->payer_amount_minor !== $order->total_minor || $preparation->currency_code !== $order->currency_code
            || $order->currency_code !== 'RUB' || $order->exponent !== 2 || $order->total_minor < 1) {
            throw new InvalidArgumentException('LAVA order was not prepared.');
        }
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null || $attempt->order_uuid !== $orderUuid
            || $attempt->shop_id !== strtolower($credentials['shop_id'])
            || (int) $attempt->amount_minor !== $order->total_minor || $attempt->currency_code !== $order->currency_code
            || ! in_array($attempt->status, ['creating', 'create_unknown', 'created', 'confirmed', 'refund_notified', 'closed'], true)
            || ($attempt->invoice_id !== null && (! is_string($attempt->invoice_id) || ! Str::isUuid($attempt->invoice_id)))) {
            throw new InvalidArgumentException('LAVA attempt does not match the order.');
        }
        if ($data !== null && (! $this->api->matchesAmount($data['amount'], $order->total_minor)
            || ($attempt->invoice_id !== null && $attempt->invoice_id !== strtolower((string) $data['invoice_id'])))) {
            throw new InvalidArgumentException('LAVA notification does not match the order.');
        }
        $intent = new PaymentIntent($orderUuid, $order->coins, $order->currency_code, $order->total_minor, 2, '', '');

        return [$order, $preparation, $attempt, $intent];
    }
}
