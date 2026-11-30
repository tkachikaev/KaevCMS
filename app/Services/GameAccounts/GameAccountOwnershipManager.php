<?php

namespace App\Services\GameAccounts;

use App\Auth\AdminPermission;
use App\Contracts\GameAccountGateway;
use App\Contracts\GameRewardQueueGateway;
use App\Models\Admin;
use App\Models\CharacterRescueOperation;
use App\Models\GameAccountOwnershipEvent;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\ModuleState;
use App\Models\RewardDelivery;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\AuditLogger;
use App\Services\GameAccountSettings;
use App\Support\Rewards\RewardQueuePayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Atomic CMS ownership changes. Existing account identity and reward history
 * are never replaced when a link changes.
 */
final class GameAccountOwnershipManager
{
    public function __construct(
        private readonly GameAccountGateway $gateway,
        private readonly GameRewardQueueGateway $rewardQueue,
        private readonly GameAccountQuota $quota,
        private readonly GameAccountSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function change(
        Admin $admin,
        int $loginServerId,
        string $login,
        ?int $expectedAccountId,
        int $expectedRevision,
        ?int $newUserId,
        ?int $registrationGameServerId,
        string $reason,
    ): UserGameAccount {
        if (! $admin->is_active || ! $admin->hasPermission(AdminPermission::UsersManage)) {
            throw new AuthorizationException;
        }
        $reason = trim($reason);
        if (! mb_check_encoding($reason, 'UTF-8')) {
            throw ValidationException::withMessages(['reason' => __('Enter a reason of up to 500 characters.')]);
        }
        if (! mb_check_encoding($login, 'UTF-8') || trim($login) !== $login || $login === ''
            || strlen($login) > 45 || preg_match('/\A[A-Za-z0-9]+\z/D', $login) !== 1
            || $expectedRevision < 0 || ($expectedAccountId === null && $expectedRevision !== 0)) {
            $this->reject('The game account identity is invalid.');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => __('Enter a reason of up to 500 characters.')]);
        }
        if (($newUserId === null) !== ($registrationGameServerId === null)) {
            $this->reject('Select a CMS user and a compatible GameServer.');
        }

        $normalized = Str::lower($login);
        // Initial read only discovers which owner rows to lock. All
        // decisions, including the optimistic revision, are checked again.
        $initial = UserGameAccount::query()
            ->where('login_server_id', $loginServerId)->where('normalized_login', $normalized)->first();

        /** @var array{UserGameAccount,GameAccountOwnershipEvent} $result */
        $result = DB::transaction(function () use ($admin, $loginServerId, $login, $normalized, $initial, $expectedAccountId, $expectedRevision, $newUserId, $registrationGameServerId, $reason): array {
            $actor = Admin::query()->lockForUpdate()->find($admin->id);
            if ($actor === null || ! $actor->is_active || ! $actor->hasPermission(AdminPermission::UsersManage)) {
                throw new AuthorizationException;
            }

            // Match the creation flow: users, GameServer, LoginServer, account.
            // Lock discovered owner and requested user in ascending ID order before validating the change.
            $ids = array_values(array_unique(array_filter([$initial?->user_id, $newUserId], static fn (?int $id): bool => $id !== null)));
            sort($ids);
            $users = User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // A disabled module can still have old persisted invitations. Check
            // its schema after the user locks, so a plain read cannot establish
            // an older MySQL transaction snapshot before the quota is serialized.
            $this->assertVotingSchema();

            $worlds = GameServer::query()->where('login_server_id', $loginServerId)->orderBy('id')->lockForUpdate()->get();
            $world = $registrationGameServerId === null ? null : $worlds->firstWhere('id', $registrationGameServerId);
            $server = LoginServer::query()->lockForUpdate()->findOrFail($loginServerId);
            $account = UserGameAccount::query()
                ->where('login_server_id', $server->id)->where('normalized_login', $normalized)->lockForUpdate()->first();

            if ($account?->id !== $expectedAccountId
                || ($account->ownership_revision ?? 0) !== $expectedRevision
                || $account?->user_id !== $initial?->user_id) {
                $this->reject('The account ownership changed. Reload the page and try again.');
            }
            if ($account !== null && ($account->game_login !== $login || ! $account->isActive()
                || $account->creation_processing_at !== null)) {
                $this->reject('The game account requires verification before ownership can be changed.');
            }
            $previous = $account?->user_id === null ? null : $users->get($account->user_id);
            $target = $newUserId === null ? null : $users->get($newUserId);
            if (($account?->user_id !== null && $previous === null) || ($newUserId !== null && ($target === null || ! $target->is_active))) {
                $this->reject('The selected CMS user is unavailable.');
            }
            if ($account?->user_id === $newUserId) {
                $this->reject('The game account ownership is already in the requested state.');
            }

            if ($previous !== null && $target !== null) {
                $this->reject('Unlink the game account before linking it to another CMS user.');
            }

            if ($target !== null) {
                if ($world === null || $world->login_server_id !== $server->id || ! $world->connectionConfigured()) {
                    $this->reject('Select a CMS user and a compatible GameServer.');
                }
                $world->setRelation('loginServer', $server);
                try {
                    foreach ($worlds as $candidate) {
                        $candidate->setRelation('loginServer', $server);
                        if (! $candidate->connectionConfigured() || ! $this->gateway->ownershipCompatible($server, $candidate)) {
                            $this->reject('LoginServer and GameServer ownership comparisons are incompatible.');
                        }
                    }
                    $summary = $this->gateway->supportsGameServer($world)
                        ? $this->gateway->accountSummary($server, $login) : null;
                } catch (ValidationException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    Log::warning('Game account ownership verification failed.', [
                        'login_server_id' => $server->id, 'exception_class' => $exception::class,
                    ]);
                    $this->reject('The LoginServer account data is unavailable. Try again later.');
                }
                if ($summary === null || $summary['login'] !== $login) {
                    $this->reject('The game account requires verification before ownership can be changed.');
                }
                if ($this->quota->reached($target, $this->settings->values()['max_accounts'])) {
                    $this->reject('The selected CMS user has reached the game account limit.');
                }
            }

            if ($account !== null) {
                if ($account->password_write_token !== null) {
                    $this->reject('Resolve unfinished game account operations before changing ownership.');
                }
                if (RewardDelivery::query()->where('user_game_account_id', $account->id)
                    ->whereIn('status', RewardDelivery::RECONCILABLE_STATUSES)->lockForUpdate()->first(['id']) !== null
                    || CharacterRescueOperation::query()->where('user_game_account_id', $account->id)
                        ->where('status', CharacterRescueOperation::STATUS_PENDING)->lockForUpdate()->first(['id']) !== null) {
                    $this->reject('Resolve unfinished game account operations before changing ownership.');
                }
                // Only exact, terminal external rows prove settlement. Terminal
                // rows cannot be reopened under the consumer contract.
                $queued = RewardDelivery::query()->where('user_game_account_id', $account->id)
                    ->where('status', RewardDelivery::STATUS_QUEUED)
                    ->whereNull('ownership_settled_at');
                if ((clone $queued)->whereNotIn('game_server_id', $worlds->modelKeys())->lockForUpdate()->first(['id']) !== null) {
                    $this->reject('Resolve unfinished game account operations before changing ownership.');
                }
                foreach ($worlds as $queuedWorld) {
                    (clone $queued)->where('game_server_id', $queuedWorld->id)->with('items')->lockForUpdate()
                        ->chunkById(100, function ($deliveries) use ($queuedWorld): void {
                            $payloads = $deliveries->map(static fn (RewardDelivery $delivery): RewardQueuePayload => RewardQueuePayload::fromDelivery($delivery))->values()->all();
                            if (! $this->rewardQueue->deliveriesSettled($queuedWorld, $payloads)) {
                                $this->reject('Resolve unfinished game account operations before changing ownership.');
                            }
                            RewardDelivery::query()->whereKey($deliveries->modelKeys())
                                ->where('status', RewardDelivery::STATUS_QUEUED)->whereNull('ownership_settled_at')
                                ->toBase()->update(['ownership_settled_at' => now()]);
                        });
                }
                if (! $account->ownershipEvents()->exists()) {
                    $account->ownershipEvents()->create([
                        'revision' => $account->ownership_revision,
                        'action' => GameAccountOwnershipEvent::ACTION_BASELINE,
                        'new_user_id' => $previous?->id,
                        'new_user_name' => $previous?->name,
                        'actor_type' => 'system',
                        'created_at' => now(),
                    ]);
                }
            } else {
                $account = new UserGameAccount;
                $account->forceFill([
                    'login_server_id' => $server->id,
                    'game_login' => $login,
                    'normalized_login' => $normalized,
                    'created_via_cms' => false,
                ]);
            }

            $action = $target === null ? GameAccountOwnershipEvent::ACTION_UNLINKED : GameAccountOwnershipEvent::ACTION_LINKED;
            $account->forceFill([
                'user_id' => $target?->id,
                'registration_game_server_id' => $target === null ? $account->registration_game_server_id : $world->id,
                'ownership_revision' => $expectedRevision + 1,
            ])->save();

            $event = $account->ownershipEvents()->create([
                'revision' => $account->ownership_revision,
                'action' => $action,
                'previous_user_id' => $previous?->id,
                'previous_user_name' => $previous?->name,
                'new_user_id' => $target?->id,
                'new_user_name' => $target?->name,
                'actor_type' => 'admin',
                'actor_id' => $actor->id,
                'actor_name' => $actor->name,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            return [$account, $event];
        }, 3);
        [$account, $event] = $result;

        // The permanent event was committed with ownership. The ordinary
        // audit log is supplementary and may be retained for a shorter period.
        $this->audit->success(
            category: 'game_account',
            action: 'admin.game_account_'.$event->action,
            actor: $admin,
            target: $account,
            details: [
                'ownership_revision' => $event->revision,
                'login_server_id' => $account->login_server_id,
                'previous_user_id' => $event->previous_user_id,
                'new_user_id' => $event->new_user_id,
                'ownership_event_id' => $event->id,
            ],
        );

        return $account;
    }

    private function assertVotingSchema(): void
    {
        if (! Schema::hasTable('module_voting_bindings')) {
            if (ModuleState::query()->whereKey('voting')->where('enabled', true)->exists()
                || Schema::hasTable('module_voting_votes')) {
                $this->reject('Apply the Voting module database update before changing account ownership.');
            }

            return;
        }
        if (! Schema::hasColumn('module_voting_bindings', 'ownership_revision')) {
            $this->reject('Apply the Voting module database update before changing account ownership.');
        }
        if (Schema::hasIndex('module_voting_bindings', ['project_id', 'user_id', 'user_game_account_id', 'game_server_id'], 'unique')
            || ! Schema::hasIndex('module_voting_bindings', ['project_id', 'user_id', 'user_game_account_id', 'game_server_id', 'ownership_revision'], 'unique')) {
            $this->reject('Apply the Voting module database update before changing account ownership.');
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['game_account' => __($message)]);
    }
}
