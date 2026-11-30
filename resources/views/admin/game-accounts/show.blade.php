@extends('admin.layouts.panel')
@section('title', __('Game account :login', ['login' => $login]))
@section('description', __('Game account details from the selected LoginServer.'))
@section('content')
<div class="admin-page-toolbar">
    <a wire:navigate class="button button-secondary" href="{{ route('admin.game-accounts.index', ['login_server_id' => $server->id]) }}">← {{ __('Back to game accounts') }}</a>
</div>
@if($unavailable)
    <div class="notice notice-warning">{{ __('The LoginServer account data is unavailable. Try again later.') }}</div>
@else
    <section class="form-card">
        <h2>{{ __('General information') }}</h2>
        <dl class="user-definition-list">
            <div><dt>{{ __('Game login') }}</dt><dd>{{ $account['login'] }}</dd></div>
            <div><dt>{{ __('LoginServer') }}</dt><dd>{{ $server->name }}</dd></div>
            <div><dt>{{ __('CMS user') }}</dt><dd>
                @if($account['owner'])
                    <a wire:navigate href="{{ route('admin.users.show', $account['owner']) }}">{{ $account['owner']->name }}</a> · {{ $account['owner']->email }}
                @else
                    —
                @endif
            </dd></div>
            <div><dt>{{ __('Link status') }}</dt><dd>{{ __(match($account['binding']) {'linked' => 'Linked to CMS', 'pending' => 'Pending creation', 'failed' => 'Failed creation', 'conflict' => 'Identity requires verification', default => 'Not linked'}) }}</dd></div>
            <div><dt>{{ __('Created on server') }}</dt><dd>{{ $account['created_at'] ?? '—' }}</dd></div>
            <div><dt>{{ __('Last activity') }}</dt><dd>{{ $account['last_active'] ?? '—' }}</dd></div>
            <div><dt>{{ __('Status') }}</dt><dd>{{ __(match($account['status']) {'active' => 'Active', 'blocked' => 'Blocked', default => 'Unknown'}) }}</dd></div>
        </dl>
    </section>
    @forelse($worlds as $world)
        <section class="form-card">
            <div class="admin-card-heading">
                <h2>{{ $world['server']->nameFor() }} — {{ __('Characters') }}</h2>
                @if($world['data'] !== null)
                    <span class="status-badge status-badge-muted">{{ $world['data']['count'] }}</span>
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
                                    <td data-label="{{ __('Character') }}">{{ $character['name'] }}</td>
                                    <td data-label="{{ __('Level') }}">{{ $character['level'] }}</td>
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
@endif
@endsection
