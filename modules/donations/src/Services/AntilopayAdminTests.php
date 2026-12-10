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
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\AntilopayProvider;
use LogicException;
use RuntimeException;
use stdClass;
use Throwable;

/** Real merchant diagnostic invoices, never player orders, receipts or wallet credits. */
final class AntilopayAdminTests
{
    private const TABLE = 'module_donation_antilopay_admin_tests';

    public function __construct(
        private readonly AntilopayInvoiceApi $api,
        private readonly AntilopayReversalEvidence $reversals,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int,stdClass> */
    public function recent(Admin $admin, int $unresolvedPage = 1): Collection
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
        $unresolved = (clone $query)->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'reversal_pending'])->oldest('id')->forPage(max(1, min(10000, $unresolvedPage)), 10)->get();

        return $unresolved->concat($query->latest('id')->limit(10)->get())->unique('id')->sortByDesc('id')->values();
    }

    public function unresolvedCount(Admin $admin): int
    {
        $this->authorize($admin);
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }

        return DB::table(self::TABLE)->where(function ($query) use ($admin): void {
            $query->where('admin_id', $admin->getKey());
            if ($admin->role === AdminRole::Owner) {
                $query->orWhereNotIn('admin_id', Admin::query()->where('is_active', true)->select('id'));
            }
        })->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'reversal_pending'])->count();
    }

    public function start(Admin $admin, string $key, string $amount): void
    {
        $this->authorize($admin);
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'refund_webhook_status') || ! Str::isUuid($key)
            || preg_match('/\A(?:[1-9][0-9]{0,2}|1000)(?:\.[0-9]{1,2})?\z/D', $amount) !== 1
            || DB::transactionLevel() !== 0 || config('donation-payments.callbacks_enabled') !== true) {
            throw new InvalidArgumentException('Invalid Antilopay test request.');
        }
        $minor = $this->api->parseMinor($amount);
        $notify = route('payments.antilopay.notify');
        // Do not disclose the administrator's configurable secret path to the
        // provider. Browser return is navigation only, to the public site root.
        $return = url('/');
        $parts = parse_url($notify);
        $origin = parse_url((string) config('app.url'));
        $host = strtolower(trim((string) (is_array($parts) ? ($parts['host'] ?? '') : ''), '[]'));
        if ($minor < 100 || $minor > 100000 || ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost')
            || (! app()->environment('testing') && (! app()->environment('production') || config('app.debug') !== false
                || config('database.default') !== 'mysql' || ! is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
                || strtolower((string) ($origin['host'] ?? '')) !== strtolower((string) ($parts['host'] ?? ''))
                || ($origin['port'] ?? 443) !== ($parts['port'] ?? 443)))) {
            throw new InvalidArgumentException('Antilopay test is unavailable.');
        }
        $reference = 'antilopay-test-'.strtolower($key);
        $intent = new PaymentIntent($reference, 0, 'RUB', $minor, 2, $notify, $return);
        $claim = DB::transaction(function () use ($admin, $intent, $reference, $minor): ?array {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            DonationProviderSetting::query()->whereKey('antilopay')->lockForUpdate()->firstOrFail();
            $credentials = $this->settings->credentialsForDriver('antilopay');
            $this->api->preflight($intent, $credentials, (string) $admin->email);
            $previous = DB::table(self::TABLE)->where('reference', $reference)->lockForUpdate()->first();
            if ($previous !== null) {
                if ((int) $previous->admin_id !== (int) $admin->getKey() || (int) $previous->amount_minor !== $minor
                    || $previous->project_id !== $credentials['project_id']) {
                    throw new InvalidArgumentException('Conflicting Antilopay test reference.');
                }

                return null;
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'reference' => $reference, 'admin_id' => $admin->getKey(), 'project_id' => $credentials['project_id'],
                'amount_minor' => $minor, 'api_status' => 'creating', 'expires_at' => now()->addMinutes(30),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.antilopay_test_started', $admin,
                'donations-antilopay-test', ['reference' => $reference, 'amount_minor' => $minor]) === null) {
                throw new RuntimeException('Unable to audit Antilopay test.');
            }

            return ['id' => $id, 'credentials' => $credentials];
        }, 3);
        if ($claim === null) {
            return;
        }

        try {
            $invoice = $this->api->createInvoice($intent, $claim['credentials'], (string) $admin->email);
        } catch (Throwable $error) {
            DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')
                ->update(['api_status' => 'create_unknown', 'updated_at' => now()]);
            throw $error;
        }
        if (DB::table(self::TABLE)->where('id', $claim['id'])->where('api_status', 'creating')->update([
            'payment_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
            'api_status' => 'created_unverified', 'updated_at' => now(),
        ]) !== 1) {
            throw new LogicException('Antilopay test claim changed.');
        }
        $this->refresh($admin, $reference);
    }

    public function refresh(Admin $admin, string $reference): void
    {
        $this->authorize($admin);
        $test = $this->find($reference);
        if (! $this->canManage($admin, $test)) {
            throw new AuthorizationException;
        }
        if ((int) $test->admin_id !== (int) $admin->getKey()
            && $this->audit->success('module', 'donations.antilopay_orphan_test_checked', $admin,
                'donations-antilopay-test', ['reference' => $test->reference, 'original_admin_id' => (int) $test->admin_id]) === null) {
            throw new RuntimeException('Unable to audit Antilopay test recovery.');
        }
        $this->check($test, $this->credentials($test));
    }

    /** Called only by AntilopayVerification after raw-body RSA verification.
     * @param  array<string,mixed>  $data
     * @param  array<string,string>  $credentials
     */
    public function receive(array $data, array $credentials): string
    {
        $test = $this->find((string) $data['order_id']);
        try {
            $minor = $this->api->parseMinor($data['original_amount'] ?? null);
        } catch (RuntimeException) {
            throw new InvalidArgumentException('Invalid Antilopay test notification amount.');
        }
        if ($this->credentials($test) !== $credentials || $minor !== (int) $test->amount_minor
            || (array_key_exists('project_identificator', $data) && $data['project_identificator'] !== $test->project_id)
            || (array_key_exists('merchant_extra', $data) && $data['merchant_extra'] !== $test->reference)) {
            throw new InvalidArgumentException('Antilopay test notification mismatch.');
        }
        $inbox = app(AntilopayRefundInbox::class);
        $inbox->rememberPaymentHints($data, $credentials);
        $this->check($test, $credentials, (string) $data['payment_id'], (string) $data['status']);
        if ($inbox->state($credentials['project_id'], (string) $data['payment_id']) === 'pending') {
            throw new RuntimeException('Antilopay signed test refund evidence awaits verification.');
        }

        return 'test';
    }

    /** @param array{id:string,paymentId:string,status:string,amountMinor:int} $notice
     * @param  array<string,string>  $credentials
     */
    public function receiveRefund(string $reference, array $notice, array $credentials): string
    {
        $test = $this->find($reference);
        if ($test->payment_id !== $notice['paymentId'] || $this->credentials($test) !== $credentials) {
            throw new InvalidArgumentException('Antilopay test refund mismatch.');
        }
        $this->check($test, $credentials, $notice['paymentId'], null, $notice);
        $inbox = app(AntilopayRefundInbox::class);
        if (! $inbox->acknowledged($credentials['project_id'], $notice)) {
            throw new RuntimeException('Antilopay test refund awaits independent verification.');
        }
        DB::transaction(function () use ($test, $credentials, $notice): void {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->first();
            if ($row === null || $row->payment_id !== $notice['paymentId'] || $this->credentials($row) !== $credentials) {
                throw new RuntimeException('Antilopay test refund evidence changed.');
            }
            $status = app(AntilopayRefundInbox::class)->verifiedNoticeState($credentials['project_id'], $notice);
            if ($status === null) {
                throw new RuntimeException('Antilopay test refund evidence changed.');
            }
            if ($row->refund_webhook_status !== 'review' && $row->refund_webhook_status !== $status) {
                DB::table(self::TABLE)->where('id', $row->id)->update([
                    'refund_webhook_status' => $status, 'refund_webhook_at' => now(), 'updated_at' => now(),
                ]);
                $this->auditState($row, $row->api_status, 'refund:'.$status);
            }
        }, 3);

        return 'test';
    }

    /** @param array<string,string> $credentials
     * @param  array{id:string,paymentId:string,status:string,amountMinor:int}|null  $notice
     */
    private function check(stdClass $test, array $credentials, ?string $notificationId = null, ?string $notificationStatus = null, ?array $notice = null): void
    {
        if (($notificationId !== null && $test->payment_id !== null && $notificationId !== $test->payment_id)
            || ($test->api_status === 'creating' && CarbonImmutable::parse((string) $test->created_at)->greaterThan(now()->subMinutes(2)))) {
            throw new RuntimeException('Antilopay test payment cannot be reconciled yet.');
        }
        $reversal = in_array($notificationStatus, ['CHARGEBACK', 'REVERSED'], true);
        if ($reversal || $notice !== null) {
            $test = $this->hold($test, $credentials, $notice === null ? 'payment' : 'refund:'.$notice['id']);
        }
        $intent = new PaymentIntent((string) $test->reference, 0, 'RUB', (int) $test->amount_minor, 2, '', '');
        $remote = $this->api->lookup($intent, $credentials, $test->payment_id ?? $notificationId);
        $evidence = $this->reversals->resolve($remote, AntilopayReversalEvidence::holds($test->reversal_holds, $test->api_status), $credentials, $notice);
        $url = $remote['url'] ?? (AntilopayInvoiceApi::validCheckoutUrl($test->checkout_url) ? $test->checkout_url : null);
        $state = match (true) {
            $evidence['reversal'] === 'confirmed' => 'review',
            $evidence['reversal'] === 'pending' => 'reversal_pending',
            $remote['status'] === 'SUCCESS' => 'success',
            $remote['status'] === 'PENDING' => $url === null ? 'created_unverified' : 'created',
            $remote['status'] === 'EXPIRED' => 'expired',
            default => 'fail',
        };
        $confirmed = $notificationStatus !== null
            && ($notificationStatus === $remote['status'] || ($reversal && $evidence['reversal'] === 'confirmed'));
        // A refund event is not evidence that the payment callback was delivered.
        $webhook = $confirmed ? match ($notificationStatus) {
            'SUCCESS' => 'success',
            'EXPIRED' => 'expired',
            'CHARGEBACK', 'REVERSED' => 'review',
            default => 'fail',
        } : null;
        $this->record($test, $credentials, $remote['id'], $url, $state, $evidence['holds'], $webhook);
        if ($notificationStatus !== null && ! $confirmed) {
            throw new RuntimeException('Antilopay test notification is not independently confirmed.');
        }
    }

    private function find(string $reference): stdClass
    {
        if (! AntilopayInvoiceApi::isTestReference($reference) || ! Schema::hasTable(self::TABLE)
            || config('donation-payments.callbacks_enabled') !== true || DB::transactionLevel() !== 0) {
            throw new InvalidArgumentException('Invalid Antilopay test reference.');
        }
        $row = DB::table(self::TABLE)->where('reference', $reference)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Unknown Antilopay test.');
        }

        return $row;
    }

    /** @return array<string,string> */
    private function credentials(stdClass $test): array
    {
        $credentials = $this->settings->credentialsForDriver('antilopay');
        app(AntilopayProvider::class)->assertConfiguration($credentials, 'live');
        if ($credentials['project_id'] !== $test->project_id) {
            throw new LogicException('Antilopay test project changed.');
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
    private function lock(stdClass $test, array $credentials): stdClass
    {
        DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
        $row = DB::table(self::TABLE)->where('id', $test->id)->lockForUpdate()->first();
        if ($row === null || $row->payment_id !== $test->payment_id || $row->reference !== $test->reference
            || $row->api_status !== $test->api_status || (int) $row->amount_minor !== (int) $test->amount_minor
            || (int) $row->evidence_revision !== (int) $test->evidence_revision || $this->credentials($row) !== $credentials) {
            throw new LogicException('Antilopay test evidence changed.');
        }

        return $row;
    }

    /** @param array<string,string> $credentials */
    private function hold(stdClass $test, array $credentials, string $key): stdClass
    {
        return DB::transaction(function () use ($test, $credentials, $key): stdClass {
            $row = $this->lock($test, $credentials);
            if ($row->api_status === 'review') {
                return $row;
            }
            $previous = AntilopayReversalEvidence::holds($row->reversal_holds, $row->api_status);
            if ($row->api_status === 'reversal_pending' && in_array($key, $previous, true)) {
                return $row;
            }
            $row->reversal_holds = json_encode(AntilopayReversalEvidence::add($previous, $key), JSON_THROW_ON_ERROR);
            $row->api_status = 'reversal_pending';
            $row->evidence_revision = (int) $row->evidence_revision + 1;
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'api_status' => $row->api_status, 'reversal_holds' => $row->reversal_holds,
                'evidence_revision' => $row->evidence_revision, 'updated_at' => now(),
            ]);
            $this->auditState($row, 'reversal_pending', null);

            return $row;
        }, 3);
    }

    /** @param array<string,string> $credentials
     * @param  list<string>  $holds
     */
    private function record(stdClass $test, array $credentials, string $id, ?string $url, string $state, array $holds, ?string $webhook): void
    {
        DB::transaction(function () use ($test, $credentials, $id, $url, $state, $holds, $webhook): void {
            $row = $this->lock($test, $credentials);
            if ($row->payment_id !== null && $row->payment_id !== $id) {
                throw new LogicException('Antilopay test payment changed.');
            }
            $inboxState = app(AntilopayRefundInbox::class)->state($credentials['project_id'], $id);
            if ($row->api_status === 'review' || $inboxState === 'confirmed') {
                $state = 'review';
            } elseif ($inboxState === 'pending') {
                $state = 'reversal_pending';
            } elseif ($row->api_status === 'success' && ! in_array($state, ['review', 'reversal_pending'], true)) {
                $state = 'success';
            } elseif (in_array($row->api_status, ['fail', 'expired'], true) && in_array($state, ['created', 'created_unverified'], true)) {
                $state = $row->api_status;
            }
            $updates = ['payment_id' => $id, 'checkout_url' => $url, 'api_status' => $state,
                'reversal_holds' => $holds === [] && $row->reversal_holds === null && $state !== 'reversal_pending' ? null : json_encode($holds, JSON_THROW_ON_ERROR),
                'evidence_revision' => (int) $row->evidence_revision + 1, 'updated_at' => now()];
            if ($webhook !== null && $row->webhook_status !== $webhook
                && $row->webhook_status !== 'review' && ($row->webhook_status !== 'success' || in_array($webhook, ['review', 'reversal_pending'], true))) {
                $updates['webhook_status'] = $webhook;
                $updates['webhook_at'] = now();
            }
            DB::table(self::TABLE)->where('id', $row->id)->update($updates);
            if ($row->api_status !== $state || $row->payment_id !== $id || isset($updates['webhook_status'])) {
                $row->payment_id = $id;
                $this->auditState($row, $state, $webhook);
            }
        }, 3);
    }

    private function auditState(stdClass $row, string $state, ?string $webhook): void
    {
        if ($this->audit->system('module', 'donations.antilopay_test_checked', 'donations-antilopay-test', [
            'reference' => $row->reference, 'payment_id' => $row->payment_id, 'status' => $state, 'webhook' => $webhook ?? '',
        ]) === null) {
            throw new RuntimeException('Unable to audit Antilopay test.');
        }
    }
}
