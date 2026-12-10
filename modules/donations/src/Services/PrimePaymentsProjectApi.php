<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use KaevCMS\Modules\Donations\Exceptions\PrimePaymentsApiException;
use KaevCMS\Modules\Donations\Providers\PrimePaymentsProvider;

/** Only the documented, read-only API v2 project information request. */
final class PrimePaymentsProjectApi
{
    private const API = 'https://pay.primepayments.io/API/v2/';

    /**
     * @param  array<string,string>  $credentials
     * @return array{status:string,rub_methods:int,currency_methods:array<string,int>}
     */
    public function checkConnection(array $credentials): array
    {
        app(PrimePaymentsProvider::class)->assertConfiguration($credentials, 'live');
        $action = 'getProjectInfo';
        $project = $credentials['project_id'];

        try {
            $response = Http::asForm()->acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)
                ->post(self::API, [
                    'action' => $action,
                    'project' => $project,
                    'sign' => md5($credentials['secret_1'].$action.$project),
                ]);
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
            $payload = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }

        if (is_array($payload) && ($payload['status'] ?? null) === 'ERROR') {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::REJECTED);
        }
        $result = is_array($payload) && ($payload['status'] ?? null) === 'OK' ? ($payload['result'] ?? null) : null;
        $status = is_array($result) ? ($result['status'] ?? null) : null;
        if (! is_string($status) || ! in_array($status, ['ACTIVE', 'MODERATION', 'DEVELOPMENT', 'VIEWED', 'BLOCKED', 'DECLINED', 'ARCHIVED'], true)) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }
        $ways = $result['payWays'] ?? ($status === 'ACTIVE' ? null : []);
        if (! is_array($ways)) {
            throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
        }
        $counts = [];
        foreach (app(PrimePaymentsProvider::class)->supportedCurrencies() as $currency) {
            $methods = $ways[$currency] ?? [];
            if (! is_array($methods) || count($methods) > 100) {
                throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
            }
            foreach ($methods as $method => $details) {
                if (preg_match('/\A[1-9][0-9]{0,5}\z/D', (string) $method) !== 1 || ! is_array($details) || $details === []) {
                    throw new PrimePaymentsApiException(PrimePaymentsApiException::INVALID_RESPONSE);
                }
            }
            $counts[$currency] = count($methods);
        }

        // Retain the old count for existing internal consumers; never expose balances.
        return ['status' => $status, 'rub_methods' => $counts['RUB'], 'currency_methods' => $counts];
    }
}
