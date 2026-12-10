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

    private const METHODS_API = 'https://merchant.betatransfer.io/api/payment-system';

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
            // A merchant may hold crypto or other balance units that are not
            // order currencies. Never use balance keys to select order currencies.
            if (! is_string($currency) || preg_match('/\A[A-Za-z0-9_-]{1,24}\z/D', $currency) !== 1
                || ! is_string($amount) || preg_match('/\A-?[0-9]{1,18}(?:\.[0-9]{1,18})?\z/D', $amount) !== 1) {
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

    /**
     * Read merchant-specific order currencies, not settlement currencies.
     * The documented response example is a single method object; the
     * endpoint description also permits a list of method objects.
     *
     * @param  array<string,string>  $credentials
     * @return list<string>
     */
    public function availableOrderCurrencies(array $credentials): array
    {
        app(BetaTransferProvider::class)->assertConfiguration($credentials, 'live');
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('betatransfer_check_failed');
        }
        try {
            $response = Http::acceptJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(4)->timeout(8)->get(self::METHODS_API, [
                    'token' => $credentials['api_key'],
                    'sign' => md5($credentials['api_key'].$credentials['api_secret']),
                ]);
        } catch (Throwable) {
            throw new RuntimeException('betatransfer_check_unavailable');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException('betatransfer_check_access');
        }
        if ($response->status() !== 200 || strlen($response->body()) > 262144) {
            throw new RuntimeException('betatransfer_check_unavailable');
        }
        try {
            $decoded = json_decode($response->body(), true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('betatransfer_check_response');
        }
        if (! is_array($decoded)) {
            throw new RuntimeException('betatransfer_check_response');
        }
        $methods = array_is_list($decoded) ? $decoded : [$decoded];
        if (count($methods) > 200) {
            throw new RuntimeException('betatransfer_check_response');
        }
        $registry = app(DonationCurrencyRegistry::class);
        $currencies = [];
        $recognizedTypes = 0;
        foreach ($methods as $method) {
            if (! is_array($method) || ! is_string($method['paymentSystem'] ?? null)
                || $method['paymentSystem'] === '' || ! is_string($method['type'] ?? null)
                || ! is_array($method['orderCurrency'] ?? null) || count($method['orderCurrency']) > 200) {
                throw new RuntimeException('betatransfer_check_response');
            }
            // Only pay-in methods. A withdrawal-only method does not prove
            // that a merchant can create a purchase in a given currency.
            $type = strtolower($method['type']);
            if (in_array($type, ['withdrawal', 'withdraw', 'payout'], true)) {
                $recognizedTypes++;

                continue;
            }
            if (! in_array($type, ['deposit', 'payment', 'payin', 'refill'], true)) {
                // Unknown direction cannot confirm available purchase currencies.
                continue;
            }
            $recognizedTypes++;
            foreach ($method['orderCurrency'] as $code => $details) {
                if (! is_string($code) || preg_match('/\A[A-Za-z]{3}\z/D', $code) !== 1 || ! is_array($details)) {
                    // Unknown units (e.g. USDT) are not fiat CMS tariff currencies.
                    continue;
                }
                $code = strtoupper($code);
                if ($registry->find($code) !== null) {
                    $currencies[$code] = true;
                }
            }
        }
        if ($recognizedTypes !== count($methods)) {
            throw new RuntimeException('betatransfer_check_response');
        }
        $result = array_keys($currencies);
        sort($result, SORT_STRING);

        return $result;
    }
}
