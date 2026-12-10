<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use RuntimeException;

/** Durable signed refund hints, including events received before Create returns its ID. */
final class AntilopayRefundInbox
{
    private const TABLE = 'module_donation_antilopay_refund_inbox';

    public function __construct(
        private readonly AntilopayInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string,mixed> $event
     * @param  array<string,string>  $credentials
     */
    public function rememberPaymentHints(array $event, array $credentials): void
    {
        if (! array_key_exists('refunds', $event)) {
            return;
        }
        $items = $event['refunds'];
        if (! is_array($items) || ! array_is_list($items) || count($items) > 100) {
            throw new InvalidArgumentException('Invalid signed Antilopay refund list.');
        }
        $notices = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! AntilopayInvoiceApi::validId($item['refund_id'] ?? null)
                || ! in_array($item['status'] ?? null, ['COMPLETE', 'FAIL', 'PENDING', 'WAIT_ANSWER'], true)) {
                throw new InvalidArgumentException('Invalid signed Antilopay refund hint.');
            }
            $id = (string) $item['refund_id'];
            $key = 'refund:'.$id;
            if (isset($notices[$key])) {
                throw new InvalidArgumentException('Duplicate signed Antilopay refund hint.');
            }
            $amount = $this->api->parseMinor($item['amount'] ?? null);
            if ($amount < 1) {
                throw new InvalidArgumentException('Invalid signed Antilopay refund amount.');
            }
            $notices[$key] = ['id' => $id, 'paymentId' => (string) $event['payment_id'],
                'status' => (string) $item['status'], 'amountMinor' => $amount];
        }
        // A historical failed refund in a payment event is not a new reversal.
        $this->rememberMany(array_values(array_filter($notices, static fn (array $notice): bool => $notice['status'] !== 'FAIL')), $credentials);
    }

    /** @param array{id:string,paymentId:string,status:string,amountMinor:int} $notice
     * @param  array<string,string>  $credentials
     */
    public function remember(array $notice, array $credentials): void
    {
        $this->rememberMany([$notice], $credentials);
    }

    /** @param list<array{id:string,paymentId:string,status:string,amountMinor:int}> $notices
     * @param  array<string,string>  $credentials
     */
    private function rememberMany(array $notices, array $credentials): void
    {
        if ($notices === []) {
            return;
        }
        DB::transaction(function () use ($notices, $credentials): void {
            $this->lockCredentials($credentials);
            foreach ($notices as $notice) {
                $query = $this->identity($credentials['project_id'], $notice['paymentId'], $notice['id']);
                $row = $query->lockForUpdate()->first();
                if ($row !== null) {
                    if ($row->refund_id !== $notice['id'] || $row->payment_id !== $notice['paymentId']
                        || $row->project_id !== $credentials['project_id'] || (int) $row->amount_minor !== $notice['amountMinor']) {
                        throw new RuntimeException('Conflicting Antilopay refund notification evidence.');
                    }
                    // Confirmed reversal is permanent; older pending/failed hints cannot undo it.
                    if ($row->state === 'confirmed' || $row->notice_status === $notice['status']
                        || ($row->notice_status === 'COMPLETE' && $notice['status'] !== 'COMPLETE')) {
                        continue;
                    }
                    $query->update(['notice_status' => $notice['status'], 'state' => 'pending',
                        'revision' => (int) $row->revision + 1, 'updated_at' => now()]);
                } else {
                    if ($this->payment($credentials['project_id'], $notice['paymentId'])->count() >= 100) {
                        throw new RuntimeException('Antilopay refund evidence limit reached.');
                    }
                    DB::table(self::TABLE)->insert([
                        'project_id' => $credentials['project_id'], 'payment_id' => $notice['paymentId'],
                        'refund_id' => $notice['id'], 'amount_minor' => $notice['amountMinor'],
                        'identity_hash' => $this->identityHash($credentials['project_id'], $notice['paymentId'], $notice['id']),
                        'payment_scope' => $this->paymentHash($credentials['project_id'], $notice['paymentId']),
                        'notice_status' => $notice['status'], 'state' => 'pending',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $this->auditEvidence($notice['paymentId'], $notice['id'], 'pending');
            }
        }, 3);
    }

    /**
     * Called only after independently checking the original payment. A missing
     * refund list is not proof of failure; refund/check must bind the same ID,
     * payment and amount. Conflicting explicit list entries retain the hold.
     *
     * @param  array{id:string,status:string,refunds:array<string,array{id:string,status:string,amountMinor:int}>}  $remote
     * @param  array<string,string>  $credentials
     */
    public function reconcile(array $remote, array $credentials, ?string $preferredId = null): void
    {
        $query = $this->payment($credentials['project_id'], $remote['id'])->where('state', 'pending');
        if ($preferredId !== null) {
            $query->orderByRaw('CASE WHEN refund_id = ? THEN 0 ELSE 1 END', [$preferredId]);
        }
        $rows = $query->orderBy('updated_at')->orderBy('id')->limit(3)->get();
        foreach ($rows as $row) {
            DB::table(self::TABLE)->where('id', $row->id)->where('revision', $row->revision)
                ->where('state', 'pending')->update(['updated_at' => now()]);
            $listed = $remote['refunds']['refund:'.$row->refund_id] ?? null;
            if ($listed !== null && $listed['amountMinor'] !== (int) $row->amount_minor) {
                continue;
            }
            try {
                $status = $this->api->lookupRefund($credentials, $remote['id'], (string) $row->refund_id, (int) $row->amount_minor);
            } catch (RuntimeException) {
                continue; // An API outage cannot erase a signed hold.
            }
            if ($listed !== null && $listed['status'] !== $status) {
                continue;
            }
            $state = match (true) {
                $status === 'COMPLETE' => 'confirmed',
                $status === 'FAIL' && $remote['status'] === 'SUCCESS' && $row->notice_status !== 'COMPLETE' => 'failed',
                default => null,
            };
            if ($state === null) {
                continue;
            }
            DB::transaction(function () use ($row, $credentials, $state): void {
                $this->lockCredentials($credentials);
                $query = $this->identity($credentials['project_id'], (string) $row->payment_id, (string) $row->refund_id);
                $current = $query->lockForUpdate()->first();
                if ($current === null || $current->state !== 'pending' || (int) $current->revision !== (int) $row->revision
                    || (int) $current->amount_minor !== (int) $row->amount_minor) {
                    return;
                }
                $query->update(['state' => $state, 'revision' => (int) $row->revision + 1, 'updated_at' => now()]);
                $this->auditEvidence((string) $row->payment_id, (string) $row->refund_id, $state);
            }, 3);
        }
    }

    /** Read under the shared settings lock when deciding whether to credit. */
    public function state(string $project, string $payment): string
    {
        $query = $this->payment($project, $payment);
        if ((clone $query)->where('state', 'confirmed')->exists()) {
            return 'confirmed';
        }

        return $query->where('state', 'pending')->exists() ? 'pending' : 'none';
    }

    public function hasNotice(string $project, string $payment, string $refund): bool
    {
        return $this->identity($project, $payment, $refund)->exists();
    }

    /** @return list<string> */
    public function failedHolds(string $project, string $payment): array
    {
        return $this->payment($project, $payment)->where('state', 'failed')->pluck('refund_id')->map(static fn (string $id): string => 'refund:'.$id)->all();
    }

    /** @param array{id:string,paymentId:string,status:string,amountMinor:int} $notice */
    public function acknowledged(string $project, array $notice): bool
    {
        return $this->verifiedNoticeState($project, $notice) !== null;
    }

    /** @param array{id:string,paymentId:string,status:string,amountMinor:int} $notice */
    public function verifiedNoticeState(string $project, array $notice): ?string
    {
        $row = $this->identity($project, $notice['paymentId'], $notice['id'])->first();
        if ($row === null || (int) $row->amount_minor !== $notice['amountMinor']) {
            return null;
        }

        return match (true) {
            $row->state === 'confirmed' => 'review',
            $row->state === 'failed' && $notice['status'] === 'FAIL' => 'fail',
            default => null,
        };
    }

    private function identity(string $project, string $payment, string $refund): Builder
    {
        return DB::table(self::TABLE)->where('identity_hash', $this->identityHash($project, $payment, $refund));
    }

    private function payment(string $project, string $payment): Builder
    {
        return DB::table(self::TABLE)->where('payment_scope', $this->paymentHash($project, $payment));
    }

    private function identityHash(string $project, string $payment, string $refund): string
    {
        return hash('sha256', json_encode([$project, $payment, $refund], JSON_THROW_ON_ERROR));
    }

    private function paymentHash(string $project, string $payment): string
    {
        return hash('sha256', json_encode([$project, $payment], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,string> $credentials */
    private function lockCredentials(array $credentials): void
    {
        DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
        if (config('donation-payments.callbacks_enabled') !== true
            || $this->settings->credentialsForDriver('antilopay') !== $credentials) {
            throw new RuntimeException('Antilopay refund credentials changed.');
        }
    }

    private function auditEvidence(string $payment, string $refund, string $state): void
    {
        if ($this->audit->system('module', 'donations.antilopay_refund_'.$state, 'donations-antilopay-refund', [
            'payment_id' => $payment, 'refund_id' => $refund,
        ]) === null) {
            throw new RuntimeException('Unable to audit Antilopay refund evidence.');
        }
    }
}
