<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Providers\EnotProvider;
use LogicException;
use RuntimeException;

/** Shop API only. No automatic POST retries or wallet mutations. */
final class EnotInvoiceApi
{
    private const API = 'https://api.enot.io/invoice/';

    public function __construct(private readonly DonationMoney $money) {}

    /** @param array<string,string> $credentials */
    public function preflight(PaymentIntent $intent, array $credentials, int $minutes): void
    {
        app(EnotProvider::class)->assertConfiguration($credentials, 'live');
        if (
            self::validReference($intent->orderUuid) === false
            || $intent->currencyExponent !== 2
            || in_array($intent->currencyCode, app(EnotProvider::class)->supportedCurrencies(), true) === false
            || $intent->amountMinor < 1
            || $intent->amountMinor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS
            || $minutes < 1 || $minutes > 60
        ) {
            throw new InvalidArgumentException('Invalid ENOT invoice terms.');
        }
        foreach ([[$intent->notificationUrl, 500], [$intent->returnUrl, 255]] as [$url, $max]) {
            $parts = parse_url($url);
            if (
                strlen($url) > $max || filter_var($url, FILTER_VALIDATE_URL) === false
                || is_array($parts) === false || ($parts['scheme'] ?? null) !== 'https'
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
                || (app()->environment('testing') === false && self::matchesSiteOrigin($parts) === false)
            ) {
                throw new InvalidArgumentException('Invalid ENOT return or webhook URL.');
            }
        }
    }

    /**
     * Called only after a durable local create claim. JSON amount is emitted as
     * an exact decimal numeric token, not a PHP float or browser-supplied value.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:string}
     */
    public function createInvoice(PaymentIntent $intent, array $credentials, int $minutes): array
    {
        $this->preflight($intent, $credentials, $minutes);
        $this->assertOutsideTransaction();
        $fields = [
            'shop_id' => $credentials['shop_id'],
            'order_id' => $intent->orderUuid,
            'currency' => $intent->currencyCode,
            'hook_url' => $intent->notificationUrl,
            'success_url' => $intent->returnUrl,
            'fail_url' => $intent->returnUrl,
            'expire' => $minutes,
        ];
        if (str_starts_with($intent->orderUuid, 'enot-test-')) {
            $fields['comment'] = 'KaevCMS administrator test payment';
        }
        $payload = json_encode($fields, JSON_THROW_ON_ERROR);
        $body = '{"amount":'.$this->money->format($intent->amountMinor, 2).','.substr($payload, 1);
        try {
            $response = $this->request($credentials)->withBody($body, 'application/json')->post(self::API.'create');
        } catch (ConnectionException) {
            throw new RuntimeException('ENOT create outcome is unknown.');
        }
        $data = $this->decode($response);
        $id = $data['id'] ?? null;
        $url = $data['url'] ?? null;
        if (
            is_string($id) === false || Str::isUuid($id) === false
            || is_string($url) === false || self::validCheckoutUrl($url) === false
            || ($data['currency'] ?? null) !== $intent->currencyCode
            || ($intent->currencyCode === 'RUB' && $this->matchesAmount($data['amount'] ?? null, $intent->amountMinor) === false)
        ) {
            throw new RuntimeException('ENOT invoice response does not match the order.');
        }

        // Create documents its amount in RUB. Invoice info reports the order
        // amount and currency, and confirms the shop and order before any redirect.
        $remote = $this->lookup($intent, $credentials, $id);
        if ($remote['status'] !== 'created') {
            throw new RuntimeException('ENOT invoice requires reconciliation.');
        }

        return ['id' => $remote['id'], 'url' => $url];
    }

    /**
     * Authenticated read-only lookup, not proof of settlement by itself.
     * With no invoice ID, look up the immutable merchant order ID for recovery.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,status:string}
     */
    public function lookup(PaymentIntent $intent, array $credentials, ?string $invoiceId = null): array
    {
        app(EnotProvider::class)->assertConfiguration($credentials, 'live');
        $this->assertOutsideTransaction();
        if (
            self::validReference($intent->orderUuid) === false
            || ($invoiceId !== null && Str::isUuid($invoiceId) === false)
            || $intent->currencyExponent !== 2 || $intent->amountMinor < 1
            || in_array($intent->currencyCode, app(EnotProvider::class)->supportedCurrencies(), true) === false
        ) {
            throw new InvalidArgumentException('Invalid ENOT lookup terms.');
        }
        $query = ['shop_id' => $credentials['shop_id']];
        $query[$invoiceId === null ? 'order_id' : 'invoice_id'] = $invoiceId ?? $intent->orderUuid;
        try {
            $response = $this->request($credentials)->get(self::API.'info', $query);
        } catch (ConnectionException) {
            throw new RuntimeException('ENOT lookup unavailable.');
        }
        $data = $this->decode($response);
        $id = $data['invoice_id'] ?? null;
        $shop = $data['shop_id'] ?? null;
        $status = $data['status'] ?? null;
        if (
            is_string($id) === false || Str::isUuid($id) === false
            || ($invoiceId !== null && strtolower($id) !== strtolower($invoiceId))
            || is_string($shop) === false || strtolower($shop) !== strtolower($credentials['shop_id'])
            || ($data['order_id'] ?? null) !== $intent->orderUuid
            || ($data['currency'] ?? null) !== $intent->currencyCode
            || $this->matchesAmount($data['invoice_amount'] ?? null, $intent->amountMinor) === false
            || is_string($status) === false || in_array($status, ['created', 'success', 'fail', 'expired', 'refund'], true) === false
        ) {
            throw new RuntimeException('ENOT lookup does not match the order.');
        }

        return ['id' => strtolower($id), 'status' => $status];
    }

    /** Reserved test references cannot identify a player order. */
    public static function validReference(string $reference): bool
    {
        if (str_starts_with($reference, 'enot-test-')) {
            $reference = substr($reference, 10);
        }

        return $reference === strtolower($reference) && Str::isUuid($reference);
    }

    /**
     * @param  array<string,string>  $credentials
     * @return list<string>
     */
    public function availableCurrencies(array $credentials): array
    {
        app(EnotProvider::class)->assertConfiguration($credentials, 'live');
        $this->assertOutsideTransaction();
        try {
            $response = $this->request($credentials)->get('https://api.enot.io/shops/'.$credentials['shop_id'].'/payment-tariffs');
        } catch (ConnectionException) {
            throw new RuntimeException('ENOT connection unavailable.');
        }
        $data = $this->decode($response);
        $tariffs = $data['tariffs'] ?? null;
        if (is_array($tariffs) === false || array_is_list($tariffs) === false) {
            throw new RuntimeException('Invalid ENOT tariffs response.');
        }
        $currencies = [];
        foreach ($tariffs as $tariff) {
            if (
                is_array($tariff) && ($tariff['status'] ?? null) === 'enabled'
                && in_array($tariff['currency'] ?? null, app(EnotProvider::class)->supportedCurrencies(), true)
            ) {
                $currencies[] = $tariff['currency'];
            }
        }

        return array_values(array_unique($currencies));
    }

    /** @param array<string,mixed> $parts */
    private static function matchesSiteOrigin(array $parts): bool
    {
        $configured = parse_url((string) config('app.url'));

        return is_array($configured) && ($configured['scheme'] ?? null) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === strtolower((string) ($configured['host'] ?? ''))
            && ($parts['port'] ?? 443) === ($configured['port'] ?? 443);
    }

    public static function validCheckoutUrl(string $url): bool
    {
        return preg_match('/\Ahttps:\/\/enot\.io\/pay\/([0-9a-f-]{36})\z/iD', $url, $matches) === 1
            && Str::isUuid($matches[1]);
    }

    /** @param array<string,string> $credentials */
    private function request(array $credentials): PendingRequest
    {
        return Http::acceptJson()->withHeaders(['x-api-key' => $credentials['api_key']])
            ->timeout(8)->connectTimeout(4)->withOptions(['allow_redirects' => false]);
    }

    /** @return array<string,mixed> */
    private function decode(Response $response): array
    {
        $raw = $response->body();
        if ($response->status() !== 200 || $raw === '' || strlen($raw) > 131072) {
            throw new RuntimeException('ENOT API response unavailable.');
        }
        try {
            // Validate JSON before protecting numeric tokens. Consume quoted
            // strings as whole tokens so digits inside text are not rewritten.
            json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $protected = preg_replace_callback(
                '~"(?:[^"\\\\]++|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
                static fn (array $match): string => $match[0][0] === '"' ? $match[0] : '"'.$match[0].'"',
                $raw,
            );
            if (is_string($protected) === false) {
                throw new RuntimeException('Invalid ENOT API response.');
            }
            $payload = json_decode($protected, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid ENOT API JSON.');
        }
        if (
            is_array($payload) === false || ($payload['status'] ?? null) !== '200'
            || ($payload['status_check'] ?? null) !== true
            || is_array($payload['data'] ?? null) === false || array_is_list($payload['data'])
        ) {
            throw new RuntimeException('ENOT API did not confirm the request.');
        }

        return $payload['data'];
    }

    public function matchesAmount(mixed $value, int $minor): bool
    {
        if (is_string($value) === false || preg_match('/\A(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,8}))?\z/D', $value, $parts) !== 1) {
            return false;
        }
        $fraction = rtrim($parts[2] ?? '', '0');
        if (strlen($fraction) > 2) {
            return false;
        }

        return $this->money->format($minor, 2) === $parts[1].'.'.str_pad($fraction, 2, '0');
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ENOT API requires a committed local transaction.');
        }
    }
}
