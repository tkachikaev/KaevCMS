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
    <x-admin.filter-bar :action="route('admin.game-accounts.index')">
        @if($targetUser)<input type="hidden" name="target_user_id" value="{{ $targetUser->id }}">@endif
        <x-admin.field for="game-account-server" :label="__('LoginServer')">
            <select id="game-account-server" name="login_server_id">
                @foreach($servers as $option)
                    <option value="{{ $option->id }}" @selected($server?->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </x-admin.field>
        <x-admin.field for="game-account-search" :label="__('Search')">
            <input id="game-account-search" type="search" name="q" value="{{ $search }}" maxlength="255" placeholder="{{ __('Game login prefix') }}">
        </x-admin.field>
        <div class="admin-row-actions">
            <x-admin.button type="submit" variant="primary">{{ __('Apply') }}</x-admin.button>
            @if($search !== '' || $after !== null)
                <x-admin.button wire:navigate :href="route('admin.game-accounts.index', ['login_server_id' => $server?->id, 'target_user_id' => $targetUser?->id])">{{ __('Reset') }}</x-admin.button>
            @endif
        </div>
    </x-admin.filter-bar>
    @if($unavailable)
        <div class="notice notice-warning">{{ __('The LoginServer account data is unavailable. Try again later.') }}</div>
    @elseif($accounts === [])
        <div class="admin-empty-state empty-state"><h2>{{ __('No game accounts found') }}</h2></div>
    @else
        @if(!$countsComplete)
            <div class="notice notice-warning">{{ __('Character counts are unavailable for one or more worlds.') }}</div>
        @endif
        <div class="admin-table-wrap audit-table-wrap">
            <table class="admin-table">
                <thead><tr>
                    <th>{{ __('Game login') }}</th><th>{{ __('CMS user') }}</th><th>{{ __('Link status') }}</th>
                    <th>{{ __('Created on server') }}</th><th>{{ __('Last activity') }}</th><th>{{ __('Characters') }}</th><th>{{ __('Status') }}</th><th>{{ __('Actions') }}</th>
                </tr></thead>
                <tbody>
                    @foreach($accounts as $account)
                        <tr>
                            <td data-label="{{ __('Game login') }}"><strong>{{ $account['login'] }}</strong></td>
                            <td data-label="{{ __('CMS user') }}">
                                @if($account['owner'])
                                    <a wire:navigate href="{{ route('admin.users.show', $account['owner']) }}">{{ $account['owner']->name }}</a>
                                    <small>{{ $account['owner']->email }}</small>
                                @else
                                    —
                                @endif
                            </td>
                            <td data-label="{{ __('Link status') }}"><span @class(['status-badge', 'status-badge-success' => $account['binding'] === 'linked', 'status-badge-muted' => $account['binding'] === 'unlinked', 'status-badge-warning' => !in_array($account['binding'], ['linked', 'unlinked'], true)])>{{ __(match($account['binding']) {'linked' => 'Linked to CMS', 'pending' => 'Pending creation', 'failed' => 'Failed creation', 'conflict' => 'Identity requires verification', default => 'Not linked'}) }}</span></td>
                            <td data-label="{{ __('Created on server') }}">{{ $account['created_at'] ?? '—' }}</td>
                            <td data-label="{{ __('Last activity') }}">{{ $account['last_active'] ?? '—' }}</td>
                            <td data-label="{{ __('Characters') }}">{{ $account['character_count'] ?? '—' }}</td>
                            <td data-label="{{ __('Status') }}"><span @class(['status-badge', 'status-badge-success' => $account['status'] === 'active', 'status-badge-danger' => $account['status'] === 'blocked', 'status-badge-muted' => $account['status'] === 'unknown'])>{{ __(match($account['status']) {'active' => 'Active', 'blocked' => 'Blocked', default => 'Unknown'}) }}</span></td>
                            <td data-label="{{ __('Actions') }}">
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
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if($after !== null || $next !== null)
        <nav class="simple-pagination" aria-label="{{ __('Pagination') }}">
            @if($after !== null)
                <a wire:navigate class="button button-secondary" href="{{ route('admin.game-accounts.index', ['login_server_id' => $server->id, 'q' => $search, 'target_user_id' => $targetUser?->id]) }}">{{ __('First page') }}</a>
            @endif
            @if($next !== null)
                <a wire:navigate class="button button-secondary" rel="next" href="{{ route('admin.game-accounts.index', ['login_server_id' => $server->id, 'q' => $search, 'after' => $next, 'target_user_id' => $targetUser?->id]) }}">{{ __('Next') }} →</a>
            @endif
        </nav>
    @endif
@endif
@endsection
