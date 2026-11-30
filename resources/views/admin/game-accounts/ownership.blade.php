@extends('admin.layouts.panel')
@section('title', __(match($operation) {'link' => 'Link account', 'transfer' => 'Transfer account', default => 'Unlink account'}))
@section('description', $login.' · '.$server->name)
@section('content')
<div class="admin-page-toolbar">
    <x-admin.button wire:navigate :href="route('admin.game-accounts.show', ['login_server_id' => $server->id, 'login' => $login])">← {{ __('Details') }}</x-admin.button>
</div>
<section class="form-card">
    <h2>{{ __('General information') }}</h2>
    <dl class="user-definition-list">
        <div><dt>{{ __('Game login') }}</dt><dd>{{ $login }}</dd></div>
        <div><dt>{{ __('LoginServer') }}</dt><dd>{{ $server->name }}</dd></div>
        <div><dt>{{ __('Previous owner') }}</dt><dd>{{ $link?->user ? $link->user->name.' · '.$link->user->email.' (#'.$link->user->id.')' : __('Not linked') }}</dd></div>
    </dl>
    @if($link?->password_write_token !== null)
        <div class="notice notice-warning">{{ __('A previous game password change has not been resolved. Contact the administrator.') }}</div>
    @elseif(!$verified)
        <div class="notice notice-warning">{{ __('The game account requires verification before ownership can be changed.') }}</div>
    @else
        @if($operation !== 'unlink')
            <x-admin.filter-bar :action="route('admin.game-accounts.ownership')">
                <input type="hidden" name="login_server_id" value="{{ $server->id }}">
                <input type="hidden" name="login" value="{{ $login }}">
                <input type="hidden" name="operation" value="{{ $operation }}">
                <x-admin.field for="owner-search" :label="__('Find a CMS user')">
                    <input type="search" id="owner-search" name="owner_q" value="{{ $search }}" maxlength="255" placeholder="{{ __('Username, email or ID') }}" required>
                </x-admin.field>
                <x-admin.button type="submit">{{ __('Search') }}</x-admin.button>
            </x-admin.filter-bar>
            @if($targets->isEmpty())
                <p>{{ __('Search for the new CMS owner to continue.') }}</p>
            @elseif($worlds->isEmpty())
                <div class="notice notice-warning">{{ __('No GameServers are configured for this LoginServer.') }}</div>
            @endif
        @endif
        @if($operation === 'unlink' || ($targets->isNotEmpty() && $worlds->isNotEmpty()))
            <form method="POST" action="{{ route('admin.game-accounts.ownership.update') }}" class="settings-form">
                @csrf
                <input type="hidden" name="login_server_id" value="{{ $server->id }}">
                <input type="hidden" name="login" value="{{ $login }}">
                <input type="hidden" name="operation" value="{{ $operation }}">
                <input type="hidden" name="account_id" value="{{ $link?->id }}">
                <input type="hidden" name="ownership_revision" value="{{ $link?->ownership_revision ?? 0 }}">
                @if($operation !== 'unlink')
                    <x-admin.field for="new-owner" name="new_user_id" :label="__('New owner')">
                        <select id="new-owner" name="new_user_id" required>
                            <option value="">{{ __('Select a CMS user') }}</option>
                            @foreach($targets as $target)
                                <option value="{{ $target->id }}" @selected($targets->count() === 1 || (string) old('new_user_id') === (string) $target->id)>{{ $target->name }} · {{ $target->email }} (#{{ $target->id }})</option>
                            @endforeach
                        </select>
                    </x-admin.field>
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
                <div class="admin-row-actions">
                    <x-admin.button type="submit" variant="primary">{{ __(match($operation) {'link' => 'Link account', 'transfer' => 'Transfer account', default => 'Unlink account'}) }}</x-admin.button>
                    <x-admin.button wire:navigate :href="route('admin.game-accounts.show', ['login_server_id' => $server->id, 'login' => $login])">{{ __('Cancel') }}</x-admin.button>
                </div>
            </form>
        @endif
    @endif
</section>
@endsection
