<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Exceptions\PrimePaymentsApiException;
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\PrimePaymentsProvider;
use LogicException;
use RuntimeException;
use stdClass;

/** Real merchant diagnostic invoices, never player orders, receipts or wallet credits. */
final class PrimePaymentsAdminTests
{
    private const TABLE = 'module_donation_primepayments_admin_tests';

    public function __construct(
        private readonly PrimePaymentsInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
        private readonly DonationMoney $money,
    ) {}

    /** @return Collection<int, stdClass> */
    public function recent(Admin $admin): Collection
    {
        $this->authorize($admin);

        if (! Schema::hasTable(self::TABLE)) {
            return collect();
        }
        $query = DB::table(self::TABLE)->where('admin_id', $admin->getKey());
        // Keep old unresolved tests discoverable even after many newer diagnostics.
        $unresolved = (clone $query)->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'currency_unverified', 'refund_pending'])->oldest('id')->limit(10)->get();

        return $unresolved->concat($query->latest('id')->limit(10)->get())->unique('id')->sortByDesc('id')->values();
    }

    public function start(Admin $admin, string $key, string $amount, string $currency = 'RUB'): void
    {
        $this->authorize($admin);
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'signed_create_confirmed') || ! Str::isUuid($key)
            || ! Schema::hasColumn(self::TABLE, 'currency_code') || ! PrimePaymentsInvoiceApi::supportsCurrency($currency)
            || preg_match('/\A(?:[1-9][0-9]{0,2}|1000)(?:\.[0-9]{1,2})?\z/D', $amount) !== 1
            || DB::transactionLevel() !== 0 || config('donation-payments.callbacks_enabled') !== true) {
            throw new InvalidArgumentException('Invalid PrimePayments test request.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        $url = route('payments.primepayments.notify');
        $origin = parse_url((string) config('app.url'));
        $parts = parse_url($url);
        $host = strtolower(trim((string) (is_array($parts) ? ($parts['host'] ?? '') : ''), '[]'));
        if ($minor < 100 || $minor > 100000 || ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost')
            || (! app()->environment('testing') && (! app()->environment('production') || config('app.debug') !== false
                || config('database.default') !== 'mysql' || ! is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
                || strtolower((string) ($origin['host'] ?? '')) !== strtolower((string) ($parts['host'] ?? ''))
                || ($origin['port'] ?? 443) !== ($parts['port'] ?? 443)))) {
            throw new InvalidArgumentException('PrimePayments test is unavailable.');
        }

        $reference = 'primepayments-test-'.strtolower($key);
        $intent = new PaymentIntent($reference, 0, $currency, $minor, 2, $url, '');
        $email = $admin->email; // Explicit test action sends the administrator email to the merchant API.
        $claim = DB::transaction(function () use ($admin, $intent, $reference, $minor, $email, $currency): ?array {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $provider = DonationProviderSetting::query()->whereKey('primepayments')->lockForUpdate()->firstOrFail();
            if (! in_array($currency, $provider->currency_codes ?? [], true)) {
                throw new InvalidArgumentException('Select a saved PrimePayments currency.');
            }
            $credentials = $this->settings->credentialsForDriver('primepayments');
            $this->api->assertTerms($intent, $credentials, $email);
            $previous = DB::table(self::TABLE)->where('reference', $reference)->lockForUpdate()->first();
            if ($previous !== null) {
                if ((int) $previous->admin_id !== (int) $admin->getKey() || (int) $previous->amount_minor !== $minor
                    || $previous->project_id !== $credentials['project_id'] || $previous->currency_code !== $currency) {
                    throw new InvalidArgumentException('Conflicting PrimePayments test reference.');
                }

                return null;
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'reference' => $reference, 'admin_id' => $admin->getKey(), 'project_id' => $credentials['project_id'],
                'amount_minor' => $minor, 'currency_code' => $currency, 'api_status' => 'creating', 'expires_at' => now()->addMinutes(30),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.primepayments_test_started', $admin,
                'donations-primepayments-test', ['reference' => $reference, 'amount_minor' => $minor, 'currency_code' => $currency]) === null) {
                throw new RuntimeException('Unable to audit PrimePayments test.');
            }

            return ['id' => $id, 'credentials' => $credentials];
        }, 3);
        if ($claim === null) {
            return;
        }

        try {
            $invoice = $this->api->initPayment($intent, $claim['credentials'], $email);
        } catch (RuntimeException|LogicException $error) {
            $status = $error instanceof PrimePaymentsApiException && $error->definitelyRejectedCreate()
                ? 'create_rejected' : 'create_unknown';
            DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')
                ->update(['api_status' => $status, 'updated_at' => now()]);
            throw $error;
        }
        // Persist the provider ID before any second HTTP request. Never retry Create.
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')->update([
            'provider_order_id' => $invoice['id'], 'checkout_url' => $invoice['url'], 'signed_create_confirmed' => true,
            'api_status' => 'created_unverified', 'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('PrimePayments test claim changed.');
        }
        $this->refresh($admin, $reference);
    }

    public function refresh(Admin $admin, string $reference, ?string $suppliedId = null): void
    {
        $this->authorize($admin);
        if (! PrimePaymentsInvoiceApi::isTestReference($reference) || config('donation-payments.callbacks_enabled') !== true) {
            throw new InvalidArgumentException('Invalid PrimePayments test reference.');
        }
        $test = DB::table(self::TABLE)->where('reference', $reference)->where('admin_id', $admin->getKey())->first();
        if ($test === null) {
            throw new InvalidArgumentException('Unknown PrimePayments test.');
        }
        $credentials = $this->credentials($test);
        if ($suppliedId !== null) {
            // Manual recovery is limited to the original admin-owned test. A known ID cannot be replaced.
            if (PrimePaymentsInvoiceApi::canonicalId($suppliedId) !== $suppliedId
                || $test->provider_order_id !== null || ! $this->mayRecoverUnknown($test)) {
                throw new InvalidArgumentException('Invalid PrimePayments test recovery ID.');
            }
            $remote = $this->api->lookup($suppliedId, $reference, (int) $test->amount_minor, $credentials, (string) ($test->currency_code ?? 'RUB'));
            $this->record($test, $credentials, $suppliedId, $this->status($remote), null, true);

            return;
        }
        $id = $this->knownId($test);
        $remote = $this->api->lookup($id, $reference, (int) $test->amount_minor, $credentials, (string) ($test->currency_code ?? 'RUB'));
        $this->record($test, $credentials, $id, $this->status($remote, in_array($test->signed_create_confirmed ?? false, [true, 1, '1'], true)), null);
    }

    /** @param array<string,string> $data Reserved namespace, routed before any player settlement. */
    public function receive(array $data): string
    {
        if (config('donation-payments.callbacks_enabled') !== true || ! PrimePaymentsInvoiceApi::isTestReference($data['innerID'])) {
            throw new InvalidArgumentException('Invalid PrimePayments test notification.');
        }
        $test = DB::table(self::TABLE)->where('reference', $data['innerID'])->first();
        if ($test === null) {
            throw new InvalidArgumentException('Unknown PrimePayments test.');
        }
        $credentials = $this->credentials($test);
        PrimePaymentsVerification::assertSignature($data, $credentials);
        $id = $this->knownId($test);
        if ($data['orderID'] !== $id) {
            throw new InvalidArgumentException('PrimePayments test invoice mismatch.');
        }
        $paid = $data['action'] === 'order_payed';
        if ($paid) {
            $parts = explode('.', $data['sum'], 2);
            if (($data['currency'] ?? '') !== ($test->currency_code ?? 'RUB')
                || $parts[0].'.'.str_pad($parts[1] ?? '', 2, '0') !== $this->money->format((int) $test->amount_minor, 2)) {
                throw new InvalidArgumentException('PrimePayments test amount or currency mismatch.');
            }
        }
        $remote = $this->api->lookup($id, $test->reference, (int) $test->amount_minor, $credentials, (string) ($test->currency_code ?? 'RUB'));
        if ($paid && $remote['status'] !== '1' && ! in_array($remote['status'], ['2', '3'], true)) {
            throw new RuntimeException('PrimePayments test payment not confirmed.');
        }
        if (! $paid && ! in_array($remote['status'], ['-1', '-2'], true)) {
            throw new RuntimeException('PrimePayments test cancellation not confirmed.');
        }
        $this->record($test, $credentials, $id, $this->status($remote, in_array($test->signed_create_confirmed ?? false, [true, 1, '1'], true)), $paid ? 'success' : 'fail');

        return 'test';
    }

    /** @param array{id:string,status:string,currency_confirmed:bool} $remote */
    private function status(array $remote, bool $signedCreateConfirmed = false): string
    {
        return match ($remote['status']) {
            '0' => 'created',
            '1' => ($remote['currency_confirmed'] || $signedCreateConfirmed) ? 'success' : 'currency_unverified',
            '-1' => 'fail',
            '-2' => 'expired',
            '2' => 'refund_pending',
            '3' => 'refund',
            default => throw new RuntimeException('Unknown PrimePayments test state.'),
        };
    }

    private function mayRecoverUnknown(stdClass $test): bool
    {
        return $test->api_status === 'create_unknown' || ($test->api_status === 'creating'
            && CarbonImmutable::parse((string) $test->created_at)->lessThanOrEqualTo(now()->subMinutes(2)));
    }

    private function knownId(stdClass $test): string
    {
        $id = PrimePaymentsInvoiceApi::canonicalId($test->provider_order_id);
        if ($id === null) {
            throw new LogicException('PrimePayments test provider ID is unknown; inspect the original invoice in the merchant dashboard.');
        }

        return $id;
    }

    /** @return array<string,string> */
    private function credentials(stdClass $test): array
    {
        $credentials = $this->settings->credentialsForDriver('primepayments');
        app(PrimePaymentsProvider::class)->assertConfiguration($credentials, 'live');
        if ($credentials['project_id'] !== $test->project_id) {
            throw new LogicException('PrimePayments test project changed.');
        }

        return $credentials;
    }

    private function authorize(Admin $admin): void
    {
        $current = auth('admin')->user();
        if (! $current instanceof Admin || ! $admin->exists || ! $admin->is_active
            || (int) $current->getKey() !== (int) $admin->getKey()
            || ! in_array($admin->role, [AdminRole::Owner, AdminRole::Administrator], true)) {
            throw new AuthorizationException;
        }
    }

    /** @param array<string,string> $credentials */
    private function record(stdClass $test, array $credentials, string $id, string $status, ?string $webhook, bool $recoverUnknown = false): void
    {
        DB::transaction(function () use ($test, $credentials, $id, $status, $webhook, $recoverUnknown): void {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->first();
            if ($row === null || ($row->provider_order_id !== $id
                    && ! ($recoverUnknown && $row->provider_order_id === null && $this->mayRecoverUnknown($row)))
                || $row->project_id !== $test->project_id
                || $row->reference !== $test->reference || (int) $row->amount_minor !== (int) $test->amount_minor
                || ($row->currency_code ?? 'RUB') !== ($test->currency_code ?? 'RUB')
                || $this->credentials($row) !== $credentials) {
                throw new LogicException('PrimePayments test evidence changed.');
            }
            // Refund outranks earlier paid events; stale cancellation cannot undo them.
            if ($row->api_status === 'refund' || $status === 'refund') {
                $status = 'refund';
            } elseif ($row->api_status === 'refund_pending') {
                $status = 'refund_pending';
            } elseif ($status !== 'refund_pending' && $row->api_status === 'success') {
                $status = 'success';
            } elseif ($row->api_status === 'currency_unverified' && in_array($status, ['created', 'expired', 'fail'], true)) {
                $status = 'currency_unverified';
            } elseif (in_array($row->api_status, ['expired', 'fail'], true) && $status === 'created') {
                $status = $row->api_status; // A stale open lookup cannot re-expose a closed invoice.
            }
            $updates = ['provider_order_id' => $id, 'api_status' => $status, 'updated_at' => now()];
            if ($webhook !== null && $row->webhook_status !== 'success' && $row->webhook_status !== $webhook) {
                $updates['webhook_status'] = $webhook;
                $updates['webhook_at'] = now();
            }
            if ($row->api_status === $status && $row->provider_order_id === $id && ! isset($updates['webhook_status'])) {
                return;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update($updates);
            if ($this->audit->system('module', 'donations.primepayments_test_checked', 'donations-primepayments-test', [
                'reference' => $row->reference, 'provider_order_id' => $id, 'status' => $status, 'webhook' => $webhook ?? '',
            ]) === null) {
                throw new RuntimeException('Unable to audit PrimePayments test.');
            }
        }, 3);
    }
}
