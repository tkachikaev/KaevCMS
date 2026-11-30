<?php

namespace App\Services\GameAccounts;

use App\Contracts\GameAccountGateway;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class GameAccountPasswordChanger
{
    public function __construct(
        private readonly GameAccountGateway $gateway,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function change(
        User $user,
        UserGameAccount $account,
        string $currentPassword,
        string $newPassword,
    ): void {
        try {
            // Persist intent before the external write, so a worker crash or
            // lost response leaves a durable barrier against ownership changes.
            $token = (string) Str::uuid();
            DB::transaction(function () use ($user, $account, $currentPassword, $newPassword, $token): void {
                [$owner, $locked] = $this->lockOwned($user, $account);
                $this->validatePasswords($owner, $locked, $currentPassword, $newPassword);
                if ($locked->password_write_token !== null) {
                    throw ValidationException::withMessages(['game_password' => __('A previous game password change has not been resolved. Contact the administrator.')]);
                }
                $locked->forceFill(['password_write_token' => $token])->save();
            });

            // Never execute a superseded request or retry a DB write automatically.
            $changed = DB::transaction(function () use ($user, $account, $currentPassword, $newPassword, $token): bool|ValidationException {
                try {
                    [$owner, $locked] = $this->lockOwned($user, $account);
                    if ($locked->password_write_token !== $token) {
                        throw ValidationException::withMessages([
                            'game_password' => __('The game account is no longer available.'),
                        ]);
                    }
                    $this->validatePasswords($owner, $locked, $currentPassword, $newPassword);
                } catch (ValidationException $exception) {
                    // No external write was attempted. Clear only this reservation
                    // and commit the cleanup before returning the validation error.
                    UserGameAccount::query()->whereKey($account->id)
                        ->where('password_write_token', $token)
                        ->update(['password_write_token' => null]);

                    return $exception;
                }
                // Exceptions from the external writer must retain the barrier.
                $changed = $this->gateway->changePassword($locked->loginServer, $locked->game_login, $newPassword);
                $locked->forceFill(['password_write_token' => null])->save();

                return $changed;
            });
            if ($changed instanceof ValidationException) {
                throw $changed;
            }
            if (! $changed) {
                throw ValidationException::withMessages([
                    'game_password' => __('The game account was not found on the LoginServer.'),
                ]);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Game account password change failed.', [
                'exception_class' => $exception::class,
                'login_server_id' => $account->login_server_id,
            ]);
            $this->auditLogger->failed(
                category: 'game_account',
                action: 'user.game_account_password_change_failed',
                actor: $user,
                target: $account,
                details: ['exception_class' => $exception::class],
            );

            throw ValidationException::withMessages([
                'game_password' => __('The game password could not be changed. Try again later.'),
            ]);
        }

        $this->auditLogger->success(
            category: 'game_account',
            action: 'user.game_account_password_changed',
            actor: $user,
            target: $account,
            details: ['login_server_id' => $account->login_server_id, 'game_login' => $account->game_login],
        );
    }

    /** @return array{User,UserGameAccount} */
    private function lockOwned(User $user, UserGameAccount $account): array
    {
        $owner = User::query()->lockForUpdate()->find($user->id);
        $locked = $owner?->availableGameAccounts()->whereKey($account->id)->lockForUpdate()->first();
        if ($owner === null || ! $owner->is_active || $locked === null
            || $locked->ownership_revision !== $account->ownership_revision) {
            throw ValidationException::withMessages(['game_password' => __('The game account is no longer available.')]);
        }

        return [$owner, $locked];
    }

    private function validatePasswords(User $user, UserGameAccount $account, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => __('The current personal account password is incorrect.'),
            ]);
        }

        if (mb_strtolower($newPassword) === mb_strtolower($account->game_login)) {
            throw ValidationException::withMessages([
                'game_password' => __('The game password must not match the game login.'),
            ]);
        }
    }
}
