<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Exceptions\PrimePaymentsApiException;
use KaevCMS\Modules\Donations\Providers\PrimePaymentsProvider;
use LogicException;

/** Merchant API only: no credit, payout, refund, or automatic Create retries. */
final class PrimePaymentsInvoiceApi
{
    private const API = 'https://pay.primepayments.io/API/v2/';

    public function __construct(private readonly DonationMoney $money) {}

    public static function supportsCurrency(string $currency): bool
    {
        return in_array($currency, app(PrimePaymentsProvider::class)->supportedCurrencies(), true);
    }

    /** @param array<string,string> $credentials */
    public function assertTerms(PaymentIntent $intent, array $credentials, string $email): void
    {
        app(PrimePaymentsProvider::class)->assertConfiguration($credentials, 'live');
        $test = self::isTestReference($intent->orderUuid);
        if (! self::validReference($intent->orderUuid)
            || ! self::supportsCurrency($intent->currencyCode) || $intent->currencyExponent !== 2
            || ($test ? ($intent->coins !== 0 || $intent->amountMinor < 100 || $intent->amountMinor > 100000)
                : ($intent->coins < 1 || $intent->coins > DonationMoney::MAX_COINS))
            || $intent->amountMinor < 1 || $intent->amountMinor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS
            || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid PrimePayments invoice terms.');
        }
    }

    /**
     * Caller MUST commit the original single-create claim before calling this method.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:?string}
     */
    public function initPayment(PaymentIntent $intent, array $credentials, string $email): array
    {
        $this->assertTerms($intent, $credentials, $email);
        $sum = $this->money->format($intent->amountMinor, 2);
        $action = 'initPayment';
        $project = $credentials['project_id'];
        // Do not request directPay or choose a payment channel; stay at the merchant checkout.
        $fields = [
            'action' => $action, 'project' => $project, 'sum' => $sum,
            'currency' => $intent->currencyCode, 'innerID' => $intent->orderUuid, 'email' => $email,
            'sign' => md5($credentials['secret_1'].$action.$project.$sum.$intent->currencyCode.$intent->orderUuid.$email),
        ];
        if (self::isTestReference($intent->orderUuid)) {
            $fields['needFailNotice'] = '1'; // Documented optional cancellation notification for diagnostics.
        }
        $data = $this->post($fields);
        $id = self::canonicalId($data['order_id'] ?? null);
        if ($id === null) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }
        $url = $data['result'] ?? null;

        // Preserve the returned ID even if the checkout URL cannot be trusted.
        return ['id' => $id, 'url' => is_string($url) && self::validCheckoutUrl($url) ? $url : null];
    }

    /**
     * Status lookup requires a known provider ID; innerID is not a lookup key.
     * Missing currency is expected; callers may rely on the original authenticated signed Create binding, never an unbound recovered ID.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,status:string,currency_confirmed:bool}
     */
    public function lookup(string $id, string $reference, int $amountMinor, array $credentials, string $currency): array
    {
        app(PrimePaymentsProvider::class)->assertConfiguration($credentials, 'live');
        if (! self::supportsCurrency($currency) || self::canonicalId($id) !== $id || ! self::validReference($reference)
            || $amountMinor < 1 || $amountMinor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS) {
            throw new InvalidArgumentException('Invalid PrimePayments lookup terms.');
        }
        $action = 'getOrderInfo';
        $project = $credentials['project_id'];
        $payload = $this->post([
            'action' => $action, 'project' => $project, 'orderID' => $id,
            'sign' => md5($credentials['secret_1'].$action.$project.$id),
        ]);
        $data = $payload['result'] ?? null;
        if (! is_array($data)
            || self::canonicalId($data['order_id'] ?? null) !== $id
            || ($data['innerID'] ?? null) !== $reference
            || ! $this->matchesAmount($data['sum'] ?? null, $amountMinor)
            || (array_key_exists('project', $data) && self::canonicalId($data['project']) !== $project)
            || (array_key_exists('currency', $data) && $data['currency'] !== $currency)) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::MISMATCH);
        }
        $status = $data['pay_status'] ?? null;
        if ((! is_int($status) && ! is_string($status)) || ! in_array((string) $status, ['-2', '-1', '0', '1', '2', '3'], true)) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }

        return ['id' => $id, 'status' => (string) $status, 'currency_confirmed' => ($data['currency'] ?? null) === $currency];
    }

    private function matchesAmount(mixed $value, int $minor): bool
    {
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,2}))?\z/D', $value, $parts) !== 1) {
            return false;
        }

        return $this->money->format($minor, 2) === $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    public static function isTestReference(string $reference): bool
    {
        return str_starts_with($reference, 'primepayments-test-')
            && self::validPlayerReference(substr($reference, strlen('primepayments-test-')));
    }

    public static function validReference(string $reference): bool
    {
        return self::validPlayerReference($reference) || self::isTestReference($reference);
    }

    private static function validPlayerReference(string $reference): bool
    {
        return Str::isUuid($reference) && $reference === strtolower($reference);
    }

    public static function canonicalId(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/\A[1-9][0-9]{0,19}\z/D', (string) $value) === 1
            ? (string) $value : null;
    }

    public static function validCheckoutUrl(string $url): bool
    {
        if (strlen($url) > 2048 || ! str_starts_with($url, 'https://pay.primepayments.io/')
            || preg_match('/[\x00-\x20\x7f\\\\]|%0[0-9a-f]|%7f/i', $url) === 1
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        // Current documented form is under /API/v2/; other paths require live contract review.
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'pay.primepayments.io'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['port']) && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? null, ['/API/v2/order_page.html', '/API/v2//order_page.html'], true);
    }

    /**
     * @param  array<string,string>  $fields
     * @return array<string,mixed>
     */
    private function post(array $fields): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('PrimePayments API requires a committed transaction.');
        }
        try {
            $response = Http::asForm()->acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)->post(self::API, $fields);
        } catch (ConnectionException) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::UNAVAILABLE);
        }
        if ($response->status() !== 200) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::UNAVAILABLE);
        }
        if (strlen($response->body()) > 131072) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }
        try {
            $data = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }
        if (is_array($data) && ($data['status'] ?? null) === 'ERROR') {
            // Do not assume arbitrary ERROR messages prove no invoice exists.
            // The documented initPayment minimum-amount failure is explicit.
            $minimum = $fields['action'] === 'initPayment' && ! array_key_exists('order_id', $data)
                && is_string($data['result'] ?? null)
                && preg_match('/\AMinimal amount: [0-9]{1,12}(?:\.[0-9]{1,2})? (RUB|USD|EUR|UAH)\z/D', $data['result'], $minimumParts) === 1
                && $minimumParts[1] === ($fields['currency'] ?? null);
            throw new PrimePaymentsApiException($minimum ? PrimePaymentsApiException::MINIMUM : PrimePaymentsApiException::REJECTED);
        }
        if (! is_array($data) || ($data['status'] ?? null) !== 'OK') {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }

        return $data;
    }
}
