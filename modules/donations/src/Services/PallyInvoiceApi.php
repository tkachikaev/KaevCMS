<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Exceptions\PallyCreateRejected;
use KaevCMS\Modules\Donations\Providers\PallyProvider;
use LogicException;
use RuntimeException;

/** Merchant bill API. No wallet access and no automatic Create retries. */
final class PallyInvoiceApi
{
    private const API = 'https://pally.info/api/v1/bill/';

    public function __construct(private readonly DonationMoney $money) {}

    /** @param array<string,string> $credentials */
    public function preflight(PaymentIntent $intent, array $credentials, int $seconds): void
    {
        $this->assertTerms($intent, $credentials);
        if ($seconds < 60 || $seconds > 3600) {
            throw new InvalidArgumentException('Invalid Pally invoice lifetime.');
        }
    }

    /**
     * The caller must commit a unique local Create claim before calling this method.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,url:?string}
     */
    public function createInvoice(PaymentIntent $intent, array $credentials, int $seconds): array
    {
        $this->preflight($intent, $credentials, $seconds);
        $data = $this->request('create', $credentials, [
            'amount' => $this->money->format($intent->amountMinor, 2),
            'shop_id' => $credentials['shop_id'],
            'order_id' => $intent->orderUuid,
            'currency_in' => $intent->currencyCode,
            'type' => 'normal',
            'payer_pays_commission' => '0',
            'ttl' => (string) $seconds,
        ]);
        $id = $data['bill_id'] ?? null;
        if (! is_string($id) || ! self::validId($id)) {
            throw new RuntimeException('Invalid Pally invoice ID.');
        }
        $url = $data['link_page_url'] ?? null;

        // Preserve the ID even if the returned payment link is unusable.
        return ['id' => $id, 'url' => is_string($url) && self::validCheckoutUrl($url, $id) ? $url : null];
    }

    /**
     * Authenticated read-only status by known bill ID. The documented response
     * omits shop_id; callers must bind this ID to the original shop at Create.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,status:string,active:bool,activityKnown:bool}
     */
    public function lookup(PaymentIntent $intent, array $credentials, string $invoiceId): array
    {
        $this->assertTerms($intent, $credentials);
        if (! self::validId($invoiceId)) {
            throw new InvalidArgumentException('Invalid Pally invoice ID.');
        }
        $data = $this->request('status', $credentials, ['id' => $invoiceId]);
        $status = $data['status'] ?? null;
        if (($data['id'] ?? null) !== $invoiceId
            || ($data['order_id'] ?? null) !== $intent->orderUuid
            || ($data['currency_in'] ?? null) !== $intent->currencyCode
            || ($data['type'] ?? null) !== 'NORMAL'
            || (array_key_exists('shop_id', $data) && $data['shop_id'] !== $credentials['shop_id'])
            || ! $this->matchesAmount($data['amount'] ?? null, $intent->amountMinor)
            || ! is_string($status) || ! in_array($status, ['NEW', 'PROCESS', 'UNDERPAID', 'SUCCESS', 'OVERPAID', 'FAIL'], true)
            || (array_key_exists('active', $data) && ! is_bool($data['active']))) {
            throw new RuntimeException('Pally invoice status does not match the order.');
        }

        // Older documented examples omit active. Explicit false is never openable.
        return ['id' => $invoiceId, 'status' => $status, 'active' => $data['active'] ?? true, 'activityKnown' => array_key_exists('active', $data)];
    }

    /**
     * A NORMAL bill has one successful payment. Verify its actual transaction.
     *
     * @param  array<string,string>  $credentials
     * @param  array<string,string>|null  $dispute
     * @return array{id:string,paid:bool,review:bool,reversal:string,clearEvidence:bool}
     */
    public function lookupPayment(PaymentIntent $intent, array $credentials, string $billId, ?string $paymentId = null, ?array $dispute = null): array
    {
        $this->assertTerms($intent, $credentials);
        if (! self::validId($billId) || ($paymentId !== null && ! self::validId($paymentId))) {
            throw new InvalidArgumentException('Invalid Pally payment identity.');
        }
        if ($paymentId === null) {
            $list = $this->request('payments', $credentials, ['id' => $billId, 'per_page' => '50']);
            if (! is_array($list['data'] ?? null) || ! array_is_list($list['data']) || count($list['data']) > 50) {
                throw new RuntimeException('Invalid Pally payment list.');
            }
            $ids = [];
            foreach ($list['data'] as $row) {
                if (! is_array($row) || ($row['bill_id'] ?? null) !== $billId
                    || ! is_string($row['id'] ?? null) || ! self::validId($row['id'])) {
                    throw new RuntimeException('Invalid Pally payment list entry.');
                }
                if (($row['status'] ?? null) === 'SUCCESS') {
                    $ids[] = $row['id'];
                }
            }
            if (count($ids) !== 1 || ! empty($list['meta']['next_cursor'])) {
                throw new RuntimeException('Pally requires an unambiguous successful payment.');
            }
            $paymentId = $ids[0];
        }

        $payment = $this->request('payment-status', $credentials, [
            'id' => $paymentId, 'refunds' => '1', 'chargeback' => '1',
        ]);
        if (($payment['id'] ?? null) !== $paymentId || ($payment['bill_id'] ?? null) !== $billId
            || ($payment['currency_in'] ?? null) !== $intent->currencyCode
            || ! $this->matchesAmount($payment['amount'] ?? null, $intent->amountMinor)
            || (array_key_exists('shop_id', $payment) && $payment['shop_id'] !== $credentials['shop_id'])
            || ! in_array($payment['status'] ?? null, ['NEW', 'PROCESS', 'UNDERPAID', 'SUCCESS', 'OVERPAID', 'FAIL'], true)) {
            throw new RuntimeException('Pally payment does not match the original bill.');
        }
        $refunded = $payment['refunded_amount'] ?? null;
        $refunds = $payment['refunds'] ?? null;
        $chargeback = $payment['chargeback'] ?? null;
        if (($refunded !== null && (! is_string($refunded) || preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?\z/D', $refunded) !== 1))
            || ($refunds !== null && ! is_array($refunds))
            || ($chargeback !== null && ! is_array($chargeback))
            || ($refunded === null && $refunds === null)) {
            throw new RuntimeException('Pally refund evidence is unavailable.');
        }
        $reversal = $refunded !== null && ! $this->matchesAmount($refunded, 0) ? 'confirmed' : 'none';
        // Failed refund/chargeback attempts are not actual reversals and must
        // not block a normal successful payment.
        $refundRows = $refunds ?? [];
        if (! array_is_list($refundRows)) {
            throw new RuntimeException('Invalid Pally refund list.');
        }
        $chargeRows = $chargeback === null || $chargeback === [] ? []
            : (array_is_list($chargeback) ? $chargeback : [$chargeback]);
        $matched = false;
        foreach (['refund' => $refundRows, 'chargeback' => $chargeRows] as $kind => $rows) {
            foreach ($rows as $item) {
                if (! is_array($item) || ! is_string($item['id'] ?? null) || ! self::validId($item['id'])
                    || ! in_array($item['status'] ?? null, ['NEW', 'PROCESS', 'SUCCESS', 'FAIL'], true)
                    || ($kind === 'refund' && (($item['entity_type'] ?? null) !== 'payment' || ($item['entity_id'] ?? null) !== $paymentId))
                    || ($kind === 'chargeback' && ($item['payment_id'] ?? null) !== $paymentId)) {
                    throw new RuntimeException('Invalid Pally reversal evidence.');
                }
                if ($item['status'] === 'SUCCESS') {
                    $reversal = 'confirmed';
                } elseif ($reversal === 'none' && in_array($item['status'], ['NEW', 'PROCESS'], true)) {
                    $reversal = 'pending';
                }
                if ($dispute !== null && $kind === $dispute['kind'] && $item['id'] === $dispute['Id']
                    && $item['status'] === $dispute['Status']
                    && ($kind === 'chargeback' || (($item['currency'] ?? null) === $dispute['Currency']
                        && self::sameDecimal($item['amount'] ?? null, $dispute['Amount'])))) {
                    $matched = true;
                }
            }
        }
        if ($dispute !== null && ! $matched) {
            throw new RuntimeException('Pally reversal is not independently confirmed.');
        }

        return ['id' => $paymentId, 'paid' => $payment['status'] === 'SUCCESS', 'review' => $reversal !== 'none',
            'reversal' => $reversal, 'clearEvidence' => $refunded !== null && $this->matchesAmount($refunded, 0) && $refunds !== null];
    }

    /** @param array<string,string> $credentials */
    public function assertShopBill(string $id, array $credentials, string $start, string $finish): void
    {
        app(PallyProvider::class)->assertConfiguration($credentials, 'live');
        if (! self::validId($id)) {
            throw new InvalidArgumentException('Invalid Pally recovery bill.');
        }
        $fields = ['shop_id' => $credentials['shop_id'], 'start_date' => $start,
            'finish_date' => $finish, 'per_page' => '50'];
        for ($page = 0; $page < 5; $page++) {
            $result = $this->request('search', $credentials, $fields);
            if (! is_array($result['data'] ?? null) || ! array_is_list($result['data']) || count($result['data']) > 50) {
                throw new RuntimeException('Invalid Pally bill list.');
            }
            foreach ($result['data'] as $row) {
                if (is_array($row) && ($row['id'] ?? null) === $id
                    && (! array_key_exists('shop_id', $row) || $row['shop_id'] === $credentials['shop_id'])) {
                    return;
                }
            }
            $cursor = $result['meta']['next_cursor'] ?? null;
            if (! is_string($cursor) || $cursor === '' || strlen($cursor) > 1024 || $cursor === ($fields['cursor'] ?? null)) {
                break;
            }
            $fields['cursor'] = $cursor;
        }

        throw new RuntimeException('Pally bill not found in the original shop.');
    }

    private static function sameDecimal(mixed $left, string $right): bool
    {
        if (! is_string($left) || preg_match('/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?\z/D', $left) !== 1) {
            return false;
        }
        $normalize = static function (string $value): string {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

            return $whole.'.'.rtrim($fraction, '0');
        };

        return $normalize($left) === $normalize($right);
    }

    public static function isTestReference(string $reference): bool
    {
        return str_starts_with($reference, 'pally-test-')
            && Str::isUuid(substr($reference, 11)) && $reference === strtolower($reference);
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $id) === 1;
    }

    public static function validCheckoutUrl(string $url, string $invoiceId): bool
    {
        return self::validId($invoiceId) && $url === 'https://pally.info/transfer/'.$invoiceId;
    }

    /** @param array<string,string> $credentials */
    private function assertTerms(PaymentIntent $intent, array $credentials): void
    {
        app(PallyProvider::class)->assertConfiguration($credentials, 'live');
        if ((! Str::isUuid($intent->orderUuid) && ! self::isTestReference($intent->orderUuid)) || $intent->orderUuid !== strtolower($intent->orderUuid)
            || ! self::supportsCurrency($intent->currencyCode) || $intent->currencyExponent !== 2
            || (self::isTestReference($intent->orderUuid) ? $intent->coins !== 0 : $intent->coins < 1 || $intent->coins > DonationMoney::MAX_COINS)
            || $intent->amountMinor < 1
            || $intent->amountMinor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS) {
            throw new InvalidArgumentException('Invalid Pally invoice terms.');
        }
    }

    public static function supportsCurrency(string $currency): bool
    {
        return in_array($currency, app(PallyProvider::class)->supportedCurrencies(), true);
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

    /**
     * @param  array<string,string>  $credentials
     * @param  array<string,string>  $fields
     * @return array<array-key,mixed>
     */
    private function request(string $operation, array $credentials, array $fields): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Pally API requires a committed local transaction.');
        }
        try {
            $client = Http::acceptJson()->withToken($credentials['api_token'])
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8);
            $response = match ($operation) {
                'create' => $client->asForm()->post(self::API.'create', $fields),
                'status', 'payments', 'search' => $client->get(self::API.$operation, $fields),
                'payment-status' => $client->get('https://pally.info/api/v1/payment/status', $fields),
                default => throw new LogicException('Unknown Pally API operation.'),
            };
        } catch (ConnectionException) {
            throw new RuntimeException('Pally connection unavailable.');
        }
        $raw = $response->body();
        if ($operation === 'create' && strlen($raw) <= 131072 && in_array($response->status(), [401, 403], true)) {
            $error = json_decode($raw, true, 16);
            if (is_array($error)
                && ! array_key_exists('bill_id', $error) && ! array_key_exists('link_page_url', $error)
                && ! in_array($error['success'] ?? null, [true, 'true', 1, '1'], true)) {
                $code = $error['error'] ?? $error['message'] ?? $error['code'] ?? null;
                if ($response->status() === 401 && in_array($code, ['Unauthenticated', 'Unauthenticated.'], true)) {
                    throw new PallyCreateRejected('access');
                }
                if ($response->status() === 403 && $code === 'api:error.invalid_amount') {
                    throw new PallyCreateRejected('amount');
                }
                if ($response->status() === 403 && in_array($code, [
                    'api:error.merchant_banned', 'api:error.merchant_not_found', 'api:error.shop_not_found',
                    'api:error.shop_not_enabled', 'api:error.access_denied', 'api:error.ip_access_denied', 'api:error.rate-not-found',
                ], true)) {
                    throw new PallyCreateRejected('access');
                }
            }
        }
        if ($response->status() !== 200 || strlen($raw) > 131072) {
            throw new RuntimeException('Pally API did not confirm the request.');
        }
        try {
            // Validate JSON first, then preserve decimal tokens without float conversion.
            json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $protected = preg_replace_callback(
                '~"(?:[^"\\\\]++|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
                static fn (array $match): string => $match[0][0] === '"' ? $match[0] : '"'.$match[0].'"',
                $raw,
            );
            if (! is_string($protected)) {
                throw new RuntimeException('Invalid Pally API response.');
            }
            $data = json_decode($protected, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid Pally API response.');
        }

        if (! is_array($data) || array_is_list($data) || ! in_array($data['success'] ?? null, [true, 'true'], true)) {
            throw new RuntimeException('Pally API did not confirm the request.');
        }

        return $data;
    }
}
