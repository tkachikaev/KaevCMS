<?php

namespace KaevCMS\Modules\Donations\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use JsonException;
use KaevCMS\Modules\Donations\Providers\BetaTransferProvider;
use RuntimeException;
use Throwable;

/** Authenticated read-only diagnostic; never exposes account data or request URLs. */
final class BetaTransferAccountApi
{
    private const API = 'https://merchant.betatransfer.io/api/account-info';

    /** @param array<string,string> $credentials */
    public function checkConnection(array $credentials): void
    {
        app(BetaTransferProvider::class)->assertConfiguration($credentials, 'live');
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('betatransfer_check_failed');
        }
        // The account-info endpoint signs token + secret with protocol-required MD5.
        // This is not a general-purpose CMS password or signature algorithm.
        $query = [
            'token' => $credentials['api_key'],
            'sign' => md5($credentials['api_key'].$credentials['api_secret']),
        ];
        try {
            $response = Http::acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)->get(self::API, $query);
        } catch (Throwable) {
            // HTTP exceptions can include the credential-bearing query string.
            // Never chain, log or return the original exception.
            throw new RuntimeException('betatransfer_check_unavailable');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException('betatransfer_check_access');
        }
        if ($response->status() !== 200 || strlen($response->body()) > 65536) {
            throw new RuntimeException('betatransfer_check_unavailable');
        }
        try {
            $data = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('betatransfer_check_response');
        }
        if (! is_array($data) || array_is_list($data) || array_key_exists('error', $data)
            || array_key_exists('errors', $data) || ($data['status'] ?? null) === 'error'
            || ! is_array($data['account'] ?? null) || ! is_bool($data['account']['lockAccount'] ?? null)
            || ! is_bool($data['account']['lockWithdrawal'] ?? null)
            || ! is_array($data['balance'] ?? null) || $data['balance'] === [] || count($data['balance']) > 100) {
            throw new RuntimeException('betatransfer_check_response');
        }
        foreach ($data['balance'] as $currency => $amount) {
            if (! is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
                || ! is_string($amount) || preg_match('/\A-?[0-9]{1,18}(?:\.[0-9]{1,12})?\z/D', $amount) !== 1) {
                throw new RuntimeException('betatransfer_check_response');
            }
        }
        if ($data['account']['lockAccount']) {
            throw new RuntimeException('betatransfer_check_locked');
        }
        if ($data['account']['lockWithdrawal']) {
            throw new RuntimeException('betatransfer_check_withdrawal_locked');
        }
    }
}
