<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use App\Services\AuditLogger;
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
use KaevCMS\Modules\Donations\Providers\EnotProvider;
use LogicException;
use RuntimeException;
use stdClass;

/** Signed notifications and merchant-authenticated reconciliation, never checkout creation. */
final class EnotPaymentVerification
{
    private const TABLE = 'module_donation_enot_attempts';

    public function __construct(
        private readonly EnotInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string,mixed> */
    public static function payload(ProviderCallback $callback): array
    {
        if ($callback->rawBody === '' || strlen($callback->rawBody) > 16384 || $callback->queryString !== '') {
            throw new InvalidArgumentException('Invalid ENOT notification.');
        }
        try {
            $object = json_decode($callback->rawBody, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid ENOT notification.');
        }
        if (! $object instanceof stdClass) {
            throw new InvalidArgumentException('Invalid ENOT notification.');
        }
        $data = get_object_vars($object);
        $order = $data['order_id'] ?? null;
        $invoice = $data['invoice_id'] ?? null;
        $status = $data['status'] ?? null;
        $expectedCode = match ($status) {
            'success' => 1,
            'refund' => 20,
            'expired' => 31,
            'fail' => 32,
            default => null,
        };
        if (! is_string($order) || ! EnotInvoiceApi::validReference($order)
            || ! is_string($invoice) || ! Str::isUuid($invoice)
            || $expectedCode === null || ($data['code'] ?? null) !== $expectedCode
            || ($data['type'] ?? null) !== ($status === 'refund' ? 2 : 1)
            || ! is_string($data['amount'] ?? null) || ! is_string($data['currency'] ?? null)) {
            throw new InvalidArgumentException('Invalid ENOT payment event.');
        }

        return $data;
    }

    /** @param array<string,mixed> $data */
    public static function assertSignature(ProviderCallback $callback, array $data, string $key): void
    {
        $signature = $callback->headers['x-api-sha256-signature'] ?? '';
        if ($key === '' || ! preg_match('/\A[0-9a-f]{64}\z/iD', $signature)) {
            throw new InvalidPaymentSignature('Invalid ENOT signature.');
        }
        // ENOT's PHP contract sorts the top-level keys, preserving nested JSON
        // objects. The normative instructions specify unescaped Unicode/slashes.
        ksort($data, SORT_STRING);
        $canonical = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (! hash_equals(hash_hmac('sha256', $canonical, $key), strtolower($signature))) {
            throw new InvalidPaymentSignature('Invalid ENOT signature.');
        }
    }

    /** @param array<string,string> $credentials */
    public function verifySuccess(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        $data = self::payload($callback);
        self::assertSignature($callback, $data, $credentials['webhook_key'] ?? '');
        if ($mode !== 'live' || $data['status'] !== 'success') {
            throw new InvalidArgumentException('ENOT event is not a successful live payment.');
        }

        return $this->confirm((string) $data['order_id'], $credentials, $data);
    }

    public function receive(ProviderCallback $callback): string
    {
        $data = self::payload($callback);
        if (str_starts_with((string) $data['order_id'], 'enot-test-')) {
            return app(EnotAdminTests::class)->receive($callback, $data);
        }
        if ($data['status'] === 'success') {
            return app(DonationPaymentSettlements::class)->receive($callback, 'enot');
        }
        $candidate = DonationPaymentPreparation::query()->where('provider_code', 'enot')
            ->where('provider_label', $data['order_id'])->first();
        if ($candidate === null) {
            throw new InvalidArgumentException('Unknown ENOT preparation.');
        }
        $credentials = null;
        foreach ($this->settings->notificationVerificationCredentials($candidate) as $keys) {
            try {
                self::assertSignature($callback, $data, $keys['webhook_key'] ?? '');
                $credentials = $keys;
                break;
            } catch (InvalidPaymentSignature) {
                continue;
            }
        }
        if ($credentials === null) {
            throw new InvalidPaymentSignature('Invalid ENOT signature.');
        }
        [$order, $preparation, $attempt, $intent] = $this->terms((string) $data['order_id'], $credentials, $data);
        $invoice = strtolower((string) $data['invoice_id']);
        if ($attempt->invoice_id === null) {
            // A signed event alone cannot establish which unknown Create was
            // actually accepted by this merchant.
            $this->api->lookup($intent, $credentials, $invoice);
        }
        if ($data['status'] !== 'refund') {
            // Failed/expired notices are not money evidence, and never close
            // a CMS order that might still receive a late verified payment.
            return 'ignored';
        }

        $this->markRefund($order, $preparation, $invoice);

        return 'refund_notified';
    }

    /** Preserve financial history; never automatically debit an existing wallet. */
    private function markRefund(DonationOrder $order, DonationPaymentPreparation $preparation, string $invoice): void
    {
        DB::transaction(function () use ($order, $preparation, $invoice): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->lockForUpdate()->first();
            if ($attempt === null || ($attempt->invoice_id !== null && $attempt->invoice_id !== $invoice)) {
                throw new LogicException('Conflicting ENOT refund reference.');
            }
            if ($attempt->status === 'refund_notified') {
                return;
            }
            DB::table(self::TABLE)->where('id', $attempt->id)->update([
                'invoice_id' => $invoice, 'status' => 'refund_notified', 'updated_at' => now(),
            ]);
            DB::table('module_donation_payment_receipts')->where('order_id', $locked->id)
                ->where('provider_code', 'enot')->where('provider_payment_id', $invoice)->where('status', 'pending')
                ->update(['status' => 'review', 'review_reason' => 'enot_refund_notified', 'updated_at' => now()]);
            if ($this->audit->system('module', 'donations.enot_refund_notified', 'donation-order', [
                'order_uuid' => $locked->order_uuid, 'invoice_id' => $invoice,
            ]) === null) {
                throw new RuntimeException('Unable to audit ENOT refund notice.');
            }
        }, 3);
    }

    /** Admin-authorized recovery only. No new invoice and no browser authority. */
    public function recover(string $orderUuid): string
    {
        $credentials = $this->settings->credentialsForDriver('enot');
        [$order, $preparation, $attempt, $intent] = $this->terms($orderUuid, $credentials, null);
        $remote = $this->api->lookup($intent, $credentials, $attempt->invoice_id);
        if ($remote['status'] === 'refund') {
            $this->markRefund($order, $preparation, $remote['id']);

            return 'review';
        }
        if ($remote['status'] !== 'success') {
            if (in_array($remote['status'], ['fail', 'expired'], true)) {
                $this->markClosed($order, $preparation, $remote['id']);
            }

            return 'unpaid';
        }
        $payment = new VerifiedPayment($order->order_uuid, $remote['id'], 'received_unsettled',
            $order->currency_code, $order->total_minor);

        return app(DonationPaymentSettlements::class)->recordVerifiedEnot($payment);
    }

    private function markClosed(DonationOrder $order, DonationPaymentPreparation $preparation, string $invoice): void
    {
        DB::transaction(function () use ($order, $preparation, $invoice): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->lockForUpdate()->first();
            if ($attempt === null || ($attempt->invoice_id !== null && $attempt->invoice_id !== $invoice)) {
                throw new LogicException('Conflicting ENOT invoice reference.');
            }
            if (! in_array($attempt->status, ['creating', 'create_unknown', 'created'], true)) {
                return; // Never downgrade a confirmed payment or refund.
            }
            DB::table(self::TABLE)->where('id', $attempt->id)->update([
                'invoice_id' => $invoice, 'status' => 'closed', 'updated_at' => now(),
            ]);
            if ($this->audit->system('module', 'donations.enot_invoice_closed', 'donation-order', [
                'order_uuid' => $locked->order_uuid, 'invoice_id' => $invoice,
            ]) === null) {
                throw new RuntimeException('Unable to audit ENOT closure.');
            }
        }, 3);
    }

    /**
     * @param  array<string,string>  $credentials
     * @param  array<string,mixed>|null  $data
     */
    private function confirm(string $orderUuid, array $credentials, ?array $data = null): VerifiedPayment
    {
        [$order, , $attempt, $intent] = $this->terms($orderUuid, $credentials, $data);
        $invoice = $data === null ? $attempt->invoice_id : strtolower((string) $data['invoice_id']);
        $remote = $this->api->lookup($intent, $credentials, $invoice);
        if ($remote['status'] !== 'success') {
            // A provider state can lag its webhook. Retry rather than acknowledge.
            throw new RuntimeException('ENOT API has not confirmed payment.');
        }

        // ENOT credits the merchant in RUB regardless of the checkout currency.
        // Do not guess net or fees or compare cross-currency amounts.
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
            throw new InvalidArgumentException('Invalid ENOT order reference.');
        }
        app(EnotProvider::class)->assertConfiguration($credentials, 'live');
        $order = DonationOrder::query()->where('order_uuid', $orderUuid)->first();
        if ($order === null) {
            throw new InvalidArgumentException('Unknown ENOT order.');
        }
        $order->bonusSnapshot();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'enot')->first();
        if ($preparation === null || $preparation->mode !== 'live'
            || $preparation->provider_label !== $orderUuid || $preparation->checkout_method !== 'GET'
            || $preparation->payer_amount_minor !== $order->total_minor || $preparation->currency_code !== $order->currency_code
            || $order->exponent !== 2 || $order->total_minor < 1) {
            throw new InvalidArgumentException('ENOT order was not prepared.');
        }
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null || $attempt->order_uuid !== $orderUuid
            || $attempt->shop_id !== strtolower($credentials['shop_id'])
            || (int) $attempt->amount_minor !== $order->total_minor || $attempt->currency_code !== $order->currency_code
            || ! in_array($attempt->status, ['creating', 'create_unknown', 'created', 'confirmed', 'refund_notified', 'closed'], true)
            || ($attempt->invoice_id !== null && (! is_string($attempt->invoice_id) || ! Str::isUuid($attempt->invoice_id)))) {
            throw new InvalidArgumentException('ENOT attempt does not match the order.');
        }
        if ($data !== null && ($data['currency'] !== $order->currency_code
            || ! $this->api->matchesAmount($data['amount'], $order->total_minor)
            || ($attempt->invoice_id !== null && $attempt->invoice_id !== strtolower((string) $data['invoice_id'])))) {
            throw new InvalidArgumentException('ENOT notification does not match the order.');
        }
        $intent = new PaymentIntent($orderUuid, $order->coins, $order->currency_code, $order->total_minor, 2, '', '');

        return [$order, $preparation, $attempt, $intent];
    }
}
