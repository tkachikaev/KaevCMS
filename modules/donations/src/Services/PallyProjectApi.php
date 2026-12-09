<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use KaevCMS\Modules\Donations\Providers\PallyProvider;
use RuntimeException;

/** Shop-scoped read-only probe; never exposes returned bills or follows pagination links. */
final class PallyProjectApi
{
    private const API = 'https://pally.info/api/v1/bill/search';

    /** @param array<string,string> $credentials */
    public function checkConnection(array $credentials): void
    {
        app(PallyProvider::class)->assertConfiguration($credentials, 'live');
        try {
            $response = Http::acceptJson()->withToken($credentials['api_token'])
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)->get(self::API, [
                    'shop_id' => $credentials['shop_id'],
                    'per_page' => 1,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('pally_check_unavailable');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException('pally_check_access');
        }
        if ($response->status() !== 200 || strlen($response->body()) > 131072) {
            throw new RuntimeException('pally_check_unavailable');
        }
        try {
            $payload = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('pally_check_response');
        }
        if (! is_array($payload) || ($payload['success'] ?? null) !== true
            || ! is_array($payload['data'] ?? null) || ! array_is_list($payload['data'])) {
            throw new RuntimeException('pally_check_response');
        }
    }
}
