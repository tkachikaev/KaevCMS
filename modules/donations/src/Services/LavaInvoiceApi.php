<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use KaevCMS\Modules\Donations\Providers\LavaProvider;
use RuntimeException;

/** Read-only merchant diagnostics. No invoice or wallet operations. */
final class LavaInvoiceApi
{
    private const TARIFFS_URL = 'https://api.lava.ru/business/invoice/get-available-tariffs';

    /** @param array<string,string> $credentials */
    public function checkConnection(array $credentials): int
    {
        app(LavaProvider::class)->assertConfiguration($credentials, 'live');
        $body = json_encode(['shopId' => $credentials['shop_id']], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $body, $credentials['api_key']);

        try {
            $response = Http::acceptJson()
                ->withHeaders(['Signature' => $signature])
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)
                ->withBody($body, 'application/json')
                ->post(self::TARIFFS_URL);
        } catch (ConnectionException) {
            throw new RuntimeException('LAVA connection unavailable.');
        }

        if ($response->status() !== 200 || strlen($response->body()) > 131072) {
            throw new RuntimeException('LAVA API did not confirm the request.');
        }

        try {
            $payload = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid LAVA API response.');
        }

        if (
            ! is_array($payload) || ($payload['status'] ?? null) !== 200
            || ($payload['status_check'] ?? null) !== true
            || ! is_array($payload['data'] ?? null) || ! array_is_list($payload['data'])
        ) {
            throw new RuntimeException('Invalid LAVA tariffs response.');
        }

        foreach ($payload['data'] as $tariff) {
            if (
                ! is_array($tariff) || ! is_int($tariff['status'] ?? null)
                || ! is_string($tariff['service_id'] ?? null) || ! is_string($tariff['currency'] ?? null)
            ) {
                throw new RuntimeException('Invalid LAVA tariff record.');
            }
        }

        // Do not infer enabled currencies or webhook validity from an API probe.
        return count($payload['data']);
    }
}
