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
use KaevCMS\Modules\Donations\Exceptions\PallyCreateRejected;
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\PallyProvider;
use LogicException;
use RuntimeException;
use stdClass;

/** Real merchant diagnostic invoices, never player orders, receipts or wallet credits. */
final class PallyAdminTests
{
    private const TABLE = 'module_donation_pally_admin_tests';

    public function __construct(
        private readonly PallyInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, stdClass> */
    public function recent(Admin $admin): Collection
    {
        $this->authorize($admin);

        if (! Schema::hasTable(self::TABLE)) {
            return collect();
        }
        $query = DB::table(self::TABLE)->where(function ($query) use ($admin): void {
            $query->where('admin_id', $admin->getKey());
            if ($admin->role === AdminRole::Owner) {
                $query->orWhereNotIn('admin_id', Admin::query()->where('is_active', true)->select('id'));
            }
        });
        // Keep old unresolved tests discoverable even after many newer diagnostics.
        $unresolved = (clone $query)->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'underpaid', 'overpaid', 'reversal_pending', 'review'])->oldest('id')->limit(10)->get();

        return $unresolved->concat($query->latest('id')->limit(10)->get())->unique('id')->sortByDesc('id')->values();
    }

    public function start(Admin $admin, string $key, string $amount, string $currency = 'RUB'): void
    {
        $this->authorize($admin);
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'currency_code') || ! Str::isUuid($key)
            || ! PallyInvoiceApi::supportsCurrency($currency)
            || preg_match('/\A(?:[1-9][0-9]{0,2}|1000)(?:\.[0-9]{1,2})?\z/D', $amount) !== 1
            || DB::transactionLevel() !== 0 || config('donation-payments.callbacks_enabled') !== true) {
            throw new InvalidArgumentException('Invalid Pally test request.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        $url = route('payments.pally.notify');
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
            throw new InvalidArgumentException('Pally test is unavailable.');
        }

        $reference = 'pally-test-'.strtolower($key);
        $intent = new PaymentIntent($reference, 0, $currency, $minor, 2, $url, '');
        $claim = DB::transaction(function () use ($admin, $intent, $reference, $minor, $currency): ?array {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $provider = DonationProviderSetting::query()->whereKey('pally')->lockForUpdate()->firstOrFail();
            if (! in_array($currency, $provider->currency_codes ?? [], true)) {
                throw new InvalidArgumentException('Select a saved Pally currency.');
            }
            $credentials = $this->settings->credentialsForDriver('pally');
            $this->api->preflight($intent, $credentials, 1800);
            $previous = DB::table(self::TABLE)->where('reference', $reference)->lockForUpdate()->first();
            if ($previous !== null) {
                if ((int) $previous->admin_id !== (int) $admin->getKey() || (int) $previous->amount_minor !== $minor
                    || $previous->shop_id !== $credentials['shop_id'] || $previous->currency_code !== $currency) {
                    throw new InvalidArgumentException('Conflicting Pally test reference.');
                }

                return null;
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'reference' => $reference, 'admin_id' => $admin->getKey(), 'shop_id' => $credentials['shop_id'],
                'amount_minor' => $minor, 'currency_code' => $currency, 'api_status' => 'creating', 'expires_at' => now()->addMinutes(30),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.pally_test_started', $admin,
                'donations-pally-test', ['reference' => $reference, 'amount_minor' => $minor, 'currency_code' => $currency]) === null) {
                throw new RuntimeException('Unable to audit Pally test.');
            }

            return ['id' => $id, 'credentials' => $credentials];
        }, 3);
        if ($claim === null) {
            return;
        }

        try {
            $invoice = $this->api->createInvoice($intent, $claim['credentials'], 1800);
        } catch (RuntimeException|LogicException $error) {
            $status = $error instanceof PallyCreateRejected ? 'create_rejected' : 'create_unknown';
            DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')
                ->update(['api_status' => $status, 'updated_at' => now()]);
            throw $error;
        }
        // Persist the provider ID before any second HTTP request. Never retry Create.
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')->update([
            'invoice_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
            'api_status' => 'created_unverified', 'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('Pally test claim changed.');
        }
        $this->refresh($admin, $reference);
    }

    public function refresh(Admin $admin, string $reference, ?string $suppliedId = null): void
    {
        $this->authorize($admin);
        $test = $this->find($reference);
        if (! $this->canManage($admin, $test)) {
            throw new AuthorizationException;
        }
        $credentials = $this->credentials($test);
        if ($suppliedId !== null) {
            if (! PallyInvoiceApi::validId($suppliedId) || ! $this->unknown($test)) {
                throw new InvalidArgumentException('Invalid Pally test recovery ID.');
            }
            $created = CarbonImmutable::parse((string) $test->created_at)->utc();
            $this->api->assertShopBill($suppliedId, $credentials, $created->subDay()->format('Y-m-d H:i:s'), $created->addDay()->format('Y-m-d H:i:s'));
            $this->api->lookup($this->intent($test), $credentials, $suppliedId);
            DB::transaction(function () use ($test, $credentials, $suppliedId, $admin): void {
                DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
                $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->first();
                if ($row === null || ! $this->unknown($row) || $row->reference !== $test->reference
                    || ! $this->canManage($admin, $row)
                    || (int) $row->amount_minor !== (int) $test->amount_minor
                    || ($row->currency_code ?? 'RUB') !== ($test->currency_code ?? 'RUB') || $this->credentials($row) !== $credentials) {
                    throw new LogicException('Pally test recovery evidence changed.');
                }
                DB::table(self::TABLE)->where('id', $row->id)->update([
                    'invoice_id' => $suppliedId, 'api_status' => 'created_unverified', 'updated_at' => now(),
                ]);
                if ($this->audit->success('module', 'donations.pally_test_recovered', $admin,
                    'donations-pally-test', ['reference' => $row->reference, 'invoice_id' => $suppliedId]) === null) {
                    throw new RuntimeException('Unable to audit Pally test recovery.');
                }
            }, 3);
            $test = $this->find($reference);
        }
        if ((int) $test->admin_id !== (int) $admin->getKey()
            && $this->audit->success('module', 'donations.pally_orphan_test_checked', $admin,
                'donations-pally-test', ['reference' => $test->reference, 'original_admin_id' => (int) $test->admin_id]) === null) {
            throw new RuntimeException('Unable to audit Pally test recovery.');
        }
        $this->check($test, $credentials);
    }

    /** @param array<string,string> $data
     * @param  array<string,string>  $credentials
     */
    public function receive(array $data, array $credentials): string
    {
        PallyVerification::assertSignature($data['OutSum'].':'.$data['InvId'], $data['SignatureValue'], $credentials);
        $test = $this->find($data['InvId']);
        if ($this->credentials($test) !== $credentials) {
            throw new LogicException('Pally test credentials changed.');
        }
        if ($data['CurrencyIn'] !== ($test->currency_code ?? 'RUB')) {
            throw new InvalidArgumentException('Pally test currency mismatch.');
        }
        if ($data['Status'] === 'SUCCESS') {
            if (! $this->api->matchesAmount($data['OutSum'], (int) $test->amount_minor)) {
                throw new InvalidArgumentException('Pally test payment mismatch.');
            }
            $this->check($test, $credentials, $data['TrsId']);
        } else {
            // Non-success is recorded only when the authenticated bill agrees.
            $id = $this->knownId($test);
            $remote = $this->api->lookup($this->intent($test), $credentials, $id);
            if ($data['TrsId'] !== $id || $remote['status'] !== $data['Status']) {
                throw new RuntimeException('Pally test notification not confirmed.');
            }
            $this->record($test, $credentials, $id, $this->billState($remote), strtolower($data['Status']));
        }

        return 'test';
    }

    /** @param array<string,string> $data
     * @param  array<string,string>  $credentials
     */
    public function receiveDispute(array $data, array $credentials): string
    {
        $signed = $data['BillId'].':'.$data['PaymentId'].':'.$data['Id'];
        if ($data['kind'] === 'refund') {
            $signed = $data['Amount'].':'.$data['Currency'].':'.$signed;
        }
        PallyVerification::assertSignature($signed, $data['SignatureValue'], $credentials);
        $test = $this->find($data['InvId']);
        $id = $this->knownId($test);
        if ($id !== $data['BillId'] || $this->credentials($test) !== $credentials) {
            throw new InvalidArgumentException('Pally test reversal mismatch.');
        }
        $intent = $this->intent($test);
        $remote = $this->api->lookup($intent, $credentials, $id);
        $payment = $this->api->lookupPayment($intent, $credentials, $id, $data['PaymentId'], $data);
        $status = $payment['review'] ? ($payment['reversal'] === 'confirmed' ? 'review' : 'reversal_pending')
            : ($payment['paid'] && $remote['status'] === 'SUCCESS' ? 'success' : $this->billState($remote));
        $this->record($test, $credentials, $id, $status, $payment['review'] ? $status : ($status === 'success' ? 'success' : null),
            $test->api_status === 'reversal_pending' && $payment['clearEvidence'] && ! $payment['review']);

        return 'test';
    }

    /** @param array<string,string> $credentials */
    private function check(stdClass $test, array $credentials, ?string $notificationId = null): void
    {
        $id = $this->knownId($test);
        $intent = $this->intent($test);
        $remote = $this->api->lookup($intent, $credentials, $id);
        $status = $this->billState($remote);
        if ($remote['status'] === 'FAIL' && ! $remote['activityKnown'] && CarbonImmutable::parse((string) $test->expires_at)->isPast()) {
            $status = 'fail';
        }
        $releaseHold = false;
        if ($remote['status'] === 'SUCCESS') {
            $payment = $this->api->lookupPayment($intent, $credentials, $id, $notificationId === $id ? null : $notificationId);
            if ($notificationId !== null && $notificationId !== $id && $notificationId !== $payment['id']) {
                throw new InvalidArgumentException('Pally test notification identity mismatch.');
            }
            $status = $payment['review'] ? ($payment['reversal'] === 'confirmed' ? 'review' : 'reversal_pending')
                : ($payment['paid'] ? 'success' : 'created_unverified');
            $releaseHold = $test->api_status === 'reversal_pending' && $payment['clearEvidence'] && ! $payment['review'];
        }
        if ($notificationId !== null && ! in_array($status, ['success', 'review', 'reversal_pending'], true)) {
            throw new RuntimeException('Pally test payment not confirmed.');
        }
        $this->record($test, $credentials, $id, $status, $notificationId === null ? null : $status, $releaseHold);
    }

    /** @param array{id:string,status:string,active:bool,activityKnown:bool} $remote */
    private function billState(array $remote): string
    {
        return match ($remote['status']) {
            'NEW' => $remote['active'] ? 'created' : 'expired',
            'FAIL' => $remote['active'] ? 'created_unverified' : 'fail',
            'PROCESS' => 'created_unverified',
            'UNDERPAID' => 'underpaid',
            'OVERPAID' => 'overpaid',
            'SUCCESS' => 'created_unverified',
            default => throw new RuntimeException('Unknown Pally test state.'),
        };
    }

    private function find(string $reference): stdClass
    {
        if (! PallyInvoiceApi::isTestReference($reference) || ! Schema::hasTable(self::TABLE)
            || config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('Invalid Pally test reference.');
        }
        $test = DB::table(self::TABLE)->where('reference', $reference)->first();
        if ($test === null) {
            throw new InvalidArgumentException('Unknown Pally test.');
        }

        return $test;
    }

    private function intent(stdClass $test): PaymentIntent
    {
        return new PaymentIntent($test->reference, 0, (string) ($test->currency_code ?? 'RUB'), (int) $test->amount_minor, 2, '', '');
    }

    private function unknown(stdClass $test): bool
    {
        return $test->invoice_id === null && ($test->api_status === 'create_unknown' || ($test->api_status === 'creating'
            && CarbonImmutable::parse((string) $test->created_at)->lessThanOrEqualTo(now()->subMinutes(2))));
    }

    private function knownId(stdClass $test): string
    {
        if (! is_string($test->invoice_id) || ! PallyInvoiceApi::validId($test->invoice_id)) {
            throw new LogicException('Pally test invoice ID is unknown.');
        }

        return $test->invoice_id;
    }

    /** @return array<string,string> */
    private function credentials(stdClass $test): array
    {
        $credentials = $this->settings->credentialsForDriver('pally');
        app(PallyProvider::class)->assertConfiguration($credentials, 'live');
        if ($credentials['shop_id'] !== $test->shop_id) {
            throw new LogicException('Pally test shop changed.');
        }

        return $credentials;
    }

    private function canManage(Admin $admin, stdClass $test): bool
    {
        return (int) $test->admin_id === (int) $admin->getKey()
            || ($admin->role === AdminRole::Owner
                && ! Admin::query()->whereKey($test->admin_id)->where('is_active', true)->exists());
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
    private function record(stdClass $test, array $credentials, string $id, string $status, ?string $webhook, bool $releaseHold = false): void
    {
        DB::transaction(function () use ($test, $credentials, $id, $status, $webhook, $releaseHold): void {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->first();
            if ($row === null || $row->invoice_id !== $id || $row->reference !== $test->reference
                || (int) $row->amount_minor !== (int) $test->amount_minor
                    || ($row->currency_code ?? 'RUB') !== ($test->currency_code ?? 'RUB') || $this->credentials($row) !== $credentials) {
                throw new LogicException('Pally test evidence changed.');
            }
            if ($row->api_status === 'review' || $status === 'review') {
                $status = 'review';
            } elseif ($row->api_status === 'reversal_pending' && ! ($releaseHold && $status === 'success')) {
                $status = 'reversal_pending';
            } elseif ($row->api_status === 'success' && $status !== 'reversal_pending') {
                $status = 'success';
            } elseif (in_array($row->api_status, ['expired', 'fail'], true) && $status === 'created') {
                $status = $row->api_status;
            }
            $updates = ['api_status' => $status, 'updated_at' => now()];
            if ($webhook !== null && $row->webhook_status !== $webhook
                && (in_array($webhook, ['review', 'reversal_pending'], true) || ! in_array($row->webhook_status, ['success', 'review'], true))) {
                $updates['webhook_status'] = $webhook;
                $updates['webhook_at'] = now();
            }
            if ($row->api_status === $status && ! isset($updates['webhook_status'])) {
                return;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update($updates);
            if ($this->audit->system('module', 'donations.pally_test_checked', 'donations-pally-test', [
                'reference' => $row->reference, 'invoice_id' => $id, 'status' => $status, 'webhook' => $webhook ?? '',
            ]) === null) {
                throw new RuntimeException('Unable to audit Pally test.');
            }
        }, 3);
    }
}
