<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use JsonException;
use KaevCMS\Modules\Donations\Providers\AntilopayProvider;
use RuntimeException;

/** Signed read-only project probe. Never creates a payment, refund or withdrawal. */
final class AntilopayProjectApi
{
    private const API = 'https://lk.antilopay.com/api/v1/project/balance';

    /** @param array<string,string> $credentials */
    public function checkConnection(array $credentials): void
    {
        app(AntilopayProvider::class)->assertConfiguration($credentials, 'live');
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('antilopay_check_failed');
        }
        $body = json_encode(['project_identificator' => $credentials['project_id']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'X-Apay-Secret-Id' => $credentials['secret_id'],
                    'X-Apay-Sign-Version' => '1',
                    'X-Apay-Sign' => AntilopayKeys::sign($body, $credentials['secret_key']),
                ])
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)
                ->withBody($body, 'application/json')->post(self::API);
        } catch (ConnectionException) {
            throw new RuntimeException('antilopay_check_unavailable');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException('antilopay_check_access');
        }
        if ($response->status() !== 200 || strlen($response->body()) > 65536) {
            throw new RuntimeException('antilopay_check_unavailable');
        }
        try {
            $data = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('antilopay_check_response');
        }
        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('antilopay_check_response');
        }
        if (array_key_exists('code', $data) && ! in_array($data['code'], [0, '0'], true)) {
            throw new RuntimeException('antilopay_check_access');
        }
        if (($data['project_identificator'] ?? null) !== $credentials['project_id'] || ! is_array($data['rub'] ?? null)) {
            throw new RuntimeException('antilopay_check_response');
        }
        foreach (['available', 'blocked', 'withdraw'] as $field) {
            $amount = $data['rub'][$field] ?? null;
            if ((! is_int($amount) && ! is_float($amount) && ! is_string($amount))
                || ! is_numeric($amount) || ! is_finite((float) $amount)) {
                throw new RuntimeException('antilopay_check_response');
            }
        }
    }
}
