<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use LogicException;
use RuntimeException;

/** Authenticate the exact callback bytes, then independently check the original payment. */
final class AntilopayVerification
{
    public function __construct(
        private readonly AntilopayInvoiceApi $api,
        private readonly AntilopayInvoiceOperations $operations,
        private readonly DonationProviderSettings $settings,
        private readonly AntilopayReversalEvidence $reversals,
    ) {}

    /** @return array<string,mixed> */
    public static function payload(ProviderCallback $callback): array
    {
        if ($callback->rawBody === '' || strlen($callback->rawBody) > 32768 || $callback->queryString !== '') {
            throw new InvalidArgumentException('Invalid Antilopay notification.');
        }
        try {
            $data = AntilopayInvoiceApi::decodeObject($callback->rawBody);
        } catch (RuntimeException) {
            throw new InvalidArgumentException('Invalid Antilopay JSON notification.');
        }
        if (($data['type'] ?? null) !== 'payment') {
            throw new InvalidArgumentException('Unsupported Antilopay payment event.');
        }
        $reference = $data['order_id'] ?? null;
        if (! is_string($reference) || (! Str::isUuid($reference) && ! AntilopayInvoiceApi::isTestReference($reference)) || $reference !== strtolower($reference)
            || ! AntilopayInvoiceApi::validId($data['payment_id'] ?? null)
            || ($data['currency'] ?? null) !== 'RUB'
            || ! in_array($data['status'] ?? null, ['SUCCESS', 'FAIL', 'CANCEL', 'EXPIRED', 'CHARGEBACK', 'REVERSED'], true)) {
            throw new InvalidArgumentException('Invalid Antilopay payment identity.');
        }

        return $data;
    }

    public function receive(ProviderCallback $callback): string
    {
        if (config('donation-payments.callbacks_enabled') !== true || $callback->queryString !== ''
            || $callback->rawBody === '' || strlen($callback->rawBody) > 32768) {
            throw new LogicException('Antilopay verification unavailable.');
        }
        $credentials = $this->settings->credentialsForDriver('antilopay');
        if (! AntilopayKeys::verify($callback->rawBody, $callback->headers['x-apay-callback'] ?? '', $credentials['callback_key'] ?? '')) {
            throw new InvalidArgumentException('Invalid Antilopay notification signature.');
        }
        $event = AntilopayInvoiceApi::decodeObject($callback->rawBody);
        if (($event['type'] ?? null) === 'refund') {
            return $this->receiveRefund($event, $credentials);
        }
        $data = self::payload($callback);
        $reference = (string) $data['order_id'];
        if (AntilopayInvoiceApi::isTestReference($reference)) {
            return app(AntilopayAdminTests::class)->receive($data, $credentials);
        }
        [$order, $prepared, $intent] = $this->terms($reference);
        if ((array_key_exists('project_identificator', $data) && $data['project_identificator'] !== $credentials['project_id'])
            || (array_key_exists('merchant_extra', $data) && $data['merchant_extra'] !== $reference)) {
            throw new InvalidArgumentException('Antilopay notification scope mismatch.');
        }
        try {
            $original = $this->api->parseMinor($data['original_amount'] ?? null);
        } catch (RuntimeException) {
            throw new InvalidArgumentException('Invalid Antilopay notification amount.');
        }
        if ($original !== $order->total_minor) {
            throw new InvalidArgumentException('Antilopay notification amount mismatch.');
        }

        $inbox = app(AntilopayRefundInbox::class);
        $inbox->rememberPaymentHints($data, $credentials);
        $result = $this->reconcile($order, $prepared, $intent, $credentials, (string) $data['payment_id'], (string) $data['status']);
        if ($inbox->state($credentials['project_id'], (string) $data['payment_id']) === 'pending') {
            throw new RuntimeException('Antilopay signed refund evidence awaits verification.');
        }

        return $result;
    }

    /** Trusted pending-receipt replay or authorized administrator; never creates a new payment. */
    public function recover(string $reference, ?string $expectedId = null): string
    {
        $credentials = $this->settings->credentialsForDriver('antilopay');
        [$order, $prepared, $intent] = $this->terms($reference);

        return $this->reconcile($order, $prepared, $intent, $credentials, $expectedId);
    }

    /** @return array{DonationOrder,DonationPaymentPreparation,PaymentIntent} */
    private function terms(string $reference): array
    {
        if (config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0
            || ! Str::isUuid($reference) || $reference !== strtolower($reference)) {
            throw new LogicException('Antilopay verification unavailable.');
        }
        $order = DonationOrder::query()->where('order_uuid', $reference)->firstOrFail();
        $order->bonusSnapshot();
        $prepared = DonationPaymentPreparation::query()->where('order_id', $order->id)
            ->where('provider_code', 'antilopay')->firstOrFail();
        if ($prepared->mode !== 'live' || $prepared->checkout_method !== 'GET'
            || $prepared->provider_label !== $reference || $order->currency_code !== 'RUB'
            || $order->exponent !== 2 || $prepared->currency_code !== 'RUB'
            || $prepared->payer_amount_minor !== $order->total_minor) {
            throw new InvalidArgumentException('Antilopay order terms mismatch.');
        }

        return [$order, $prepared, new PaymentIntent($reference, $order->coins, 'RUB', $order->total_minor, 2, '', '')];
    }

    /** @param array<string,string> $credentials
     * @param  array{id:string,paymentId:string,status:string,amountMinor:int}|null  $refundNotice
     */
    private function reconcile(DonationOrder $order, DonationPaymentPreparation $prepared, PaymentIntent $intent,
        array $credentials, ?string $expectedId = null, ?string $notificationStatus = null, ?array $refundNotice = null): string
    {
        $reversalNotice = in_array($notificationStatus, ['CHARGEBACK', 'REVERSED'], true);
        $remote = $this->operations->reconcile($prepared, $intent, $credentials, $expectedId, $reversalNotice, $refundNotice);
        if ($reversalNotice && $remote['reversal'] !== 'confirmed') {
            throw new RuntimeException('Antilopay reversal is not confirmed by API.');
        }
        if (in_array($remote['localStatus'], ['refund_notified', 'reversal_pending'], true)) {
            return 'review';
        }
        // A signed success still needs independent API SUCCESS.
        if ($remote['status'] !== 'SUCCESS' || ! in_array($remote['localStatus'], ['payment_verified', 'confirmed'], true)) {
            if ($notificationStatus === 'SUCCESS') {
                throw new RuntimeException('Antilopay payment is not confirmed by API.');
            }

            return 'unpaid';
        }
        // The API's amount and fee fields are retained in the attempt, not
        // misrepresented as the net merchant receipt. The original amount is
        // the immutable order price. All crediting uses the shared WalletGateway.
        $payment = new VerifiedPayment($order->order_uuid, $remote['id'], 'received_unsettled', 'RUB', $remote['originalMinor']);

        return app(DonationPaymentSettlements::class)->recordVerifiedAntilopay($payment, $credentials);
    }

    /** @param array<string,mixed> $event
     * @param  array<string,string>  $credentials
     */
    private function receiveRefund(array $event, array $credentials): string
    {
        $notice = $this->reversals->notification($event);
        if ((array_key_exists('project_identificator', $event) && $event['project_identificator'] !== $credentials['project_id'])
            || (array_key_exists('currency', $event) && $event['currency'] !== 'RUB')) {
            throw new InvalidArgumentException('Antilopay refund notification scope mismatch.');
        }
        $inbox = app(AntilopayRefundInbox::class);
        $inbox->remember($notice, $credentials);
        // V1 refund notifications contain payment_id, not the original order ID.
        $attempt = DB::table('module_donation_antilopay_attempts')->where('payment_id', $notice['paymentId'])
            ->where('project_id', $credentials['project_id'])->first();
        $test = Schema::hasTable('module_donation_antilopay_admin_tests')
            ? DB::table('module_donation_antilopay_admin_tests')->where('payment_id', $notice['paymentId'])
                ->where('project_id', $credentials['project_id'])->first() : null;
        if ($attempt === null && $test === null) {
            throw new RuntimeException('Antilopay refund payment identity is unavailable.');
        }
        if ($test !== null) {
            if ($attempt !== null) {
                throw new RuntimeException('Antilopay refund payment identity is ambiguous.');
            }

            return app(AntilopayAdminTests::class)->receiveRefund((string) $test->reference, $notice, $credentials);
        }
        [$order, $prepared, $intent] = $this->terms((string) $attempt->order_uuid);

        $result = $this->reconcile($order, $prepared, $intent, $credentials, $notice['paymentId'], null, $notice);
        if (! $inbox->acknowledged($credentials['project_id'], $notice)) {
            throw new RuntimeException('Antilopay refund notification awaits independent verification.');
        }

        return $result;
    }
}
