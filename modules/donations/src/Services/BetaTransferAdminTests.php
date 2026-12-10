<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\BetaTransferProvider;
use RuntimeException;
use stdClass;
use Throwable;

/** Isolated real diagnostic invoices. Never constructs a player order or wallet receipt. */
final class BetaTransferAdminTests
{
    private const TABLE = 'module_donation_betatransfer_admin_tests';

    public function __construct(
        private readonly BetaTransferInvoiceApi $api,
        private readonly BetaTransferMoney $money,
        private readonly DonationCurrencyRegistry $currencies,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    private function visible(Admin $admin): Builder
    {
        $this->authorize($admin);

        return DB::table(self::TABLE)->where(function ($query) use ($admin): void {
            $query->where('admin_id', $admin->getKey());
            if ($admin->role === AdminRole::Owner) {
                $query->orWhereNotIn('admin_id', Admin::query()->where('is_active', true)->select('id'));
            }
        });
    }

    /** @return Collection<int,stdClass> */
    public function recent(Admin $admin, int $page): Collection
    {
        $this->authorize($admin);

        return Schema::hasTable(self::TABLE)
            ? $this->visible($admin)->latest('id')->forPage(max(1, min(10000, $page)), 10)->get()
            : collect();
    }

    public function count(Admin $admin): int
    {
        $this->authorize($admin);

        return Schema::hasTable(self::TABLE) ? $this->visible($admin)->count() : 0;
    }

    /** @return list<string> */
    public function testCurrencies(): array
    {
        $row = DonationProviderSetting::query()->find('betatransfer');

        return array_values(array_intersect($row?->currency_codes ?? [], app(BetaTransferProvider::class)->supportedCurrencies()));
    }

    public function start(Admin $admin, string $key, string $currency, string $amount): void
    {
        $this->authorize($admin);
        if (! Schema::hasTable(self::TABLE) || ! Str::isUuid($key) || DB::transactionLevel() !== 0
            || config('donation-payments.callbacks_enabled') !== true) {
            throw new InvalidArgumentException('Invalid BetaTransfer test request.');
        }
        $exponent = $this->currencies->find($currency)['exponent'] ?? null;
        if ($exponent === null || ! in_array($currency, $this->testCurrencies(), true)) {
            throw new InvalidArgumentException('Invalid BetaTransfer test currency.');
        }
        $minor = $this->money->parse($amount, $currency, $exponent);
        if ($minor < 1 || $minor > 1000 * (10 ** $exponent)) {
            throw new InvalidArgumentException('Invalid BetaTransfer test amount.');
        }
        $reference = 'bttest'.str_replace('-', '', strtolower($key));
        // Do not expose a custom administrator path through return URLs.
        $intent = new PaymentIntent($reference, 0, $currency, $minor, $exponent,
            route('payments.betatransfer.notify'), url('/'));
        $host = strtolower(trim((string) parse_url($intent->notificationUrl, PHP_URL_HOST), '[]'));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost')) {
            throw new InvalidArgumentException('BetaTransfer test requires a public HTTPS origin.');
        }
        $claim = DB::transaction(function () use ($admin, $intent, $reference, $currency, $minor, $exponent): ?array {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            DonationProviderSetting::query()->whereKey('betatransfer')->lockForUpdate()->firstOrFail();
            $credentials = $this->settings->credentialsForDriver('betatransfer');
            $this->api->preflight($intent, $credentials);
            if (! in_array($currency, $this->testCurrencies(), true)) {
                throw new InvalidArgumentException('BetaTransfer test currency changed.');
            }
            $hash = hash('sha256', $credentials['api_key']);
            $previous = DB::table(self::TABLE)->where('reference', $reference)->lockForUpdate()->first();
            if ($previous !== null) {
                if ((int) $previous->admin_id !== (int) $admin->getKey() || (int) $previous->amount_minor !== $minor
                    || $previous->currency_code !== $currency || (int) $previous->currency_exponent !== $exponent
                    || $previous->merchant_key_hash !== $hash) {
                    throw new InvalidArgumentException('Conflicting BetaTransfer diagnostic reference.');
                }

                return null;
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'reference' => $reference, 'admin_id' => $admin->getKey(), 'merchant_key_hash' => $hash,
                'amount_minor' => $minor, 'currency_code' => $currency, 'currency_exponent' => $exponent,
                'api_status' => 'creating', 'expires_at' => now()->addMinutes(30),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.betatransfer_test_started', $admin,
                'donations-betatransfer-test', ['reference' => $reference, 'amount_minor' => $minor, 'currency_code' => $currency]) === null) {
                throw new RuntimeException('Unable to audit BetaTransfer diagnostic invoice.');
            }

            return ['id' => $id, 'credentials' => $credentials];
        }, 3);
        if ($claim === null) {
            return;
        }

        try {
            $invoice = $this->api->createInvoice($intent, $claim['credentials']);
        } catch (Throwable $error) {
            DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')
                ->update(['api_status' => 'create_unknown', 'updated_at' => now()]);
            throw $error;
        }
        DB::transaction(function () use ($claim, $invoice): void {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($this->settings->credentialsForDriver('betatransfer') !== $claim['credentials']
                || DB::table('module_donation_betatransfer_attempts')->where('payment_id', $invoice['id'])->exists()
                || DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')->update([
                    'payment_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
                    'api_status' => 'created_unverified', 'updated_at' => now(),
                ]) !== 1) {
                throw new RuntimeException('BetaTransfer diagnostic claim changed.');
            }
        }, 3);
        $this->refresh($admin, $reference);
    }

    public function refresh(Admin $admin, string $reference): void
    {
        $test = $this->find($reference);
        if (! $this->visible($admin)->where('id', $test->id)->exists()) {
            throw new AuthorizationException;
        }
        if ((int) $test->admin_id !== (int) $admin->getKey()
            && $this->audit->success('module', 'donations.betatransfer_orphan_test_checked', $admin,
                'donations-betatransfer-test', ['reference' => $reference, 'original_admin_id' => (int) $test->admin_id]) === null) {
            throw new RuntimeException('Unable to audit BetaTransfer diagnostic recovery.');
        }
        $this->check($test, $this->credentials($test));
    }

    /** Only called after authenticating the callback signature.
     * @param  array<string,string>  $data
     * @param  array<string,string>  $credentials
     */
    public function receive(array $data, array $credentials): string
    {
        $test = $this->find($data['orderId']);
        $intent = $this->intent($test);
        if ($this->credentials($test) !== $credentials || strtoupper($data['currency']) !== $intent->currencyCode
            || $this->money->parse($data['orderAmount'], $intent->currencyCode, $intent->currencyExponent) !== $intent->amountMinor) {
            throw new InvalidArgumentException('BetaTransfer diagnostic notification mismatch.');
        }
        $signed = $this->money->parse($data['amount'], $intent->currencyCode, $intent->currencyExponent);
        $this->check($test, $credentials, $data['id'], $signed);

        return 'test';
    }

    /** @param array<string,string> $credentials */
    private function check(stdClass $test, array $credentials, ?string $notificationId = null, ?int $signed = null): void
    {
        if (($notificationId !== null && $test->payment_id !== null && $test->payment_id !== $notificationId)
            || ($test->api_status === 'creating' && CarbonImmutable::parse((string) $test->created_at)->greaterThan(now()->subMinutes(2)))) {
            throw new RuntimeException('BetaTransfer diagnostic evidence not ready.');
        }
        $intent = $this->intent($test);
        $remote = $this->api->lookup($intent, $credentials, $test->payment_id ?? $notificationId, $test->payment_id !== null);
        $exact = $remote['referenceConfirmed'] && $remote['reportedCurrency'] === $intent->currencyCode
                && $remote['amountMinor'] === $intent->amountMinor && $remote['paidMinor'] === $intent->amountMinor
            && ($remote['orderMinor'] === null || $remote['orderMinor'] === $intent->amountMinor)
            && ($signed === null || $signed === $remote['amountMinor']);
        $state = match (true) {
            $remote['status'] === 'success' && $exact => 'success',
            $remote['status'] === 'verification' => 'verification',
            ! $remote['referenceConfirmed'] || $remote['reportedCurrency'] !== $intent->currencyCode => 'review',
            in_array($remote['status'], ['success', 'partial_payment', 'checkPayment'], true) => 'review',
            in_array($remote['status'], ['new', 'pending', 'processing'], true) && $remote['referenceConfirmed']
                && $remote['amountMinor'] === $intent->amountMinor && BetaTransferInvoiceApi::validCheckoutUrl($test->checkout_url) => 'created',
            in_array($remote['status'], ['new', 'pending', 'processing'], true) => 'created_unverified',
            default => 'closed',
        };
        // A read-only manual lookup cannot claim that a webhook was delivered.
        $webhook = $notificationId === null ? null : match (true) {
            $state === 'success' => 'success',
            $state === 'review' && in_array($remote['status'], ['success', 'partial_payment', 'checkPayment'], true) => 'review',
            default => null,
        };
        DB::transaction(function () use ($test, $credentials, $remote, $state, $webhook): void {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->firstOrFail();
            if ($row === null || $row->reference !== $test->reference || $row->payment_id !== $test->payment_id
                || $row->api_status !== $test->api_status || (int) $row->evidence_revision !== (int) $test->evidence_revision
                || $this->credentials($row) !== $credentials || ($row->payment_id !== null && $row->payment_id !== $remote['id'])
                || DB::table('module_donation_betatransfer_attempts')->where('payment_id', $remote['id'])->exists()) {
                throw new RuntimeException('BetaTransfer diagnostic evidence changed.');
            }
            $next = $state;
            if ($row->api_status === 'success' && $next !== 'success') {
                $next = 'review';
            } elseif (in_array($row->api_status, ['review', 'closed'], true) && in_array($next, ['created', 'created_unverified'], true)) {
                $next = $row->api_status;
            }
            // Keep a dispute after an independently confirmed completion, not a temporary review.
            if ($row->api_status === 'review' && $row->confirmed_at !== null) {
                $next = 'review';
            }
            $updates = [
                'payment_id' => $remote['id'], 'api_status' => $next, 'remote_status' => $remote['status'],
                'reported_amount_minor' => $remote['amountMinor'], 'reported_paid_minor' => $remote['paidMinor'],
                'reported_order_minor' => $remote['orderMinor'],
                'reported_currency_code' => $remote['reportedCurrency'], 'reported_amount_raw' => $remote['rawAmount'],
                'reported_paid_raw' => $remote['rawPaid'], 'reported_order_raw' => $remote['rawOrder'],
                'reference_confirmed' => $remote['referenceConfirmed'],
                'evidence_revision' => (int) $row->evidence_revision + 1, 'updated_at' => now(),
            ];
            if ($next === 'success' && $row->confirmed_at === null) {
                $updates['confirmed_at'] = now();
            }
            if ($webhook !== null && $row->webhook_status !== $webhook
                && ! ($row->confirmed_at !== null && $next === 'review' && $webhook === 'success')) {
                $updates['webhook_status'] = $webhook;
                $updates['webhook_at'] = now();
            }
            DB::table(self::TABLE)->where('id', $row->id)->update($updates);
            if ($row->api_status !== $next || $row->payment_id === null || array_key_exists('webhook_status', $updates)) {
                if ($this->audit->system('module', 'donations.betatransfer_test_checked', 'donations-betatransfer-test', [
                    'reference' => $row->reference, 'payment_id' => $remote['id'], 'state' => $next, 'webhook' => $webhook,
                ]) === null) {
                    throw new RuntimeException('Unable to audit BetaTransfer diagnostic evidence.');
                }
            }
        }, 3);
        if ($notificationId !== null && $webhook === null) {
            throw new RuntimeException('BetaTransfer diagnostic callback awaits independent confirmation.');
        }
    }

    private function intent(stdClass $test): PaymentIntent
    {
        return new PaymentIntent((string) $test->reference, 0, (string) $test->currency_code,
            (int) $test->amount_minor, (int) $test->currency_exponent, '', '');
    }

    private function find(string $reference): stdClass
    {
        if (! BetaTransferInvoiceApi::isTestReference($reference) || ! Schema::hasTable(self::TABLE)
            || config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('Invalid BetaTransfer diagnostic reference.');
        }

        return DB::table(self::TABLE)->where('reference', $reference)->firstOrFail();
    }

    /** @return array<string,string> */
    private function credentials(stdClass $test): array
    {
        $credentials = $this->settings->credentialsForDriver('betatransfer');
        app(BetaTransferProvider::class)->assertConfiguration($credentials, 'live');
        if ($test->merchant_key_hash !== hash('sha256', $credentials['api_key'])) {
            throw new RuntimeException('BetaTransfer diagnostic merchant changed.');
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
}
