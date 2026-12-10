<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Providers\AntilopayProvider;
use LogicException;
use RuntimeException;

/** Merchant-scoped invoice API. No wallet access and no automatic Create retries. */
final class AntilopayInvoiceApi
{
    private const API = 'https://lk.antilopay.com/api/v1/';

    public function __construct(private readonly DonationMoney $money) {}

    /** @param array<string,string> $credentials */
    public function preflight(PaymentIntent $intent, array $credentials, string $email): void
    {
        $this->assertTerms($intent, $credentials);
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ! self::validReturnUrl($intent->returnUrl)) {
            throw new InvalidArgumentException('Invalid Antilopay checkout contact or return URL.');
        }
    }

    /**
     * Called only after committing a durable Create claim. The CMS account email
     * is the minimum required customer contact; no extra profile data is sent.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:?string}
     */
    public function createInvoice(PaymentIntent $intent, array $credentials, string $email): array
    {
        $this->preflight($intent, $credentials, $email);
        $fields = [
            'project_identificator' => $credentials['project_id'],
            'order_id' => $intent->orderUuid,
            'currency' => 'RUB',
            'product_name' => self::isTestReference($intent->orderUuid) ? 'Administrator test payment' : 'Wallet top-up',
            'product_type' => 'goods',
            'description' => (self::isTestReference($intent->orderUuid) ? 'Administrator test ' : 'Donation order ').$intent->orderUuid,
            'customer' => ['email' => $email],
            'merchant_extra' => $intent->orderUuid,
            'success_url' => $intent->returnUrl,
            'fail_url' => $intent->returnUrl,
        ];
        // API expects a JSON number, not a quoted decimal. Only the server-formatted
        // integer minor-unit amount is inserted; all other fields use JSON encoding.
        $json = json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $body = '{"amount":'.$this->money->format($intent->amountMinor, 2).','.substr($json, 1);
        $data = $this->request('payment/create', $credentials, $body);
        $id = $data['payment_id'] ?? null;
        if (! is_string($id) || ! self::validId($id)) {
            throw new RuntimeException('Invalid Antilopay payment ID.');
        }
        $url = $data['payment_url'] ?? null;

        return ['id' => $id, 'url' => is_string($url) && self::validCheckoutUrl($url) ? $url : null];
    }

    /**
     * Independently authenticated, read-only status by immutable order ID. This
     * also recovers a missing provider ID; project scope is in the signed request.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:?string,status:string,originalMinor:int,amountMinor:int,feeMinor:?int,reversal:string,refundsChecked:bool,refunds:array<string,array{id:string,status:string,amountMinor:int}>}
     */
    public function lookup(PaymentIntent $intent, array $credentials, ?string $expectedId = null): array
    {
        $this->assertTerms($intent, $credentials);
        if ($expectedId !== null && ! self::validId($expectedId)) {
            throw new InvalidArgumentException('Invalid Antilopay payment ID.');
        }
        $data = $this->request('payment/check', $credentials, json_encode([
            'project_identificator' => $credentials['project_id'],
            'order_id' => $intent->orderUuid,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $id = $data['payment_id'] ?? null;
        $status = $data['status'] ?? null;
        $original = $this->parseMinor($data['original_amount'] ?? null);
        $amount = $this->parseMinor($data['amount'] ?? null);
        $fee = array_key_exists('fee', $data) && $data['fee'] !== null ? $this->parseMinor($data['fee']) : null;
        if (! is_string($id) || ! self::validId($id) || ($expectedId !== null && $id !== $expectedId)
            || ($data['order_id'] ?? null) !== $intent->orderUuid || ($data['currency'] ?? null) !== 'RUB'
            || (array_key_exists('project_identificator', $data) && $data['project_identificator'] !== $credentials['project_id'])
            || (array_key_exists('merchant_extra', $data) && $data['merchant_extra'] !== $intent->orderUuid)
            || $original !== $intent->amountMinor || ! is_string($status)
            || ! in_array($status, ['PENDING', 'SUCCESS', 'FAIL', 'CANCEL', 'EXPIRED', 'CHARGEBACK', 'REVERSED'], true)
            || ($status === 'SUCCESS' && $amount < 1)) {
            throw new RuntimeException('Antilopay payment status does not match the order.');
        }
        $reversal = in_array($status, ['CHARGEBACK', 'REVERSED'], true) ? 'confirmed' : 'none';
        $refunds = [];
        if (array_key_exists('refunds', $data)) {
            if (! is_array($data['refunds']) || ! array_is_list($data['refunds']) || count($data['refunds']) > 100) {
                throw new RuntimeException('Invalid Antilopay refund evidence.');
            }
            $ids = [];
            foreach ($data['refunds'] as $refund) {
                if (! is_array($refund) || ! self::validId($refund['refund_id'] ?? null)
                    || in_array($refund['refund_id'], $ids, true)
                    || ! in_array($refund['status'] ?? null, ['COMPLETE', 'FAIL', 'PENDING', 'WAIT_ANSWER'], true)
                    || $this->parseMinor($refund['amount'] ?? null) < 1) {
                    throw new RuntimeException('Invalid Antilopay refund evidence.');
                }
                $ids[] = $refund['refund_id'];
                $refunds['refund:'.$refund['refund_id']] = ['id' => $refund['refund_id'], 'status' => $refund['status'],
                    'amountMinor' => $this->parseMinor($refund['amount'])];
                if ($refund['status'] === 'COMPLETE') {
                    $reversal = 'confirmed';
                } elseif ($reversal === 'none' && in_array($refund['status'], ['PENDING', 'WAIT_ANSWER'], true)) {
                    $reversal = 'pending';
                }
            }
        }
        $url = $data['payment_url'] ?? null;

        return ['id' => $id, 'url' => is_string($url) && self::validCheckoutUrl($url) ? $url : null,
            'status' => $status, 'originalMinor' => $original, 'amountMinor' => $amount,
            'feeMinor' => $fee, 'reversal' => $reversal, 'refundsChecked' => array_key_exists('refunds', $data), 'refunds' => $refunds];
    }

    /** @param array<string,string> $credentials */
    public function lookupRefund(array $credentials, string $paymentId, string $refundId, ?int $amountMinor): string
    {
        app(AntilopayProvider::class)->assertConfiguration($credentials, 'live');
        if (! self::validId($paymentId) || ! self::validId($refundId) || ($amountMinor !== null && $amountMinor < 1)) {
            throw new InvalidArgumentException('Invalid Antilopay refund identity.');
        }
        $data = $this->request('refund/check', $credentials, json_encode([
            'project_identificator' => $credentials['project_id'],
            'refund_id' => $refundId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $status = $data['status'] ?? null;
        $actualAmount = $this->parseMinor($data['amount'] ?? null);
        if (($data['refund_id'] ?? null) !== $refundId || ($data['payment_id'] ?? null) !== $paymentId
            || $actualAmount < 1 || ($amountMinor !== null && $actualAmount !== $amountMinor)
            || (array_key_exists('project_identificator', $data) && $data['project_identificator'] !== $credentials['project_id'])
            || (array_key_exists('currency', $data) && $data['currency'] !== 'RUB')
            || ! is_string($status) || ! in_array($status, ['COMPLETE', 'FAIL', 'PENDING', 'WAIT_ANSWER'], true)) {
            throw new RuntimeException('Antilopay refund evidence does not match the payment.');
        }

        return $status;
    }

    public static function isTestReference(mixed $reference): bool
    {
        return is_string($reference) && str_starts_with($reference, 'antilopay-test-')
            && Str::isUuid(substr($reference, strlen('antilopay-test-'))) && $reference === strtolower($reference);
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $id) === 1;
    }

    /** Only HTTPS on the contracted provider domain, no credentials or custom port. */
    public static function validCheckoutUrl(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && ($host === 'antilopay.com' || str_ends_with($host, '.antilopay.com'))
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && ! isset($parts['fragment']) && ($parts['path'] ?? '') !== '';
    }

    private static function validReturnUrl(string $url): bool
    {
        $parts = parse_url($url);

        return strlen($url) <= 500 && preg_match('/[\x00-\x20\x7f\\\\]/', $url) !== 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false && is_array($parts)
            && ($parts['scheme'] ?? '') === 'https' && isset($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
    }

    public function parseMinor(mixed $value): int
    {
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,12})(?:\.([0-9]{1,8}))?\z/D', $value, $parts) !== 1) {
            throw new RuntimeException('Invalid Antilopay monetary amount.');
        }
        $fraction = rtrim($parts[2] ?? '', '0');
        if (strlen($fraction) > 2) {
            throw new RuntimeException('Invalid Antilopay monetary precision.');
        }
        $minor = (int) $parts[1] * 100 + (int) str_pad($fraction, 2, '0');
        if ($minor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS) {
            throw new RuntimeException('Antilopay amount exceeds local limits.');
        }

        return $minor;
    }

    /** @param array<string,string> $credentials */
    private function assertTerms(PaymentIntent $intent, array $credentials): void
    {
        app(AntilopayProvider::class)->assertConfiguration($credentials, 'live');
        if ((! Str::isUuid($intent->orderUuid) && ! self::isTestReference($intent->orderUuid))
            || $intent->orderUuid !== strtolower($intent->orderUuid) || $intent->currencyCode !== 'RUB'
            || $intent->currencyExponent !== 2 || $intent->amountMinor < 1
            || $intent->amountMinor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS) {
            throw new InvalidArgumentException('Invalid Antilopay invoice terms.');
        }
    }

    /** @param array<string,string> $credentials
     * @return array<string,mixed>
     */
    private function request(string $operation, array $credentials, string $body): array
    {
        if (DB::transactionLevel() !== 0 || ! in_array($operation, ['payment/create', 'payment/check', 'refund/check'], true)) {
            throw new LogicException('Antilopay API requires a committed local transaction.');
        }
        try {
            $response = Http::acceptJson()->withHeaders([
                'X-Apay-Secret-Id' => $credentials['secret_id'],
                'X-Apay-Sign-Version' => '1',
                'X-Apay-Sign' => AntilopayKeys::sign($body, $credentials['secret_key']),
            ])->withOptions(['allow_redirects' => false])->connectTimeout(4)->timeout(8)
                ->withBody($body, 'application/json')->post(self::API.$operation);
        } catch (ConnectionException) {
            throw new RuntimeException('Antilopay connection unavailable.');
        }
        $raw = $response->body();
        if ($response->status() !== 200 || strlen($raw) > 131072) {
            throw new RuntimeException('Antilopay API did not confirm the request.');
        }
        $data = self::decodeObject($raw);
        if (! is_array($data) || array_is_list($data)
            || (array_key_exists('code', $data) && $data['code'] !== '0')) {
            throw new RuntimeException('Antilopay API did not confirm the request.');
        }

        return $data;
    }

    /** @return array<string,mixed> */
    public static function decodeObject(string $raw): array
    {
        try {
            json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            // Preserve decimal tokens before decoding. Never settle money via PHP floats.
            $protected = preg_replace_callback(
                '~"(?:[^"\\\\]++|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
                static fn (array $match): string => $match[0][0] === '"' ? $match[0] : '"'.$match[0].'"',
                $raw,
            );
            if (! is_string($protected)) {
                throw new RuntimeException('Invalid Antilopay API response.');
            }
            $data = json_decode($protected, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid Antilopay API response.');
        }
        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Invalid Antilopay JSON object.');
        }

        return $data;
    }
}
