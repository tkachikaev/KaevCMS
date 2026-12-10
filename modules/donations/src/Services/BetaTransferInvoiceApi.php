<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Providers\BetaTransferProvider;
use LogicException;
use RuntimeException;
use Throwable;

/** Hosted payment creation and independent transaction evidence. No settlement here. */
final class BetaTransferInvoiceApi
{
    private const API = 'https://merchant.betatransfer.io/api/';

    private const STATUSES = [
        'new', 'pending', 'processing', 'verification', 'checkPayment', 'success',
        'partial_payment', 'cancel', 'not_paid', 'not_paid_timeout', 'error', 'blocked',
    ];

    public function __construct(private readonly BetaTransferMoney $money) {}

    public static function reference(string $uuid): string
    {
        if (! Str::isUuid($uuid) || strtolower($uuid) !== $uuid) {
            throw new InvalidArgumentException('Invalid BetaTransfer order UUID.');
        }

        return str_replace('-', '', $uuid);
    }

    public static function isTestReference(string $reference): bool
    {
        return preg_match('/\Abttest[0-9a-f]{32}\z/D', $reference) === 1;
    }

    private function intentReference(PaymentIntent $intent): string
    {
        if ($intent->coins === 0 && self::isTestReference($intent->orderUuid)) {
            return $intent->orderUuid;
        }

        return self::reference($intent->orderUuid);
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[1-9][0-9]{0,30}\z/D', $id) === 1;
    }

    public static function validCheckoutUrl(mixed $url): bool
    {
        if (! self::validHttpsUrl($url)) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower((string) ($parts['host'] ?? '')),
            ['merchant.betatransfer.io', 'processing.betatransfer.io'], true)
            && ! isset($parts['port']) && ($parts['path'] ?? '') !== '';
    }

    private static function validHttpsUrl(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && isset($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
    }

    /** @param array<string,string> $credentials */
    public function preflight(PaymentIntent $intent, array $credentials): void
    {
        $this->terms($intent, $credentials);
        if (! self::validHttpsUrl($intent->notificationUrl) || ! self::validHttpsUrl($intent->returnUrl)) {
            throw new InvalidArgumentException('BetaTransfer requires HTTPS callback and return URLs.');
        }
        $notify = parse_url($intent->notificationUrl);
        $return = parse_url($intent->returnUrl);
        if (! is_array($notify) || ! is_array($return) || ($notify['path'] ?? '') !== '/payments/betatransfer/notify'
            || isset($notify['query']) || isset($return['query'])
            || strtolower((string) $notify['host']) !== strtolower((string) $return['host'])
            || ($notify['port'] ?? 443) !== ($return['port'] ?? 443)) {
            throw new InvalidArgumentException('BetaTransfer callback origin mismatch.');
        }
        if (! app()->environment('testing')) {
            $origin = parse_url((string) config('app.url'));
            if (! app()->environment('production') || config('app.debug') !== false || config('database.default') !== 'mysql'
                || ! is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
                || strtolower((string) ($origin['host'] ?? '')) !== strtolower((string) $notify['host'])
                || ($origin['port'] ?? 443) !== ($notify['port'] ?? 443)
                || config('donation-payments.callbacks_enabled') !== true) {
                throw new InvalidArgumentException('BetaTransfer checkout environment is unavailable.');
            }
        }
    }

    /** @param array<string,string> $credentials */
    private function terms(PaymentIntent $intent, array $credentials): void
    {
        app(BetaTransferProvider::class)->assertConfiguration($credentials, 'live');
        $this->intentReference($intent);
        $this->money->format($intent->amountMinor, $intent->currencyCode, $intent->currencyExponent);
    }

    /**
     * No paymentSystem: the payer chooses on the hosted form. Do not send
     * unrelated optional fields or card information; sign in the documented
     * order (amount, currency, optional system, orderId, callback, returns).
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:?string}
     */
    public function createInvoice(PaymentIntent $intent, array $credentials): array
    {
        $this->preflight($intent, $credentials);
        $params = [
            'amount' => $this->money->format($intent->amountMinor, $intent->currencyCode, $intent->currencyExponent),
            'currency' => strtolower($intent->currencyCode),
            'orderId' => $this->intentReference($intent),
            'urlResult' => $intent->notificationUrl,
            'urlSuccess' => $intent->returnUrl,
            'urlFail' => $intent->returnUrl,
        ];
        $data = $this->request('payment', $credentials, $params);
        if (($data['status'] ?? null) !== 'success' || ! self::validId($data['id'] ?? null)
            || (array_key_exists('orderId', $data) && $data['orderId'] !== $params['orderId'])) {
            throw new RuntimeException('BetaTransfer Create outcome is unverified.');
        }

        return ['id' => $data['id'], 'url' => self::validCheckoutUrl($data['url'] ?? null) ? $data['url'] : null];
    }

    /**
     * The current Info schema exposes amount, paidAmount and balanceAmount.
     * Retain reported amounts, never mistake merchant balanceAmount for the
     * immutable order total or authorize Wallet credit in this layer.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,status:string,amountMinor:?int,paidMinor:?int,orderMinor:?int,referenceConfirmed:bool,reportedCurrency:string,rawAmount:string,rawPaid:?string,rawOrder:?string}
     */
    public function lookup(PaymentIntent $intent, array $credentials, ?string $expectedId = null, bool $knownLocalId = false): array
    {
        $this->terms($intent, $credentials);
        if ($expectedId !== null && ! self::validId($expectedId)) {
            throw new InvalidArgumentException('Invalid BetaTransfer payment ID.');
        }
        $reference = $this->intentReference($intent);
        $params = $expectedId === null ? ['orderId' => $reference] : ['id' => $expectedId];
        $data = $this->request('info', $credentials, $params);
        $currency = $data['currency'] ?? null;
        $status = $data['status'] ?? null;
        $referenceConfirmed = ($data['orderId'] ?? null) === $reference;
        // Legacy Info may omit orderId. Accept evidence only for an ID already
        // bound locally before this lookup, never an ID supplied by a callback.
        $legacy = ! array_key_exists('orderId', $data) && $knownLocalId && $expectedId !== null;
        if (! self::validId($data['id'] ?? null) || ($expectedId !== null && $data['id'] !== $expectedId)
            || (! $referenceConfirmed && ! $legacy) || ($data['type'] ?? null) !== 'deposit'
            || ! is_string($currency) || preg_match('/\A[A-Za-z]{3}\z/D', $currency) !== 1
            || ! is_string($status) || ! in_array($status, self::STATUSES, true)
            || ! is_string($data['amount'] ?? null)) {
            throw new RuntimeException('BetaTransfer Info does not match the order.');
        }
        $currency = strtoupper($currency);
        // Keep the provider's raw decimal fields even when their monetary
        // semantics differ. Only same-currency, representable amounts become
        // local minor units. Never relabel a settlement currency as the order.
        $rawAmount = $this->decimalField($data['amount']) ?? throw new RuntimeException('Missing BetaTransfer reported amount.');
        $rawPaid = $this->decimalField($data['paidAmount'] ?? null);
        $rawOrder = $this->decimalField($data['orderAmount'] ?? null);
        $amount = $paid = $original = null;
        if ($currency === $intent->currencyCode) {
            try {
                $amount = $this->money->parse($rawAmount, $intent->currencyCode, $intent->currencyExponent);
                $paid = $rawPaid === null ? null : $this->money->parse($rawPaid, $intent->currencyCode, $intent->currencyExponent);
                $original = $rawOrder === null ? null : $this->money->parse($rawOrder, $intent->currencyCode, $intent->currencyExponent);
            } catch (RuntimeException) {
                $amount = $paid = $original = null;
            }
        }

        return ['id' => $data['id'], 'status' => $status, 'amountMinor' => $amount, 'paidMinor' => $paid,
            'orderMinor' => $original, 'referenceConfirmed' => $referenceConfirmed, 'reportedCurrency' => $currency,
            'rawAmount' => $rawAmount, 'rawPaid' => $rawPaid, 'rawOrder' => $rawOrder];
    }

    private function decimalField(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,18})?\z/D', $value) !== 1) {
            throw new RuntimeException('Invalid BetaTransfer reported amount.');
        }

        return $value;
    }

    /** @param array<string,string> $credentials
     * @param  array<string,string>  $params
     * @return array<string,mixed>
     */
    private function request(string $operation, array $credentials, array $params): array
    {
        if (DB::transactionLevel() !== 0 || ! in_array($operation, ['payment', 'info'], true)) {
            throw new LogicException('BetaTransfer API requires a committed transaction.');
        }
        $params['sign'] = md5(implode('', $params).$credentials['api_secret']);
        $url = self::API.$operation.'?'.http_build_query(['token' => $credentials['api_key']], '', '&', PHP_QUERY_RFC3986);
        try {
            $response = Http::asForm()->acceptJson()->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)->post($url, $params);
        } catch (Throwable) {
            // Do not leak a credential-bearing URL via the exception.
            throw new RuntimeException('BetaTransfer API is unavailable.');
        }
        if ($response->status() !== 200 || strlen($response->body()) > 131072) {
            throw new RuntimeException('BetaTransfer API did not confirm the request.');
        }

        return self::decodeObject($response->body());
    }

    /** Preserve numeric JSON tokens as exact strings, without PHP float rounding.
     * @return array<string,mixed>
     */
    public static function decodeObject(string $raw): array
    {
        try {
            json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $protected = preg_replace_callback(
                '~"(?:[^"\\\\]++|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
                static fn (array $match): string => $match[0][0] === '"' ? $match[0] : '"'.$match[0].'"',
                $raw,
            );
            if (! is_string($protected)) {
                throw new RuntimeException('Invalid BetaTransfer response.');
            }
            $data = json_decode($protected, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid BetaTransfer JSON response.');
        }
        if (! is_array($data) || array_is_list($data) || array_key_exists('error', $data) || array_key_exists('errors', $data)) {
            throw new RuntimeException('BetaTransfer API returned no usable evidence.');
        }

        return $data;
    }
}
