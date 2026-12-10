<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use LogicException;
use RuntimeException;
use stdClass;

/** Signed notification plus independent original bill and actual payment verification. */
final class PallyVerification
{
    private const TABLE = 'module_donation_pally_attempts';

    public function __construct(
        private readonly PallyInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string,string> */
    public static function form(ProviderCallback $callback): array
    {
        if ($callback->rawBody === '' || strlen($callback->rawBody) > 16384 || $callback->queryString !== '') {
            throw new InvalidArgumentException('Invalid Pally notification.');
        }
        $data = [];
        $pairs = explode('&', $callback->rawBody);
        if (count($pairs) > 40) {
            throw new InvalidArgumentException('Invalid Pally notification.');
        }
        foreach ($pairs as $pair) {
            if (! str_contains($pair, '=') || preg_match('/%(?![0-9a-f]{2})/i', $pair) === 1) {
                throw new InvalidArgumentException('Invalid Pally form.');
            }
            [$key, $value] = explode('=', $pair, 2);
            $key = urldecode($key);
            $value = urldecode($value);
            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/D', $key) !== 1
                || array_key_exists($key, $data) || strlen($value) > 1024
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid Pally form field.');
            }
            $data[$key] = $value;
        }

        return $data;
    }

    /** @return array<string,string> */
    public static function payload(ProviderCallback $callback): array
    {
        $data = self::form($callback);
        $reference = $data['InvId'] ?? '';
        if ((! Str::isUuid($reference) && ! PallyInvoiceApi::isTestReference($reference)) || $reference !== strtolower($reference)
            || ! PallyInvoiceApi::validId($data['TrsId'] ?? '')
            || ! in_array($data['Status'] ?? '', ['SUCCESS', 'UNDERPAID', 'OVERPAID', 'FAIL'], true)
            || ! in_array($data['CurrencyIn'] ?? '', ['RUB', 'USD', 'EUR'], true)
            || preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?\z/D', $data['OutSum'] ?? '') !== 1
            || preg_match('/\A[0-9a-f]{32}\z/iD', $data['SignatureValue'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid Pally notification identity.');
        }

        return $data;
    }

    public function receive(ProviderCallback $callback): string
    {
        $form = self::form($callback);
        if (array_key_exists('Id', $form)) {
            return $this->receiveDispute($form);
        }
        $data = self::payload($callback);
        $credentials = $this->settings->credentialsForDriver('pally');
        self::assertSignature($data['OutSum'].':'.$data['InvId'], $data['SignatureValue'], $credentials);
        if (PallyInvoiceApi::isTestReference($data['InvId'])) {
            return app(PallyAdminTests::class)->receive($data, $credentials);
        }
        [$order, $preparation, $attempt, $intent] = $this->terms($data['InvId'], $credentials);
        if ($data['Status'] !== 'SUCCESS') {
            // Status is not covered by the signature. Persist only the API's
            // independently confirmed state, not the incoming label.
            if ($data['TrsId'] !== $attempt->invoice_id || $data['CurrencyIn'] !== $order->currency_code) {
                throw new InvalidArgumentException('Pally notification identity mismatch.');
            }

            return $this->reconcile($order, $preparation, $attempt, $intent, $credentials);
        }
        if ($data['CurrencyIn'] !== $order->currency_code || ! $this->api->matchesAmount($data['OutSum'], $order->total_minor)) {
            throw new InvalidArgumentException('Pally notification amount mismatch.');
        }

        return $this->reconcile($order, $preparation, $attempt, $intent, $credentials, null, $data['TrsId']);
    }

    /** @param array<string,string> $credentials */
    public static function assertSignature(string $signed, string $signature, array $credentials): void
    {
        $token = ($credentials['signature_token'] ?? '') !== '' ? $credentials['signature_token'] : ($credentials['api_token'] ?? '');
        if ($token === '' || ! hash_equals(strtoupper(md5($signed.':'.$token)), strtoupper($signature))) {
            throw new InvalidArgumentException('Invalid Pally signature.');
        }
    }

    /** @param array<string,string> $data */
    private function receiveDispute(array $data): string
    {
        $reference = $data['InvId'] ?? '';
        if ((! Str::isUuid($reference) && ! PallyInvoiceApi::isTestReference($reference)) || $reference !== strtolower($reference)
            || ! PallyInvoiceApi::validId($data['Id'] ?? '') || ! PallyInvoiceApi::validId($data['BillId'] ?? '')
            || ! PallyInvoiceApi::validId($data['PaymentId'] ?? '')
            || ! in_array($data['Status'] ?? '', ['SUCCESS', 'FAIL'], true)
            || preg_match('/\A[0-9a-f]{32}\z/iD', $data['SignatureValue'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid Pally reversal notification.');
        }
        $signed = $data['BillId'].':'.$data['PaymentId'].':'.$data['Id'];
        $data['kind'] = array_key_exists('Amount', $data) || array_key_exists('Currency', $data) ? 'refund' : 'chargeback';
        if ($data['kind'] === 'refund') {
            if (preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?\z/D', $data['Amount'] ?? '') !== 1
                || ! in_array($data['Currency'] ?? '', ['RUB', 'USD', 'EUR', 'USDT'], true)) {
                throw new InvalidArgumentException('Invalid Pally refund amount.');
            }
            $signed = $data['Amount'].':'.$data['Currency'].':'.$signed;
        }
        $credentials = $this->settings->credentialsForDriver('pally');
        self::assertSignature($signed, $data['SignatureValue'], $credentials);
        if (PallyInvoiceApi::isTestReference($reference)) {
            return app(PallyAdminTests::class)->receiveDispute($data, $credentials);
        }
        [$order, $prepared, $row, $intent] = $this->terms($reference, $credentials);
        if ($row->invoice_id !== $data['BillId']) {
            throw new InvalidArgumentException('Pally reversal bill mismatch.');
        }
        $bill = $this->api->lookup($intent, $credentials, $data['BillId']);
        $payment = $this->api->lookupPayment($intent, $credentials, $data['BillId'], $data['PaymentId'], $data);
        if ($payment['review']) {
            $this->mark($order, $prepared, $data['BillId'], $credentials,
                $payment['reversal'] === 'confirmed' ? 'refund_notified' : 'reversal_pending');

            return 'review';
        }
        if ($row->status === 'reversal_pending' && $payment['clearEvidence']
            && $bill['status'] === 'SUCCESS' && $payment['paid']) {
            $verified = new VerifiedPayment($order->order_uuid, $payment['id'], 'received_unsettled', $order->currency_code, $order->total_minor);

            return app(DonationPaymentSettlements::class)->recordVerifiedPally($verified, $credentials, $data['BillId'], true);
        }

        return 'ignored';
    }

    /** Authorized operator or trusted pending-receipt replay; never creates a new bill. */
    public function recover(string $reference, ?string $paymentId = null): string
    {
        $credentials = $this->settings->credentialsForDriver('pally');
        [$order, $preparation, $attempt, $intent] = $this->terms($reference, $credentials);

        return $this->reconcile($order, $preparation, $attempt, $intent, $credentials, $paymentId);
    }

    /** Authorized controller only. A supplied ID is not payment evidence. */
    public function recoverUnknown(Admin $admin, string $reference, string $id): string
    {
        $current = auth('admin')->user();
        if (! $current instanceof Admin || ! $admin->exists || ! $admin->is_active
            || (int) $current->getKey() !== (int) $admin->getKey()
            || ! in_array($admin->role, [AdminRole::Owner, AdminRole::Administrator], true)) {
            throw new AuthorizationException;
        }
        $credentials = $this->settings->credentialsForDriver('pally');
        [$order, $preparation, $attempt, $intent] = $this->terms($reference, $credentials, true);
        if (! $this->unknown($attempt) || ! PallyInvoiceApi::validId($id)) {
            throw new LogicException('Pally recovery cannot replace a known bill.');
        }
        $created = CarbonImmutable::parse((string) $attempt->created_at)->utc();
        $this->api->assertShopBill($id, $credentials, $created->subDay()->format('Y-m-d H:i:s'), $created->addDay()->format('Y-m-d H:i:s'));
        $this->api->lookup($intent, $credentials, $id);
        DB::transaction(function () use ($admin, $order, $preparation, $attempt, $id, $credentials): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('id', $attempt->id)->lockForUpdate()->first();
            if ($row === null || ! $this->unknown($row) || $row->shop_id !== $credentials['shop_id']
                || $this->settings->credentialsForDriver('pally') !== $credentials
                || $row->order_uuid !== $locked->order_uuid || (int) $row->preparation_id !== $prepared->id
                || $prepared->order_id !== $locked->id || $prepared->provider_code !== 'pally'
                || $prepared->mode !== 'live' || $prepared->checkout_method !== 'GET'
                || $prepared->provider_label !== $locked->order_uuid
                || ! PallyInvoiceApi::supportsCurrency($locked->currency_code) || $locked->exponent !== 2
                || $row->currency_code !== $locked->currency_code || $prepared->currency_code !== $locked->currency_code
                || (int) $row->amount_minor !== $locked->total_minor || $prepared->payer_amount_minor !== $locked->total_minor
                || DB::table('module_donation_payment_receipts')->where('order_id', $locked->id)->exists()) {
                throw new LogicException('Pally recovery evidence changed.');
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'invoice_id' => $id, 'status' => 'created_unverified', 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.pally_invoice_recovered', $admin,
                'donation-order', ['order_uuid' => $locked->order_uuid, 'invoice_id' => $id]) === null) {
                throw new RuntimeException('Unable to audit Pally invoice recovery.');
            }
        }, 3);

        return $this->recover($reference);
    }

    private function unknown(stdClass $row): bool
    {
        return $row->invoice_id === null && ($row->status === 'create_unknown'
            || ($row->status === 'creating' && CarbonImmutable::parse((string) $row->created_at)->lessThanOrEqualTo(now()->subMinutes(2))));
    }

    /**
     * @param  array<string,string>  $credentials
     * @return array{DonationOrder,DonationPaymentPreparation,stdClass,PaymentIntent}
     */
    private function terms(string $reference, array $credentials, bool $allowUnknown = false): array
    {
        if (config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0
            || ! Str::isUuid($reference) || $reference !== strtolower($reference)) {
            throw new LogicException('Pally verification unavailable.');
        }
        $order = DonationOrder::query()->where('order_uuid', $reference)->firstOrFail();
        $order->bonusSnapshot();
        $prepared = DonationPaymentPreparation::query()->where('order_id', $order->id)->where('provider_code', 'pally')->firstOrFail();
        $row = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->first();
        if ($row === null || $row->shop_id !== ($credentials['shop_id'] ?? '')
            || $row->order_uuid !== $reference || $prepared->provider_label !== $reference
            || $prepared->mode !== 'live' || $prepared->checkout_method !== 'GET'
            || ! PallyInvoiceApi::supportsCurrency($order->currency_code) || $order->exponent !== 2
            || $row->currency_code !== $order->currency_code || $prepared->currency_code !== $order->currency_code
            || (int) $row->amount_minor !== $order->total_minor || $prepared->payer_amount_minor !== $order->total_minor
            || (! ($allowUnknown && $this->unknown($row))
                && (! is_string($row->invoice_id) || ! PallyInvoiceApi::validId($row->invoice_id)
                    || ! in_array($row->status, ['created_unverified', 'created', 'confirmed', 'closed', 'underpaid', 'overpaid', 'reversal_pending', 'refund_notified'], true)))) {
            throw new LogicException('Pally bill is not bound to the original order.');
        }

        return [$order, $prepared, $row, new PaymentIntent($reference, $order->coins, $order->currency_code, $order->total_minor, $order->exponent, '', '')];
    }

    /** @param array<string,string> $credentials */
    private function reconcile(DonationOrder $order, DonationPaymentPreparation $prepared, stdClass $row, PaymentIntent $intent,
        array $credentials, ?string $paymentId = null, ?string $notificationId = null): string
    {
        $billId = (string) $row->invoice_id;
        $bill = $this->api->lookup($intent, $credentials, $billId);
        if ($paymentId === null) {
            $stored = DB::table('module_donation_payment_receipts')->where('order_id', $order->id)
                ->where('provider_code', 'pally')->orderBy('id')->value('provider_payment_id');
            $paymentId = is_string($stored) ? $stored : null;
        }
        if ($bill['status'] !== 'SUCCESS' && $paymentId === null) {
            if ($notificationId !== null) {
                throw new RuntimeException('Pally API has not confirmed the bill.');
            }
            if (in_array($bill['status'], ['UNDERPAID', 'OVERPAID'], true)) {
                $state = strtolower($bill['status']);
                $this->mark($order, $prepared, $billId, $credentials, $state);

                return $state;
            }
            $expired = CarbonImmutable::parse((string) $row->checkout_until)->isPast();
            if (($bill['status'] === 'FAIL' && (! $bill['active'] || (! $bill['activityKnown'] && $expired)))
                || (! $bill['active'] && $bill['status'] === 'NEW' && $expired)) {
                $this->mark($order, $prepared, $billId, $credentials, 'closed');
            } elseif ($bill['active'] && $bill['status'] === 'NEW' && $row->status === 'created_unverified') {
                $this->mark($order, $prepared, $billId, $credentials, 'created');
            }

            return 'unpaid';
        }
        // If TrsId is an actual transaction ID, use the direct authenticated
        // lookup. When it is the documented bill ID, list the bill's payments.
        if ($paymentId === null && $notificationId !== null && $notificationId !== $billId) {
            $paymentId = $notificationId;
        }
        $payment = $this->api->lookupPayment($intent, $credentials, $billId, $paymentId);
        // The published postback describes TrsId as bill ID. If the provider
        // sends the transaction ID instead, match the independently verified ID.
        if ($notificationId !== null && $notificationId !== $billId && $notificationId !== $payment['id']) {
            throw new InvalidArgumentException('Pally notification identity mismatch.');
        }
        if ($payment['review'] || $row->status === 'refund_notified') {
            $this->mark($order, $prepared, $billId, $credentials,
                $row->status === 'refund_notified' || $payment['reversal'] === 'confirmed' ? 'refund_notified' : 'reversal_pending');

            return 'review';
        }
        if ($bill['status'] !== 'SUCCESS' || ! $payment['paid']) {
            if ($notificationId !== null) {
                throw new RuntimeException('Pally API has not confirmed payment.');
            }

            return 'unpaid';
        }
        $verified = new VerifiedPayment($order->order_uuid, $payment['id'], 'received_unsettled', $order->currency_code, $order->total_minor);

        if ($row->status === 'reversal_pending' && ! $payment['clearEvidence']) {
            return 'review';
        }

        return app(DonationPaymentSettlements::class)->recordVerifiedPally($verified, $credentials, $billId,
            $row->status === 'reversal_pending' && $payment['clearEvidence']);
    }

    /** @param array<string,string> $credentials */
    private function mark(DonationOrder $order, DonationPaymentPreparation $prepared, string $billId, array $credentials, string $status): void
    {
        DB::transaction(function () use ($order, $prepared, $billId, $credentials, $status): void {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $locked = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($row === null || $row->invoice_id !== $billId || $row->shop_id !== $credentials['shop_id']
                || $this->settings->credentialsForDriver('pally') !== $credentials || $row->order_uuid !== $locked->order_uuid
                || (int) $row->amount_minor !== $locked->total_minor || $row->currency_code !== $locked->currency_code) {
                throw new LogicException('Pally evidence changed.');
            }
            if ($row->status === $status || $row->status === 'refund_notified'
                || ($row->status === 'reversal_pending' && $status !== 'refund_notified')
                || ($row->status === 'confirmed' && ! in_array($status, ['refund_notified', 'reversal_pending'], true))) {
                return;
            }
            if ($status === 'created' && ($row->status !== 'created_unverified'
                || ! is_string($row->checkout_url) || ! PallyInvoiceApi::validCheckoutUrl($row->checkout_url, $billId)
                || $locked->status !== DonationOrder::DRAFT || $locked->expires_at === null || $locked->expires_at->isPast()
                || CarbonImmutable::parse((string) $row->checkout_until)->isPast())) {
                return;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update(['status' => $status, 'updated_at' => now()]);
            if ($status === 'refund_notified') {
                DB::table('module_donation_payment_receipts')->where('order_id', $locked->id)
                    ->where('provider_code', 'pally')->where('status', 'pending')
                    ->update(['status' => 'review', 'review_reason' => 'pally_refund_notified', 'updated_at' => now()]);
            }
            $this->auditOrFail($locked, $status, $billId);
        }, 3);
    }

    private function auditOrFail(DonationOrder $order, string $status, string $billId): void
    {
        if ($this->audit->system('module', 'donations.pally_'.$status, 'donation-order', [
            'order_uuid' => $order->order_uuid, 'invoice_id' => $billId,
        ]) === null) {
            throw new RuntimeException('Unable to audit Pally evidence.');
        }
    }
}
