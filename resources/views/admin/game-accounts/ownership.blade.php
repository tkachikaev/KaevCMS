@extends('admin.layouts.panel')
@section('title', __(match($operation) {'link' => 'Link account', 'transfer' => 'Transfer account', default => 'Unlink account'}))
@section('description', $login.' · '.$server->name)
@section('content')
<div class="admin-page-toolbar">
    <x-admin.button wire:navigate :href="route('admin.game-accounts.show', ['login_server_id' => $server->id, 'login' => $login])">← {{ __('Details') }}</x-admin.button>
</div>
@php
    $ownershipUrl = ['login_server_id' => $server->id, 'login' => $login, 'operation' => $operation];
@endphp
<div class="user-detail-grid game-account-detail-grid">
    <div class="user-detail-main">
        @if($link?->password_write_token !== null)
            <div class="notice notice-warning">{{ __('A previous game password change has not been resolved. Contact the administrator.') }}</div>
        @elseif(!$verified)
            <div class="notice notice-warning">{{ __('The game account requires verification before ownership can be changed.') }}</div>
        @elseif($operation !== 'unlink' && $worlds->isEmpty())
            <div class="notice notice-warning">{{ __('No GameServers are configured for this LoginServer.') }}</div>
        @elseif($operation !== 'unlink' && !$selectedTarget)
            <x-admin.filter-bar :action="route('admin.game-accounts.ownership')" class="game-account-owner-filters">
                <input type="hidden" name="login_server_id" value="{{ $server->id }}">
                <input type="hidden" name="login" value="{{ $login }}">
                <input type="hidden" name="operation" value="{{ $operation }}">
                <div>
                    <label for="owner-search">{{ __('Find a CMS user') }}</label>
                    <input type="search" id="owner-search" name="owner_q" value="{{ $search }}" maxlength="255" placeholder="{{ __('Username, email or ID') }}">
                </div>
                <x-admin.button type="submit" variant="primary">{{ __('Apply') }}</x-admin.button>
                @if($search !== '' || $targetUnavailable)
                    <x-admin.button wire:navigate :href="route('admin.game-accounts.ownership', $ownershipUrl)">{{ __('Reset') }}</x-admin.button>
                @endif
            </x-admin.filter-bar>
            @if($targetUnavailable)
                <div class="notice notice-warning">{{ __('The selected CMS user is unavailable.') }}</div>
            @endif
            @if($targets->isEmpty())
                <div class="admin-empty-state empty-state"><h2>{{ __('No users found') }}</h2><p>{{ __('Search for the new CMS owner to continue.') }}</p></div>
            @else
                <div class="admin-card-list game-account-owner-list">
                    <div class="admin-card-list-header game-account-owner-row game-account-owner-row-header">
                        <span>{{ __('User') }}</span><span>Email</span><span></span>
                    </div>
                    @foreach($targets as $target)
                        <article class="admin-card-row game-account-owner-row">
                            <div class="user-list-identity">
                                <strong title="{{ $target->name }}">{{ $target->name }}</strong>
                                <small>ID {{ $target->id }}</small>
                            </div>
                            <div class="user-list-email"><span title="{{ $target->email }}">{{ $target->email }}</span></div>
                            <x-admin.button wire:navigate :href="route('admin.game-accounts.ownership', $ownershipUrl + ['target_user_id' => $target->id, 'owner_q' => $search])">{{ __('Select user') }}</x-admin.button>
                        </article>
                    @endforeach
                </div>
                @if($targets->count() === 25)
                    <p class="game-account-owner-hint">{{ __('Showing up to 25 users. Refine your search to find other users.') }}</p>
                @endif
            @endif
        @else
            <section class="form-card">
                <h2>{{ __('Confirm ownership change') }}</h2>
                @if($selectedTarget)
                    <div class="game-account-selected-owner">
                        <div class="game-account-owner-identity">
                            <small>{{ __('New owner') }}</small>
                            <strong>{{ $selectedTarget->name }}</strong>
                            <span>{{ $selectedTarget->email }}</span>
                            <small>ID {{ $selectedTarget->id }}</small>
                        </div>
                        <x-admin.button wire:navigate :href="route('admin.game-accounts.ownership', $ownershipUrl + ['owner_q' => $search])">{{ __('Change user') }}</x-admin.button>
                    </div>
                @endif
                <form method="POST" action="{{ route('admin.game-accounts.ownership.update') }}" class="settings-form">
                    @csrf
                    <input type="hidden" name="login_server_id" value="{{ $server->id }}">
                    <input type="hidden" name="login" value="{{ $login }}">
                    <input type="hidden" name="operation" value="{{ $operation }}">
                    <input type="hidden" name="account_id" value="{{ $link?->id }}">
                    <input type="hidden" name="ownership_revision" value="{{ $link?->ownership_revision ?? 0 }}">
                    @if($operation !== 'unlink')
                        <input type="hidden" name="new_user_id" value="{{ $selectedTarget->id }}">
                        @error('new_user_id')<small class="admin-field-error" role="alert">{{ $message }}</small>@enderror
                        <x-admin.field for="registration-world" name="registration_game_server_id" :label="__('GameServer')">
                            <select id="registration-world" name="registration_game_server_id" required>
                                <option value="">{{ __('Select a GameServer') }}</option>
                                @foreach($worlds as $world)
                                    <option value="{{ $world->id }}" @selected($worlds->count() === 1 || (string) old('registration_game_server_id', $link?->registration_game_server_id) === (string) $world->id)>{{ $world->nameFor() }}</option>
                                @endforeach
                            </select>
                        </x-admin.field>
                    @endif
                    <div class="notice notice-warning">{{ __('Ownership changes do not change game passwords or transfer CMS funds and inventory. The previous owner may still know the game password.') }}</div>
                    <x-admin.field for="ownership-reason" name="reason" :label="__('Reason')">
                        <textarea id="ownership-reason" name="reason" maxlength="500" rows="3" required>{{ old('reason') }}</textarea>
                    </x-admin.field>
                    <label class="settings-remove-row"><input type="checkbox" name="confirm_ownership" value="1" required><span>{{ __('I confirm this change of game account ownership.') }}</span></label>
                    @error('confirm_ownership')<small class="admin-field-error" role="alert">{{ $message }}</small>@enderror
                    <div class="admin-row-actions">
                        <x-admin.button type="submit" :variant="$operation === 'unlink' ? 'danger' : 'primary'">{{ __(match($operation) {'link' => 'Link account', 'transfer' => 'Transfer account', default => 'Unlink account'}) }}</x-admin.button>
                        <x-admin.button wire:navigate :href="route('admin.game-accounts.show', ['login_server_id' => $server->id, 'login' => $login])">{{ __('Cancel') }}</x-admin.button>
                    </div>
                </form>
            </section>
        @endif
    </div>
    <aside class="user-detail-side">
        <section class="form-card user-profile-card">
            <div class="user-profile-heading">
                <div class="game-account-profile-identity">
                    <span class="user-profile-eyebrow">{{ __('Game login') }}</span>
                    <h2>{{ $login }}</h2>
                </div>
            </div>
            <dl class="user-definition-list game-account-ownership-summary">
                <div><dt>{{ __('Login server') }}</dt><dd>{{ $server->name }}</dd></div>
                <div><dt>{{ __('Previous owner') }}</dt><dd>{{ $link?->user ? $link->user->name.' · '.$link->user->email.' (#'.$link->user->id.')' : __('Not linked') }}</dd></div>
            </dl>
        </section>
    </aside>
</div>
@endsection
