<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use KaevCMS\Modules\Donations\Providers\PrimePaymentsProvider;
use RuntimeException;

/** Only the documented, read-only API v2 project information request. */
final class PrimePaymentsProjectApi
{
    private const API = 'https://pay.primepayments.io/API/v2/';

    /**
     * @param  array<string,string>  $credentials
     * @return array{status:string,rub_methods:int}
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
            throw new RuntimeException('PrimePayments connection unavailable.');
        }

        if ($response->status() !== 200 || strlen($response->body()) > 131072) {
            throw new RuntimeException('PrimePayments API did not confirm the request.');
        }
        try {
            $payload = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid PrimePayments project response.');
        }

        $result = is_array($payload) && ($payload['status'] ?? null) === 'OK' ? ($payload['result'] ?? null) : null;
        $status = is_array($result) ? ($result['status'] ?? null) : null;
        if (! is_string($status) || ! in_array($status, ['ACTIVE', 'MODERATION', 'DEVELOPMENT', 'VIEWED', 'BLOCKED', 'DECLINED', 'ARCHIVED'], true)) {
            throw new RuntimeException('Invalid PrimePayments project status.');
        }
        $ways = $result['payWays'] ?? ($status === 'ACTIVE' ? null : []);
        if (! is_array($ways)) {
            throw new RuntimeException('Invalid PrimePayments payment methods.');
        }
        $rub = $ways['RUB'] ?? [];
        if (! is_array($rub) || count($rub) > 100) {
            throw new RuntimeException('Invalid PrimePayments RUB payment methods.');
        }
        foreach ($rub as $method => $details) {
            if (preg_match('/\A[1-9][0-9]{0,5}\z/D', (string) $method) !== 1 || ! is_array($details) || $details === []) {
                throw new RuntimeException('Invalid PrimePayments payment method.');
            }
        }

        // Do not return balances, credentials, provider descriptions or raw JSON.
        return ['status' => $status, 'rub_methods' => count($rub)];
    }
}
