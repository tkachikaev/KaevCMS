<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Providers\LavaProvider;
use LogicException;
use RuntimeException;

/** Merchant invoice API only; no wallet operations or automatic Create retries. */
final class LavaInvoiceApi
{
    private const API = 'https://api.lava.ru/business/invoice/';

    public function __construct(private readonly DonationMoney $money) {}

    /** @param array<string,string> $credentials */
    public function preflight(PaymentIntent $intent, array $credentials, int $minutes): void
    {
        $this->assertTerms($intent, $credentials);
        if ($minutes < 1 || $minutes > 60) {
            throw new InvalidArgumentException('Invalid LAVA invoice lifetime.');
        }

        $site = parse_url((string) config('app.url'));
        foreach ([$intent->notificationUrl, $intent->returnUrl] as $url) {
            $parts = parse_url($url);
            if (
                strlen($url) > 255 || filter_var($url, FILTER_VALIDATE_URL) === false
                || ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            ) {
                throw new InvalidArgumentException('Invalid LAVA notification or return URL.');
            }
            if (
                ! app()->environment('testing')
                && (! is_array($site) || ($site['scheme'] ?? null) !== 'https'
                    || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($site['host'] ?? ''))
                    || ($parts['port'] ?? 443) !== ($site['port'] ?? 443))
            ) {
                throw new InvalidArgumentException('Invalid LAVA notification or return origin.');
            }
        }
    }

    /**
     * The caller must commit a unique local Create claim before calling this method.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:string}
     */
    public function createInvoice(PaymentIntent $intent, array $credentials, int $minutes): array
    {
        $this->preflight($intent, $credentials, $minutes);
        $this->assertOutsideTransaction();
        $fields = json_encode([
            'orderId' => $intent->orderUuid,
            'shopId' => $credentials['shop_id'],
            'hookUrl' => $intent->notificationUrl,
            'successUrl' => $intent->returnUrl,
            'failUrl' => $intent->returnUrl,
            'expire' => $minutes,
        ], JSON_THROW_ON_ERROR);
        // Emit the exact numeric JSON token, without binary floating-point conversion.
        $body = '{"sum":'.$this->money->format($intent->amountMinor, 2).','.substr($fields, 1);
        $data = $this->decode($this->post('create', $body, $credentials['api_key']), true);
        $id = $data['id'] ?? null;
        $url = $data['url'] ?? null;
        if (
            ! is_string($id) || ! Str::isUuid($id)
            || ! is_string($url) || ! self::validCheckoutUrl($url, $id)
            || ($data['status'] ?? null) !== '0'
            || ! $this->matchesShopAndAmount($data, $intent, $credentials)
        ) {
            throw new RuntimeException('LAVA Create response does not match the order.');
        }

        $remote = $this->lookup($intent, $credentials, $id);
        if ($remote['status'] !== 'created') {
            throw new RuntimeException('LAVA invoice requires reconciliation.');
        }

        return ['id' => $remote['id'], 'url' => $url];
    }

    /**
     * Authenticated read-only POST. No invoice creation or settlement.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,status:string}
     */
    public function lookup(PaymentIntent $intent, array $credentials, ?string $invoiceId = null): array
    {
        $this->assertTerms($intent, $credentials);
        $this->assertOutsideTransaction();
        if ($invoiceId !== null && ! Str::isUuid($invoiceId)) {
            throw new InvalidArgumentException('Invalid LAVA invoice ID.');
        }

        $fields = ['shopId' => $credentials['shop_id']];
        $fields[$invoiceId === null ? 'orderId' : 'invoiceId'] = $invoiceId ?? $intent->orderUuid;
        $data = $this->decode($this->post('status', json_encode($fields, JSON_THROW_ON_ERROR), $credentials['api_key']), true);
        $id = $data['id'] ?? null;
        $status = $data['status'] ?? null;
        if (
            ! is_string($id) || ! Str::isUuid($id)
            || ($invoiceId !== null && strtolower($id) !== strtolower($invoiceId))
            || ($data['order_id'] ?? null) !== $intent->orderUuid
            || ! $this->matchesShopAndAmount($data, $intent, $credentials)
            || ! is_string($status) || preg_match('/\A[a-z][a-z_]{0,31}\z/D', $status) !== 1
        ) {
            throw new RuntimeException('LAVA invoice status does not match the order.');
        }

        // Unrecognized statuses must never be treated as proof of payment.
        return ['id' => strtolower($id), 'status' => $status];
    }

    public static function isTestReference(string $reference): bool
    {
        return str_starts_with($reference, 'lava-test-')
            && $reference === strtolower($reference) && Str::isUuid(substr($reference, 10));
    }

    public static function validReference(string $reference): bool
    {
        return $reference === strtolower($reference) && (Str::isUuid($reference) || self::isTestReference($reference));
    }

    public static function checkoutUrl(string $invoiceId): string
    {
        if (! Str::isUuid($invoiceId)) {
            throw new InvalidArgumentException('Invalid LAVA invoice ID.');
        }

        return 'https://pay.lava.ru/invoice/'.strtolower($invoiceId);
    }

    public static function validCheckoutUrl(string $url, string $invoiceId): bool
    {
        return Str::isUuid($invoiceId) && $url === self::checkoutUrl($invoiceId);
    }

    /** @param array<string,string> $credentials */
    public function checkConnection(array $credentials): int
    {
        app(LavaProvider::class)->assertConfiguration($credentials, 'live');
        $body = json_encode(['shopId' => $credentials['shop_id']], JSON_THROW_ON_ERROR);
        $data = $this->decode($this->post('get-available-tariffs', $body, $credentials['api_key']));
        if (! array_is_list($data)) {
            throw new RuntimeException('Invalid LAVA tariffs response.');
        }

        foreach ($data as $tariff) {
            if (
                ! is_array($tariff) || ! is_int($tariff['status'] ?? null)
                || ! is_string($tariff['service_id'] ?? null) || ! is_string($tariff['currency'] ?? null)
            ) {
                throw new RuntimeException('Invalid LAVA tariff record.');
            }
        }

        return count($data);
    }

    /** @param array<string,string> $credentials */
    private function assertTerms(PaymentIntent $intent, array $credentials): void
    {
        app(LavaProvider::class)->assertConfiguration($credentials, 'live');
        $test = self::isTestReference($intent->orderUuid);
        if (
            ! self::validReference($intent->orderUuid)
            || ($test && ($intent->coins !== 0 || $intent->amountMinor < 100 || $intent->amountMinor > 100000))
            || (! $test && $intent->coins < 1)
            || $intent->currencyCode !== 'RUB' || $intent->currencyExponent !== 2
            || $intent->amountMinor < 1
            || $intent->amountMinor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS
        ) {
            throw new InvalidArgumentException('Invalid LAVA invoice terms.');
        }
    }

    /**
     * LAVA Business invoice amounts are RUB. Its SDK does not expose a currency
     * field in the invoice DTO; reject any contradictory currency if present.
     *
     * @param  array<array-key,mixed>  $data
     * @param  array<string,string>  $credentials
     */
    private function matchesShopAndAmount(array $data, PaymentIntent $intent, array $credentials): bool
    {
        $shop = $data['shop_id'] ?? null;

        return is_string($shop) && strtolower($shop) === strtolower($credentials['shop_id'])
            && (! array_key_exists('currency', $data) || $data['currency'] === 'RUB')
            && $this->matchesAmount($data['amount'] ?? null, $intent->amountMinor);
    }

    public function matchesAmount(mixed $value, int $minor): bool
    {
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,8}))?\z/D', $value, $parts) !== 1) {
            return false;
        }
        $fraction = rtrim($parts[2] ?? '', '0');

        return strlen($fraction) <= 2
            && $this->money->format($minor, 2) === $parts[1].'.'.str_pad($fraction, 2, '0');
    }

    private function post(string $method, string $body, string $key): string
    {
        try {
            $response = Http::acceptJson()
                ->withHeaders(['Signature' => hash_hmac('sha256', $body, $key)])
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)
                ->withBody($body, 'application/json')
                ->post(self::API.$method);
        } catch (ConnectionException) {
            throw new RuntimeException('LAVA connection unavailable.');
        }

        if ($response->status() !== 200 || strlen($response->body()) > 131072) {
            throw new RuntimeException('LAVA API did not confirm the request.');
        }

        return $response->body();
    }

    /** @return array<array-key,mixed> */
    private function decode(string $raw, bool $exactAmounts = false): array
    {
        try {
            $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if ($exactAmounts) {
                // Consume quoted strings as whole tokens; preserve the exact decimal lexeme.
                $protected = preg_replace_callback(
                    '~"(?:[^"\\\\]++|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
                    static fn (array $match): string => $match[0][0] === '"' ? $match[0] : '"'.$match[0].'"',
                    $raw,
                );
                if (! is_string($protected)) {
                    throw new RuntimeException('Invalid LAVA API response.');
                }
                $payload = json_decode($protected, true, 32, JSON_THROW_ON_ERROR);
            }
        } catch (JsonException) {
            throw new RuntimeException('Invalid LAVA API response.');
        }

        if (
            ! is_array($payload) || ($payload['status'] ?? null) !== ($exactAmounts ? '200' : 200)
            || ($payload['status_check'] ?? null) !== true
            || ! is_array($payload['data'] ?? null)
            || ($exactAmounts && array_is_list($payload['data']))
        ) {
            throw new RuntimeException('LAVA API did not confirm the request.');
        }

        return $payload['data'];
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('LAVA API requires a committed local transaction.');
        }
    }
}
