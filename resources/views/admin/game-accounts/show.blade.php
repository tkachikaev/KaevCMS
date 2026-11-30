@extends('admin.layouts.panel')
@section('title', __('Game account :login', ['login' => $login]))
@section('description', __('Game account details from the selected LoginServer.'))
@section('content')
<div class="admin-page-toolbar">
    <a wire:navigate class="button button-secondary" href="{{ route('admin.game-accounts.index', ['login_server_id' => $server->id, 'target_user_id' => $targetUser?->id]) }}">← {{ __('Back to game accounts') }}</a>
</div>
@if($unavailable)
    <div class="notice notice-warning">{{ __('The LoginServer account data is unavailable. Try again later.') }}</div>
@elseif($missing)
    <div class="notice notice-warning">{{ __('The game account is no longer present on this LoginServer.') }}</div>
@else
    <div class="user-detail-grid game-account-detail-grid">
        <div class="user-detail-main">
            <section class="form-card user-profile-card">
                <div class="user-profile-heading">
                    <div class="game-account-profile-identity">
                        <span class="user-profile-eyebrow">{{ __('General information') }}</span>
                        <h2>{{ $account['login'] }}</h2>
                    </div>
                    <div class="user-profile-badges">
                        <span @class(['status-badge', 'status-badge-success' => $account['status'] === 'active', 'status-badge-danger' => $account['status'] === 'blocked', 'status-badge-muted' => $account['status'] === 'unknown'])>{{ __(match($account['status']) {'active' => 'Active', 'blocked' => 'Blocked', default => 'Unknown'}) }}</span>
                    </div>
                </div>
                <dl class="user-definition-list">
                    <div><dt>{{ __('Login server') }}</dt><dd>{{ $server->name }}</dd></div>
                    <div><dt>{{ __('Created on server') }}</dt><dd>{{ $account['created_at'] ?? '—' }}</dd></div>
                    <div><dt>{{ __('Last activity') }}</dt><dd>{{ $account['last_active'] ?? '—' }}</dd></div>
                </dl>
            </section>
            @forelse($worlds as $world)
                <section class="form-card">
                    <div class="admin-card-heading">
                        <h2>{{ $world['server']->nameFor() }} — {{ __('Characters') }}</h2>
                        @if($world['data'] !== null)
                            <span class="status-badge status-badge-muted admin-num">{{ format_number($world['data']['count']) }}</span>
                        @endif
                    </div>
                    @if($world['data'] === null)
                        <p>{{ __('Character data is unavailable for this world.') }}</p>
                    @elseif($world['data']['characters'] === [])
                        <p>{{ __('No characters found') }}</p>
                    @else
                        <div class="admin-table-wrap">
                            <table class="admin-table">
                                <thead><tr><th>{{ __('Character') }}</th><th>{{ __('Level') }}</th><th>{{ __('Status') }}</th></tr></thead>
                                <tbody>
                                    @foreach($world['data']['characters'] as $character)
                                        <tr>
                                            <td data-label="{{ __('Character') }}">
                                                <div class="admin-character-identity">
                                                    <x-game-character-avatar :character="$character" class="admin-character-avatar" />
                                                    <div class="admin-character-copy">
                                                        <strong>{{ $character['name'] }}</strong>
                                                        <small>{{ $character['class_name'] }}</small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td data-label="{{ __('Level') }}"><strong class="admin-num">{{ format_number($character['level']) }}</strong></td>
                                            <td data-label="{{ __('Status') }}"><span @class(['status-badge', 'status-badge-success' => $character['online'], 'status-badge-muted' => !$character['online']])>{{ $character['online'] ? __('Online') : __('Offline') }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if(count($world['data']['characters']) < $world['data']['count'])
                            <p>{{ __('Showing :shown of :total characters.', ['shown' => count($world['data']['characters']), 'total' => $world['data']['count']]) }}</p>
                        @endif
                    @endif
                </section>
            @empty
                <div class="admin-empty-state">{{ __('No GameServers are configured for this LoginServer.') }}</div>
            @endforelse
        </div>
        <aside class="user-detail-side">
            <section class="form-card user-action-card game-account-owner-card">
                <h2>{{ __('CMS user') }}</h2>
                <div class="game-account-owner-summary">
                    <span @class(['status-badge', 'status-badge-success' => $account['binding'] === 'linked', 'status-badge-muted' => $account['binding'] === 'unlinked', 'status-badge-warning' => !in_array($account['binding'], ['linked', 'unlinked'], true)])>{{ __(match($account['binding']) {'linked' => 'Linked to CMS', 'pending' => 'Pending creation', 'failed' => 'Failed creation', 'conflict' => 'Identity requires verification', default => 'Not linked'}) }}</span>
                    @if($account['owner'])
                        <div class="game-account-owner-identity">
                            <strong>{{ $account['owner']->name }}</strong>
                            <span>{{ $account['owner']->email }}</span>
                            <small>ID {{ $account['owner']->id }}</small>
                        </div>
                        <x-admin.button wire:navigate :href="route('admin.users.show', $account['owner'])">{{ __('User details') }}</x-admin.button>
                    @endif
                </div>
                @if(auth('admin')->user()?->hasPermission(\App\Auth\AdminPermission::UsersManage))
                    @if(in_array($account['binding'], ['linked', 'unlinked'], true))
                        <div class="game-account-owner-actions">
                            @if($account['binding'] === 'unlinked')
                                <x-admin.button wire:navigate variant="primary" :href="route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => $login, 'operation' => 'link', 'target_user_id' => $targetUser?->id])">{{ __('Link account') }}</x-admin.button>
                            @else
                                <x-admin.button wire:navigate :href="route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => $login, 'operation' => 'transfer', 'target_user_id' => $targetUser?->id])">{{ __('Transfer account') }}</x-admin.button>
                                <x-admin.button wire:navigate variant="danger" :href="route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => $login, 'operation' => 'unlink'])">{{ __('Unlink account') }}</x-admin.button>
                            @endif
                        </div>
                    @endif
                @endif
            </section>
        </aside>
    </div>
@endif
<section class="form-card game-account-history">
    <h2>{{ __('Ownership history') }}</h2>
    @if($history === null || $history->isEmpty())
        <p>{{ __('No ownership history recorded.') }}</p>
    @else
        <div class="admin-table-wrap">
            <table class="admin-table">
                <thead><tr><th>{{ __('Date and time') }}</th><th>{{ __('Action') }}</th><th>{{ __('Previous owner') }}</th><th>{{ __('New owner') }}</th><th>{{ __('Actor') }}</th><th>{{ __('Reason') }}</th></tr></thead>
                <tbody>
                    @foreach($history as $event)
                        <tr>
                            <td data-label="{{ __('Date and time') }}">{{ $event->created_at->format('d.m.Y H:i:s') }}</td>
                            <td data-label="{{ __('Action') }}">{{ __(match($event->action) {'baseline' => 'Ownership recorded', 'created' => 'Account created', 'linked' => 'Account linked', 'unlinked' => 'Account unlinked', 'transferred' => 'Account transferred', default => 'Unknown'}) }}</td>
                            <td data-label="{{ __('Previous owner') }}">{{ $event->previous_user_id === null ? '—' : ($event->previous_user_name ?? '').' #'.$event->previous_user_id }}</td>
                            <td data-label="{{ __('New owner') }}">{{ $event->new_user_id === null ? '—' : ($event->new_user_name ?? '').' #'.$event->new_user_id }}</td>
                            <td data-label="{{ __('Actor') }}">{{ __(match($event->actor_type) {'admin' => 'Administrator', 'user' => 'User', default => 'System'}) }} @if($event->actor_id !== null) {{ $event->actor_name }} #{{ $event->actor_id }} @endif</td>
                            <td data-label="{{ __('Reason') }}">{{ $event->reason ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-admin.pagination :paginator="$history" numbered />
    @endif
</section>
@endsection
