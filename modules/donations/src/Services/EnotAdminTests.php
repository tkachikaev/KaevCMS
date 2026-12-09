<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Models\Admin;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\EnotProvider;
use LogicException;
use RuntimeException;
use stdClass;

/** Admin diagnostics only. No DonationOrder or Wallet access. */
final class EnotAdminTests
{
    private const TABLE = 'module_donation_enot_admin_tests';

    public function __construct(
        private readonly EnotInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> */
    public function check(): array
    {
        return $this->api->availableCurrencies($this->settings->credentialsForDriver('enot'));
    }

    /** @return Collection<int, stdClass> */
    public function recent(Admin $admin): Collection
    {
        if (! Schema::hasTable(self::TABLE)) {
            return collect();
        }

        return DB::table(self::TABLE)->where('admin_id', $admin->getKey())->latest('id')->limit(10)->get();
    }

    public function start(Admin $admin, string $key, string $amount): void
    {
        if (! Str::isUuid($key) || ! preg_match('/\A(?:[1-9][0-9]{0,2}|1000)(?:\.[0-9]{1,2})?\z/D', $amount)) {
            throw new InvalidArgumentException('Invalid ENOT test amount or reference.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($minor < 100 || $minor > 100000 || config('donation-payments.callbacks_enabled') !== true
            || (! app()->environment('testing') && (! app()->environment('production') || config('app.debug') !== false
                || config('database.default') !== 'mysql'))) {
            throw new InvalidArgumentException('ENOT test is unavailable.');
        }
        $reference = 'enot-test-'.strtolower($key);
        $intent = new PaymentIntent($reference, 0, 'RUB', $minor, 2, route('payments.enot.notify'), url('/'));
        /** @var array{id:int,credentials:array<string,string>}|null $claim */
        $claim = DB::transaction(function () use ($admin, $intent, $reference, $minor): ?array {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            DonationProviderSetting::query()->whereKey('enot')->lockForUpdate()->firstOrFail();
            $credentials = $this->settings->credentialsForDriver('enot');
            $this->api->preflight($intent, $credentials, 30);
            $previous = DB::table(self::TABLE)->where('reference', $reference)->first();
            if ($previous !== null) {
                if ((int) $previous->admin_id !== (int) $admin->getKey() || (int) $previous->amount_minor !== $minor) {
                    throw new InvalidArgumentException('Conflicting ENOT test reference.');
                }

                return null; // No second remote POST even after failure or a timeout.
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'reference' => $reference, 'admin_id' => $admin->getKey(), 'shop_id' => strtolower($credentials['shop_id']),
                'amount_minor' => $minor, 'api_status' => 'creating',
                'expires_at' => now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.enot_test_started', $admin,
                'donations-enot-test', ['reference' => $reference, 'amount_minor' => $minor]) === null) {
                throw new RuntimeException('Unable to audit ENOT test.');
            }

            return ['id' => $id, 'credentials' => $credentials];
        }, 3);
        if ($claim === null) {
            return;
        }

        try {
            $invoice = $this->api->createInvoice($intent, $claim['credentials'], 30);
            $remote = $this->api->lookup($intent, $claim['credentials'], $invoice['id']);
            if ($remote['status'] !== 'created') {
                throw new RuntimeException('Unexpected ENOT test status.');
            }
            DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')->update([
                'invoice_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
                'api_status' => 'created', 'updated_at' => now(),
            ]);
        } catch (RuntimeException|LogicException) {
            DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')
                ->update(['api_status' => 'create_unknown', 'updated_at' => now()]);
            throw new RuntimeException('ENOT test creation requires reconciliation.');
        }
    }

    /** Admin-owned test, read-only remote lookup. No new invoice. */
    public function refresh(Admin $admin, string $reference): void
    {
        $test = DB::table(self::TABLE)->where('reference', $reference)->where('admin_id', $admin->getKey())->first();
        if ($test === null) {
            throw new InvalidArgumentException('Unknown ENOT test.');
        }
        $credentials = $this->credentials($test);
        $remote = $this->api->lookup($this->intent($test), $credentials, $test->invoice_id);
        $this->record($test, $remote['id'], $remote['status'], null);
    }

    /** @param array<string,mixed> $data Reserved test namespace, never settlement. */
    public function receive(ProviderCallback $callback, array $data): string
    {
        $test = DB::table(self::TABLE)->where('reference', $data['order_id'])->first();
        if ($test === null) {
            throw new InvalidArgumentException('Unknown ENOT test.');
        }
        $credentials = $this->credentials($test);
        EnotPaymentVerification::assertSignature($callback, $data, $credentials['webhook_key']);
        $invoice = strtolower((string) $data['invoice_id']);
        if ($data['currency'] !== 'RUB' || ! $this->api->matchesAmount($data['amount'], (int) $test->amount_minor)
            || ($test->invoice_id !== null && $test->invoice_id !== $invoice)) {
            throw new InvalidArgumentException('ENOT test terms mismatch.');
        }
        $remote = $this->api->lookup($this->intent($test), $credentials, $invoice);
        if ($data['status'] === 'success' && $remote['status'] !== 'success') {
            throw new RuntimeException('ENOT test payment not confirmed.');
        }
        $this->record($test, $invoice, $remote['status'], (string) $data['status']);

        return 'test';
    }

    /** @return array<string,string> */
    private function credentials(stdClass $test): array
    {
        $credentials = $this->settings->credentialsForDriver('enot');
        app(EnotProvider::class)->assertConfiguration($credentials, 'live');
        if (strtolower($credentials['shop_id']) !== $test->shop_id) {
            throw new LogicException('ENOT test shop changed.');
        }

        return $credentials;
    }

    private function intent(stdClass $test): PaymentIntent
    {
        return new PaymentIntent((string) $test->reference, 0, 'RUB', (int) $test->amount_minor, 2, '', '');
    }

    private function record(stdClass $test, string $invoice, string $status, ?string $webhook): void
    {
        DB::transaction(function () use ($test, $invoice, $status, $webhook): void {
            $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->first();
            if ($row === null || ($row->invoice_id !== null && $row->invoice_id !== $invoice)) {
                throw new LogicException('Conflicting ENOT test invoice.');
            }
            // Out-of-order expiry/create events cannot undo verified success or refund.
            if ($row->api_status === 'refund' || $status === 'refund') {
                $status = 'refund';
            } elseif ($row->api_status === 'success' && $status !== 'refund') {
                $status = 'success';
            }
            $updates = ['invoice_id' => $invoice, 'api_status' => $status, 'updated_at' => now()];
            if ($webhook !== null && ($row->webhook_status !== 'refund'
                && ($row->webhook_status !== 'success' || $webhook === 'refund'))) {
                $updates['webhook_status'] = $webhook;
                $updates['webhook_at'] = now();
            }
            if ($row->api_status === $status && $row->invoice_id === $invoice
                && (! isset($updates['webhook_status']) || $row->webhook_status === $webhook)) {
                return;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update($updates);
            if ($this->audit->system('module', 'donations.enot_test_checked', 'donations-enot-test', [
                'reference' => $row->reference, 'invoice_id' => $invoice, 'status' => $status,
                'webhook' => $webhook ?? '',
            ]) === null) {
                throw new RuntimeException('Unable to audit ENOT test result.');
            }
        }, 3);
    }
}
