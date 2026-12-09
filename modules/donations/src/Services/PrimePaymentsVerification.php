<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Exceptions\InvalidPaymentSignature;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\PrimePaymentsProvider;
use LogicException;
use RuntimeException;
use stdClass;

/** Signed form notifications are hints; only authenticated merchant API evidence can settle. */
final class PrimePaymentsVerification
{
    private const TABLE = 'module_donation_primepayments_attempts';

    public function __construct(
        private readonly PrimePaymentsInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
        private readonly DonationMoney $money,
    ) {}

    /** @return array<string,string> */
    public static function payload(ProviderCallback $callback): array
    {
        if ($callback->rawBody === '' || strlen($callback->rawBody) > 16384 || $callback->queryString !== '') {
            throw new InvalidArgumentException('Invalid PrimePayments notification.');
        }
        // Do not let parse_str(), PHP field normalization, or middleware silently
        // discard duplicate fields or alter signed decimal strings.
        $data = [];
        $pairs = explode('&', $callback->rawBody);
        if (count($pairs) > 32) {
            throw new InvalidArgumentException('Invalid PrimePayments notification.');
        }
        foreach ($pairs as $pair) {
            if (! str_contains($pair, '=') || preg_match('/%(?![0-9a-f]{2})/i', $pair) === 1) {
                throw new InvalidArgumentException('Invalid PrimePayments form.');
            }
            [$key, $value] = explode('=', $pair, 2);
            $key = urldecode($key);
            $value = urldecode($value);
            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/D', $key) !== 1
                || array_key_exists($key, $data) || strlen($value) > 1024
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid PrimePayments form field.');
            }
            $data[$key] = $value;
        }
        $reference = $data['innerID'] ?? '';
        if (! PrimePaymentsInvoiceApi::validReference($reference)
            || PrimePaymentsInvoiceApi::canonicalId($data['orderID'] ?? null) === null
            || PrimePaymentsInvoiceApi::canonicalId($data['project'] ?? null) === null
            || ! in_array($data['action'] ?? '', ['order_payed', 'order_cancel'], true)
            || preg_match('/\A[0-9a-f]{32}\z/iD', $data['sign'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid PrimePayments notification identity.');
        }

        return $data;
    }

    /** @param array<string,string> $data
     * @param array<string,string> $credentials
     */
    public static function assertSignature(array $data, array $credentials): void
    {
        app(PrimePaymentsProvider::class)->assertConfiguration($credentials, 'live');
        if ($data['project'] !== $credentials['project_id']) {
            throw new InvalidArgumentException('PrimePayments project mismatch.');
        }
        if ($data['action'] === 'order_payed') {
            if (preg_match('/\A[1-9][0-9]{0,5}\z/D', $data['payWay'] ?? '') !== 1
                || ! self::decimal($data['sum'] ?? '')
                || ! self::decimal($data['webmaster_profit'] ?? '')) {
                throw new InvalidArgumentException('Invalid PrimePayments signed amount.');
            }
            $signed = $data['orderID'].$data['payWay'].$data['innerID'].$data['sum'].$data['webmaster_profit'];
        } else {
            $signed = $data['orderID'].$data['innerID'];
        }
        if (! hash_equals(md5($credentials['secret_2'].$signed), strtolower($data['sign']))) {
            throw new InvalidPaymentSignature('Invalid PrimePayments signature.');
        }
    }

    private static function decimal(string $value): bool
    {
        return preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?\z/D', $value) === 1;
    }

    /** @param array<string,string> $credentials
     * @return array{DonationOrder,DonationPaymentPreparation,stdClass}
     */
    private function terms(string $reference, array $credentials): array
    {
        if (config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0
            || ! Str::isUuid($reference) || $reference !== strtolower($reference)) {
            throw new LogicException('PrimePayments verification unavailable.');
        }
        app(PrimePaymentsProvider::class)->assertConfiguration($credentials, 'live');
        $order = DonationOrder::query()->where('order_uuid', $reference)->firstOrFail();
        $order->bonusSnapshot();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'primepayments')->firstOrFail();
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($attempt === null || $attempt->project_id !== $credentials['project_id']
            || $attempt->order_uuid !== $reference || $preparation->provider_label !== $reference
            || $preparation->mode !== 'live' || $preparation->checkout_method !== 'GET'
            || $order->currency_code !== 'RUB' || $order->exponent !== 2 || $order->total_minor < 1
            || $preparation->currency_code !== 'RUB' || $attempt->currency_code !== 'RUB'
            || $preparation->payer_amount_minor !== $order->total_minor
            || (int) $attempt->amount_minor !== $order->total_minor
            || PrimePaymentsInvoiceApi::canonicalId($attempt->provider_order_id) === null
            || ! in_array($attempt->status, ['created_unverified', 'created', 'currency_unverified', 'confirmed', 'closed', 'refund_notified'], true)) {
            // A callback cannot assign a previously unknown provider order ID.
            throw new LogicException('PrimePayments invoice is not bound to the original order.');
        }

        return [$order, $preparation, $attempt];
    }

    public function receive(ProviderCallback $callback): string
    {
        $data = self::payload($callback);
        if (PrimePaymentsInvoiceApi::isTestReference($data['innerID'])) {
            return app(PrimePaymentsAdminTests::class)->receive($data);
        }
        $credentials = $this->settings->credentialsForDriver('primepayments');
        self::assertSignature($data, $credentials);
        [$order, $preparation, $attempt] = $this->terms($data['innerID'], $credentials);
        if ($attempt->provider_order_id !== $data['orderID']) {
            throw new InvalidArgumentException('PrimePayments notification invoice mismatch.');
        }
        if ($data['action'] === 'order_payed') {
            $parts = explode('.', $data['sum'], 2);
            if (($data['currency'] ?? '') !== 'RUB'
                || $parts[0].'.'.str_pad($parts[1] ?? '', 2, '0') !== $this->money->format($order->total_minor, 2)) {
                throw new InvalidArgumentException('PrimePayments notification terms mismatch.');
            }
        }

        return $this->reconcile($order, $preparation, $attempt, $credentials, $data['action'] === 'order_payed', $data['action'] === 'order_payed');
    }

    /** Authorized operator / trusted receipt replay only; never assigns a new ID or creates an invoice. */
    public function recover(string $reference): string
    {
        $credentials = $this->settings->credentialsForDriver('primepayments');
        [$order, $preparation, $attempt] = $this->terms($reference, $credentials);

        return $this->reconcile($order, $preparation, $attempt, $credentials, false);
    }

    /** @param array<string,string> $credentials */
    private function reconcile(DonationOrder $order, DonationPaymentPreparation $preparation, stdClass $attempt, array $credentials, bool $expectPaid, bool $allowSettlement = true): string
    {
        $id = (string) $attempt->provider_order_id;
        $remote = $this->api->lookup($id, $order->order_uuid, $order->total_minor, $credentials);
        if (in_array($remote['status'], ['2', '3'], true)) {
            $this->mark($order, $preparation, $id, $credentials, 'refund_notified');

            return 'review';
        }
        if ($remote['status'] !== '1') {
            if (in_array($remote['status'], ['-1', '-2'], true)) {
                $this->mark($order, $preparation, $id, $credentials, 'closed');
            }
            if ($expectPaid) {
                throw new RuntimeException('PrimePayments API has not confirmed payment.');
            }

            return 'unpaid';
        }
        // In the published API example currency is absent, and the callback
        // signature does not cover it. Never treat a claimed RUB as proof.
        if (! $remote['currency_confirmed']) {
            $this->mark($order, $preparation, $id, $credentials, 'currency_unverified');
            if ($expectPaid) {
                throw new RuntimeException('PrimePayments currency is not independently confirmed.');
            }

            return 'currency_unverified';
        }
        if (! $allowSettlement) {
            return 'ignored';
        }
        $payment = new VerifiedPayment($order->order_uuid, $id, 'received_unsettled', 'RUB', $order->total_minor);

        return app(DonationPaymentSettlements::class)->recordVerifiedPrimePayments($payment, $credentials);
    }

    /** @param array<string,string> $credentials */
    private function mark(DonationOrder $order, DonationPaymentPreparation $preparation, string $id, array $credentials, string $status): void
    {
        DB::transaction(function () use ($order, $preparation, $id, $credentials, $status): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->lockForUpdate()->first();
            if ($attempt === null || $attempt->project_id !== $credentials['project_id']
                || $this->settings->credentialsForDriver('primepayments') !== $credentials
                || $attempt->provider_order_id !== $id || $attempt->order_uuid !== $locked->order_uuid
                || (int) $attempt->amount_minor !== $locked->total_minor || $attempt->currency_code !== 'RUB') {
                throw new LogicException('PrimePayments invoice evidence changed.');
            }
            if ($attempt->status === 'refund_notified' || $attempt->status === $status
                || ($status !== 'refund_notified' && $attempt->status === 'confirmed')
                || ($status === 'closed' && $attempt->status === 'currency_unverified')) {
                return;
            }
            DB::table(self::TABLE)->where('id', $attempt->id)->update([
                'status' => $status, 'updated_at' => now(),
            ]);
            if ($status === 'refund_notified') {
                DB::table('module_donation_payment_receipts')->where('order_id', $locked->id)
                    ->where('provider_code', 'primepayments')->where('provider_payment_id', $id)->where('status', 'pending')
                    ->update(['status' => 'review', 'review_reason' => 'primepayments_refund_notified', 'updated_at' => now()]);
            }
            if ($this->audit->system('module', 'donations.primepayments_'.$status, 'donation-order', [
                'order_uuid' => $locked->order_uuid, 'provider_order_id' => $id,
            ]) === null) {
                throw new RuntimeException('Unable to audit PrimePayments evidence.');
            }
        }, 3);
    }
}
