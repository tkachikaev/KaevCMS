@extends('admin.layouts.panel')
@section('title', __('Game accounts'))
@section('description', __('Browse game accounts directly from the selected LoginServer.'))
@push('head')
    <link rel="stylesheet" href="{{ asset('assets/admin/css/universal-drivers.css') }}?v={{ cms_version() }}" data-navigate-track>
@endpush
@push('scripts')
    <script src="{{ asset('assets/admin/js/universal-drivers.js') }}?v={{ cms_version() }}" defer data-navigate-once></script>
@endpush
@section('content')
@if($servers->isEmpty())
    <div class="admin-empty-state empty-state"><h2>{{ __('No LoginServers configured.') }}</h2></div>
@else
    @if($targetUser)
        <div class="notice notice-info">{{ __('Link a game account to :user', ['user' => $targetUser->name.' · '.$targetUser->email]) }}</div>
    @endif
    <x-admin.filter-bar :action="route('admin.game-accounts.index')" class="game-accounts-filters">
        @if($targetUser)<input type="hidden" name="target_user_id" value="{{ $targetUser->id }}">@endif
        <div class="game-accounts-search-field">
            <label for="game-account-search">{{ __('Search') }}</label>
            <input id="game-account-search" type="search" name="q" value="{{ $search }}" maxlength="255" placeholder="{{ __('Game login prefix') }}">
        </div>
        <div>
            <label for="game-account-server">{{ __('LoginServer') }}</label>
            <select id="game-account-server" name="login_server_id">
                @foreach($servers as $option)
                    <option value="{{ $option->id }}" @selected($server?->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="game-account-binding">{{ __('Link status') }}</label>
            <select id="game-account-binding" name="binding">
                <option value="all" @selected($binding === 'all')>{{ __('All accounts') }}</option>
                <option value="linked" @selected($binding === 'linked')>{{ __('Linked to CMS') }}</option>
                <option value="unlinked" @selected($binding === 'unlinked')>{{ __('Not linked') }}</option>
            </select>
        </div>
        <div class="admin-row-actions">
            <x-admin.button type="submit" variant="primary">{{ __('Apply') }}</x-admin.button>
            @if($search !== '' || $binding !== 'all' || $after !== null)
                <x-admin.button wire:navigate :href="route('admin.game-accounts.index', ['login_server_id' => $server?->id, 'target_user_id' => $targetUser?->id])">{{ __('Reset') }}</x-admin.button>
            @endif
        </div>
    </x-admin.filter-bar>
    @if($unavailable)
        <div class="notice notice-warning">{{ __('The LoginServer account data is unavailable. Try again later.') }}</div>
    @elseif($accounts === [])
        @if($next !== null)
            <div class="admin-empty-state empty-state"><h2>{{ __('No matching accounts in this batch') }}</h2><p>{{ __('Continue to the next page to search the remaining accounts.') }}</p></div>
        @else
            <div class="admin-empty-state empty-state"><h2>{{ $after === null ? __('No game accounts found') : __('No more matching accounts') }}</h2></div>
        @endif
    @else
        @if(!$countsComplete)
            <div class="notice notice-warning">{{ __('Character counts are unavailable for one or more worlds.') }}</div>
        @endif
        <div class="admin-card-list game-accounts-list">
            <div class="admin-card-list-header game-account-row game-account-row-header" aria-hidden="true">
                <span>{{ __('Game login') }}</span>
                <span>{{ __('LoginServer') }}</span>
                <span>{{ __('CMS user') }}</span>
                <span>{{ __('Link status') }}</span>
                <span>{{ __('Created on server') }}</span>
                <span>{{ __('Last activity') }}</span>
                <span class="game-account-count">{{ __('Characters') }}</span>
                <span>{{ __('Status') }}</span>
                <span></span>
            </div>
            @foreach($accounts as $account)
                <article class="admin-card-row game-account-row">
                    <div class="game-account-cell user-list-identity">
                        <span class="game-account-cell-label">{{ __('Game login') }}</span>
                        <strong title="{{ $account['login'] }}">{{ $account['login'] }}</strong>
                    </div>
                    <div class="game-account-cell user-list-identity">
                        <span class="game-account-cell-label">{{ __('LoginServer') }}</span>
                        <strong title="{{ $server->name }}">{{ $server->name }}</strong>
                    </div>
                    <div class="game-account-cell user-list-identity game-account-owner">
                        <span class="game-account-cell-label">{{ __('CMS user') }}</span>
                        @if($account['owner'])
                            <strong><a wire:navigate href="{{ route('admin.users.show', $account['owner']) }}" title="{{ $account['owner']->name }}">{{ $account['owner']->name }}</a></strong>
                            <small title="{{ $account['owner']->email }}">{{ $account['owner']->email }}</small>
                        @else
                            <span>—</span>
                        @endif
                    </div>
                    <div class="game-account-cell">
                        <span class="game-account-cell-label">{{ __('Link status') }}</span>
                        <span @class(['status-badge', 'status-badge-success' => $account['binding'] === 'linked', 'status-badge-muted' => $account['binding'] === 'unlinked', 'status-badge-warning' => !in_array($account['binding'], ['linked', 'unlinked'], true)])>{{ __(match($account['binding']) {'linked' => 'Linked to CMS', 'pending' => 'Pending creation', 'failed' => 'Failed creation', 'conflict' => 'Identity requires verification', default => 'Not linked'}) }}</span>
                    </div>
                    <div class="game-account-cell game-account-date">
                        <span class="game-account-cell-label">{{ __('Created on server') }}</span>
                        <span class="admin-num">{{ $account['created_at'] ?? '—' }}</span>
                    </div>
                    <div class="game-account-cell game-account-date">
                        <span class="game-account-cell-label">{{ __('Last activity') }}</span>
                        <span class="admin-num">{{ $account['last_active'] ?? '—' }}</span>
                    </div>
                    <div class="game-account-cell game-account-count">
                        <span class="game-account-cell-label">{{ __('Characters') }}</span>
                        <span class="admin-num">{{ $account['character_count'] === null ? '—' : format_number($account['character_count']) }}</span>
                    </div>
                    <div class="game-account-cell">
                        <span class="game-account-cell-label">{{ __('Status') }}</span>
                        <span @class(['status-badge', 'status-badge-success' => $account['status'] === 'active', 'status-badge-danger' => $account['status'] === 'blocked', 'status-badge-muted' => $account['status'] === 'unknown'])>{{ __(match($account['status']) {'active' => 'Active', 'blocked' => 'Blocked', default => 'Unknown'}) }}</span>
                    </div>
                    <div class="game-account-actions">
                        <details class="ud-menu" data-ud-menu>
                            <summary aria-label="{{ __('Actions') }}">⋯</summary>
                            <div class="ud-menu-items">
                                <a wire:navigate href="{{ route('admin.game-accounts.show', ['login_server_id' => $server->id, 'login' => $account['login']]) }}">{{ __('Details') }}</a>
                                @if(auth('admin')->user()?->hasPermission(\App\Auth\AdminPermission::UsersManage))
                                    @if($account['binding'] === 'unlinked')
                                        <a wire:navigate href="{{ route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => $account['login'], 'operation' => 'link', 'target_user_id' => $targetUser?->id]) }}">{{ __('Link account') }}</a>
                                    @elseif($account['binding'] === 'linked')
                                        <a wire:navigate href="{{ route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => $account['login'], 'operation' => 'transfer', 'target_user_id' => $targetUser?->id]) }}">{{ __('Transfer account') }}</a>
                                        <hr>
                                        <a wire:navigate class="ud-danger" href="{{ route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => $account['login'], 'operation' => 'unlink']) }}">{{ __('Unlink account') }}</a>
                                    @endif
                                @endif
                            </div>
                        </details>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
    @if($after !== null || $next !== null)
        <nav class="simple-pagination" aria-label="{{ __('Pagination') }}">
            @if($after !== null)
                <a wire:navigate class="button button-secondary" href="{{ route('admin.game-accounts.index', ['login_server_id' => $server->id, 'q' => $search, 'binding' => $binding, 'target_user_id' => $targetUser?->id]) }}">{{ __('First page') }}</a>
            @endif
            @if($next !== null)
                <a wire:navigate class="button button-secondary" rel="next" href="{{ route('admin.game-accounts.index', ['login_server_id' => $server->id, 'q' => $search, 'binding' => $binding, 'after' => $next, 'target_user_id' => $targetUser?->id]) }}">{{ __('Next') }} →</a>
            @endif
        </nav>
    @endif
@endif
@endsection
