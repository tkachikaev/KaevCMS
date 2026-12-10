<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Providers\BetaTransferProvider;
use LogicException;
use RuntimeException;

/** Legacy documented form callback, followed by authenticated Info. */
final class BetaTransferVerification
{
    public function __construct(
        private readonly DonationProviderSettings $settings,
        private readonly BetaTransferInvoiceOperations $operations,
        private readonly BetaTransferMoney $money,
    ) {}

    /** @return array<string,string> */
    public static function payload(ProviderCallback $callback): array
    {
        if ($callback->queryString !== '' || $callback->rawBody === '' || strlen($callback->rawBody) > 16384) {
            throw new InvalidArgumentException('Invalid BetaTransfer notification.');
        }
        $data = [];
        foreach (explode('&', $callback->rawBody) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2 || preg_match('/%(?![0-9a-fA-F]{2})/', $pair) === 1) {
                throw new InvalidArgumentException('Invalid BetaTransfer form encoding.');
            }
            $key = urldecode($parts[0]);
            $value = urldecode($parts[1]);
            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/D', $key) !== 1 || array_key_exists($key, $data)
                || strlen($value) > 4096 || count($data) >= 64) {
                throw new InvalidArgumentException('Ambiguous BetaTransfer form data.');
            }
            $data[$key] = $value;
        }
        if (preg_match('/\A(?:bttest)?[0-9a-f]{32}\z/D', $data['orderId'] ?? '') !== 1
            || ! BetaTransferInvoiceApi::validId($data['id'] ?? null)
            || preg_match('/\A[A-Fa-f0-9]{32}\z/D', $data['sign'] ?? '') !== 1
            || preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,18})?\z/D', $data['amount'] ?? '') !== 1
            || preg_match('/\A[A-Za-z]{3}\z/D', $data['currency'] ?? '') !== 1
            || preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,18})?\z/D', $data['orderAmount'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid BetaTransfer callback fields.');
        }

        return $data;
    }

    public function receive(ProviderCallback $callback): string
    {
        $data = self::payload($callback);
        $credentials = $this->settings->credentialsForDriver('betatransfer');
        app(BetaTransferProvider::class)->assertConfiguration($credentials, 'live');
        if (! hash_equals(md5($data['amount'].$data['orderId'].$credentials['api_secret']), strtolower($data['sign']))) {
            throw new InvalidArgumentException('Invalid BetaTransfer callback signature.');
        }
        // Only amount and orderId are signed. Never trust id, currency, status
        // or orderAmount as authority for settlement; Info binds all terms.
        $reference = $data['orderId'];
        if (BetaTransferInvoiceApi::isTestReference($reference)) {
            return app(BetaTransferAdminTests::class)->receive($data, $credentials);
        }
        $uuid = substr($reference, 0, 8).'-'.substr($reference, 8, 4).'-'.substr($reference, 12, 4).'-'.substr($reference, 16, 4).'-'.substr($reference, 20);
        [$order, $prepared, $intent] = $this->terms($uuid);
        try {
            $original = $this->money->parse($data['orderAmount'], $intent->currencyCode, $intent->currencyExponent);
            $amount = $this->money->parse($data['amount'], $intent->currencyCode, $intent->currencyExponent);
        } catch (RuntimeException) {
            throw new InvalidArgumentException('Invalid BetaTransfer callback amount.');
        }
        if (strtoupper($data['currency']) !== $intent->currencyCode || $original !== $intent->amountMinor) {
            throw new InvalidArgumentException('BetaTransfer callback order mismatch.');
        }

        return $this->reconcile($order, $prepared, $intent, $credentials, $data['id'], $amount, true);
    }

    public function recover(string $uuid, ?string $expectedId = null): string
    {
        [$order, $prepared, $intent] = $this->terms($uuid);

        return $this->reconcile($order, $prepared, $intent, $this->settings->credentialsForDriver('betatransfer'), $expectedId);
    }

    /** @return array{DonationOrder,DonationPaymentPreparation,PaymentIntent} */
    private function terms(string $uuid): array
    {
        if (config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0
            || ! Str::isUuid($uuid) || strtolower($uuid) !== $uuid) {
            throw new LogicException('BetaTransfer verification unavailable.');
        }
        $order = DonationOrder::query()->where('order_uuid', $uuid)->firstOrFail();
        $order->bonusSnapshot();
        $prepared = DonationPaymentPreparation::query()->where('order_id', $order->id)->where('provider_code', 'betatransfer')->firstOrFail();
        if ($prepared->mode !== 'live' || $prepared->checkout_method !== 'GET'
            || $prepared->provider_label !== BetaTransferInvoiceApi::reference($uuid)
            || $prepared->currency_code !== $order->currency_code || $prepared->payer_amount_minor !== $order->total_minor) {
            throw new InvalidArgumentException('BetaTransfer immutable terms mismatch.');
        }
        $this->money->format($order->total_minor, $order->currency_code, $order->exponent);

        return [$order, $prepared, new PaymentIntent($uuid, $order->coins, $order->currency_code, $order->total_minor, $order->exponent, '', '')];
    }

    /** @param array<string,string> $credentials */
    private function reconcile(DonationOrder $order, DonationPaymentPreparation $prepared, PaymentIntent $intent,
        array $credentials, ?string $expectedId = null, ?int $signedAmount = null, bool $callback = false): string
    {
        $remote = $this->operations->reconcile($prepared, $intent, $credentials, $expectedId, $signedAmount);
        if ($remote['status'] === 'success' && in_array($remote['localStatus'], ['payment_verified', 'confirmed'], true)) {
            return app(DonationPaymentSettlements::class)->recordVerifiedBetaTransfer(
                new VerifiedPayment($order->order_uuid, $remote['id'], 'received_unsettled', $intent->currencyCode, $intent->amountMinor),
                $credentials,
            );
        }
        if ($remote['localStatus'] === 'verification') {
            if ($callback) {
                throw new RuntimeException('BetaTransfer payment still awaits final verification.');
            }

            return 'unpaid';
        }
        if ($remote['localStatus'] === 'review') {
            if ($callback && in_array($remote['status'], ['new', 'pending', 'processing', 'verification'], true)) {
                throw new RuntimeException('BetaTransfer payment still awaits final verification.');
            }

            return 'review';
        }
        if ($callback) {
            throw new RuntimeException('BetaTransfer payment is not confirmed.');
        }

        return 'unpaid';
    }
}
