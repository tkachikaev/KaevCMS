<?php

namespace App\Console\Commands;

use App\Models\CharacterRescueOperation;
use App\Models\UserGameAccount;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class ResolveGameAccountWriteCommand extends Command
{
    protected $signature = 'kaevcms:game-account-write-resolve
        {kind? : password or rescue}
        {operation? : Exact pending operation UUID}
        {--result= : applied or not-applied, verified on the original game database}
        {--reason= : Reason and verification evidence, without credentials}
        {--verified : Confirm all CMS workers and outstanding external database writes have stopped and the outcome was checked}';

    protected $description = 'List uncertain game account writes or record a manually verified outcome during maintenance';

    public function handle(AuditLogger $audit): int
    {
        $kind = (string) $this->argument('kind');
        $operation = (string) $this->argument('operation');
        if ($kind === '' && $operation === '') {
            $this->table(['Type', 'Operation', 'Account ID', 'Login'], UserGameAccount::query()
                ->whereNotNull('password_write_token')->orderBy('id')->limit(100)->get()
                ->map(static fn (UserGameAccount $account): array => ['password', $account->password_write_token, $account->id, $account->game_login])->all());
            $this->table(['Type', 'Operation', 'Account ID', 'Login'], CharacterRescueOperation::query()
                ->where('status', CharacterRescueOperation::STATUS_PENDING)->orderBy('id')->limit(100)->get()
                ->map(static fn (CharacterRescueOperation $rescue): array => ['rescue', $rescue->operation_uuid, $rescue->user_game_account_id, $rescue->account_login])->all());

            return self::SUCCESS;
        }
        $result = (string) $this->option('result');
        $reason = trim((string) $this->option('reason'));
        if (! in_array($kind, ['password', 'rescue'], true) || ! Str::isUuid($operation)
            || ! in_array($result, ['applied', 'not-applied'], true)
            || ! mb_check_encoding($reason, 'UTF-8') || $reason === '' || mb_strlen($reason) > 500) {
            $this->error('Specify a pending operation UUID, result and a reason of up to 500 characters.');

            return self::FAILURE;
        }
        if (! app()->isDownForMaintenance() || ! $this->option('verified')) {
            $this->error('Maintenance mode and verified external outcome with all outstanding writers stopped are required.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($kind, $operation, $result, $reason, $audit): void {
                if ($kind === 'password') {
                    $account = UserGameAccount::query()->where('password_write_token', $operation)->lockForUpdate()->first();
                    if ($account === null) {
                        throw new RuntimeException('Pending password operation not found.');
                    }
                    $account->forceFill(['password_write_token' => null])->save();
                    $target = $account;
                } else {
                    $rescue = CharacterRescueOperation::query()->where('operation_uuid', $operation)->lockForUpdate()->first();
                    if ($rescue === null || $rescue->status !== CharacterRescueOperation::STATUS_PENDING) {
                        throw new RuntimeException('Pending rescue operation not found.');
                    }
                    $rescue->forceFill([
                        'status' => $result === 'applied' ? CharacterRescueOperation::STATUS_SUCCESS : CharacterRescueOperation::STATUS_FAILED,
                        'failure_code' => $result === 'applied' ? null : 'operator_verified_not_applied',
                        // Use the resolution time conservatively for the cooldown.
                        'completed_at' => now(),
                    ])->save();
                    $target = $rescue;
                }
                if ($audit->system('game_account', 'game_account.write_resolved', $target, [
                    'operation_uuid' => $operation,
                    'kind' => $kind,
                    'verified_result' => $result,
                    'reason' => $reason,
                ]) === null) {
                    throw new RuntimeException('Cannot persist recovery audit.');
                }
            });
        } catch (RuntimeException) {
            $this->error('Recovery refused or could not be committed. No operation was cleared.');

            return self::FAILURE;
        }

        $this->info('Verified outcome recorded. No external game database write was performed.');

        return self::SUCCESS;
    }
}
