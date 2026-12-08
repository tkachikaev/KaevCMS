@extends('admin.layouts.panel')
@section('title', __('rewards.inventory.title').' — '.$user->name)
@section('description', __('rewards.inventory.description'))
@section('content')
@php
    $oldText = static fn (string $key, string $fallback = '') => is_scalar(old($key)) ? (string) old($key) : $fallback;
@endphp
<div class="admin-page-toolbar">
    <x-admin.button wire:navigate :href="route('admin.users.show', $user)">← {{ __('User details') }}</x-admin.button>
    @if(auth('admin')->user()?->hasPermission(\App\Auth\AdminPermission::AuditView))
        <x-admin.button wire:navigate :href="route('admin.logs.index', ['category' => 'reward'])">{{ __('rewards.inventory.view_history') }}</x-admin.button>
    @endif
</div>
@if($errors->any())
    <div class="notice notice-danger" role="alert">
        @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
    </div>
@endif
<div class="admin-wallet-page">
    <section class="form-card">
        <div class="admin-card-heading"><div><h2>{{ $user->name }}</h2><p>{{ $user->email }} · ID {{ $user->id }}</p></div></div>
        @if($server === null)
            <div class="admin-empty-state">{{ __('rewards.inventory.no_servers') }}</div>
        @else
            <x-admin.filter-bar :action="route('admin.rewards.inventory.show', $user)" class="reward-queue-filters">
                <div>
                    <label for="inventory-server">{{ __('rewards.queue.journal.server') }}</label>
                    <select id="inventory-server" name="server">
                        @foreach($servers as $world)
                            <option value="{{ $world->id }}" @selected($server->id === $world->id)>{{ $world->nameFor() }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="inventory-status">{{ __('Status') }}</label>
                    <select id="inventory-status" name="status">
                        @foreach(['available', 'reserved', 'transferred', 'revoked', 'all'] as $state)
                            <option value="{{ $state }}" @selected($status === $state)>{{ __('rewards.inventory.'.($state === 'revoked' ? 'revoked_status' : $state)) }}</option>
                        @endforeach
                    </select>
                </div>
                <x-admin.button type="submit">{{ __('Apply') }}</x-admin.button>
                @if($canManage)
                    <x-admin.button wire:navigate :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status, 'add' => 1])" variant="primary">+ {{ __('rewards.inventory.add') }}</x-admin.button>
                @endif
            </x-admin.filter-bar>
        @endif
    </section>
    @if($server !== null && $canManage)
        @if($withdraw !== null)
            <section class="form-card">
                <x-admin.card-heading :title="__('rewards.inventory.revoke_title')" :description="__('rewards.inventory.revoke_hint')" />
                <div class="reward-queue-item">
                    <span class="reward-queue-item-icon" aria-hidden="true">
                        @if($withdrawIcon)<img src="{{ $withdrawIcon }}" alt="" width="32" height="32">@else{{ mb_strtoupper(mb_substr($withdraw->displayName($server), 0, 1)) }}@endif
                    </span>
                    <span class="reward-queue-item-copy"><strong>{{ $withdraw->displayName($server) }}</strong><small>ID {{ $withdraw->item_id }} · × {{ format_number($withdraw->amount) }}</small></span>
                </div>
                <form method="POST" action="{{ route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $withdraw->id]) }}" class="settings-form">
                    @csrf
                    <input type="hidden" name="expected_amount" value="{{ $withdraw->amount }}">
                    <div class="settings-grid">
                        <x-admin.field for="inventory-remove-amount" name="amount" :label="__('rewards.inventory.amount')">
                            <input id="inventory-remove-amount" name="amount" type="text" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19" required value="{{ $oldText('amount', (string) $withdraw->amount) }}">
                        </x-admin.field>
                        <x-admin.field for="inventory-remove-reason" name="reason" :label="__('rewards.inventory.reason')">
                            <input id="inventory-remove-reason" name="reason" minlength="3" maxlength="190" required value="{{ $oldText('reason') }}">
                        </x-admin.field>
                    </div>
                    <label class="settings-remove-row"><input type="checkbox" name="confirm" value="1" required><span>{{ __('rewards.inventory.confirm_revoke') }}</span></label>
                    <div class="admin-actions-panel settings-actions">
                        <x-admin.button type="submit" variant="danger">{{ __('rewards.inventory.revoke') }}</x-admin.button>
                        <x-admin.button wire:navigate :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status])">{{ __('Cancel') }}</x-admin.button>
                    </div>
                </form>
            </section>
        @elseif($showGrant)
            <section class="form-card" id="inventory-add">
                <x-admin.card-heading :title="__('rewards.inventory.add')" :description="__('rewards.inventory.search_hint')">
                    <x-slot:actions>
                        <x-admin.button wire:navigate compact :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status])">{{ __('Cancel') }}</x-admin.button>
                    </x-slot:actions>
                </x-admin.card-heading>
                <x-admin.filter-bar :action="route('admin.rewards.inventory.show', $user)" class="reward-queue-filters">
                    <input type="hidden" name="server" value="{{ $server->id }}">
                    <input type="hidden" name="status" value="{{ $status }}">
                    <div>
                        <label for="inventory-item-search">{{ __('rewards.inventory.search') }}</label>
                        <input id="inventory-item-search" name="q" type="search" maxlength="100" value="{{ $search }}" required>
                    </div>
                    <x-admin.button type="submit">{{ __('Search') }}</x-admin.button>
                </x-admin.filter-bar>
                @if($search !== '' && $selectedItem === null)
                    @if($matches === [])
                        <div class="admin-empty-state">{{ __('rewards.inventory.no_matches') }}</div>
                    @else
                        <div class="admin-table-wrap">
                            <table class="admin-table"><tbody>
                                @foreach($matches as $match)
                                    <tr>
                                        <td><div class="reward-queue-item">
                                            <span class="reward-queue-item-icon" aria-hidden="true">
                                                @if($match['icon'])<img src="{{ $match['icon'] }}" width="32" height="32" alt="">@else{{ mb_strtoupper(mb_substr($match['name'], 0, 1)) }}@endif
                                            </span>
                                            <span class="reward-queue-item-copy"><strong>{{ $match['name'] }}</strong><small>ID {{ $match['id'] }}</small></span>
                                        </div></td>
                                        <td><x-admin.button wire:navigate compact :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status, 'item' => $match['id']])">{{ __('rewards.inventory.choose') }}</x-admin.button></td>
                                    </tr>
                                @endforeach
                            </tbody></table>
                        </div>
                    @endif
                @endif
                @if($selectedItem !== null)
                    <div class="reward-queue-item">
                        <span class="reward-queue-item-icon" aria-hidden="true">
                            @if($selectedItem['icon'])<img src="{{ $selectedItem['icon'] }}" width="32" height="32" alt="">@else{{ mb_strtoupper(mb_substr($selectedItem['name'], 0, 1)) }}@endif
                        </span>
                        <span class="reward-queue-item-copy"><strong>{{ $selectedItem['name'] }}</strong><small>ID {{ $selectedItem['id'] }}</small></span>
                    </div>
                    <form method="POST" action="{{ route('admin.rewards.inventory.grant', $user) }}" class="settings-form" data-testid="admin-inventory-grant">
                        @csrf
                        <input type="hidden" name="server" value="{{ $server->id }}">
                        <input type="hidden" name="item_id" value="{{ $selectedItem['id'] }}">
                        <input type="hidden" name="operation_key" value="{{ $oldText('operation_key', $operationKey) }}">
                        <div class="settings-grid">
                            <x-admin.field for="inventory-grant-amount" name="amount" :label="__('rewards.inventory.amount')">
                                <input id="inventory-grant-amount" type="text" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19" name="amount" required value="{{ $oldText('amount', '1') }}">
                            </x-admin.field>
                            <x-admin.field for="inventory-grant-reason" name="reason" :label="__('rewards.inventory.reason')">
                                <input id="inventory-grant-reason" name="reason" minlength="3" maxlength="190" required value="{{ $oldText('reason') }}">
                            </x-admin.field>
                        </div>
                        <label class="settings-remove-row"><input type="checkbox" name="confirm" value="1" required><span>{{ __('rewards.inventory.confirm_grant') }}</span></label>
                        <div class="admin-actions-panel settings-actions">
                            <x-admin.button type="submit" variant="primary">{{ __('rewards.inventory.add') }}</x-admin.button>
                            <x-admin.button wire:navigate :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status])">{{ __('Cancel') }}</x-admin.button>
                        </div>
                    </form>
                @endif
            </section>
        @endif
    @elseif(!$canManage)
        <p class="admin-overview-copy">{{ __('rewards.inventory.readonly') }}</p>
    @endif
    <section class="form-card">
        <x-admin.card-heading :title="__('rewards.inventory.title')" />
        @if($items->isEmpty())
            <div class="admin-empty-state">{{ __('rewards.inventory.empty') }}</div>
        @else
            <div class="admin-table-wrap audit-table-wrap">
                <table class="admin-table admin-wallet-table">
                    <thead><tr>
                        <th>{{ __('rewards.inventory.item') }}</th>
                        <th>{{ __('rewards.inventory.amount') }}</th>
                        <th>{{ __('rewards.inventory.source') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th>{{ __('Date') }}</th>
                        @if($canManage)<th>{{ __('Actions') }}</th>@endif
                    </tr></thead>
                    <tbody>
                        @foreach($items as $item)
                            <tr>
                                <td data-label="{{ __('rewards.inventory.item') }}">
                                    <div class="reward-queue-item">
                                        <span class="reward-queue-item-icon" aria-hidden="true">
                                            @if($icons[$item->id] ?? null)<img src="{{ $icons[$item->id] }}" alt="" width="32" height="32">@else{{ mb_strtoupper(mb_substr($item->displayName($server), 0, 1)) }}@endif
                                        </span>
                                        <span class="reward-queue-item-copy"><strong>{{ $item->displayName($server) }}</strong><small>ID {{ $item->item_id }}</small></span>
                                    </div>
                                </td>
                                <td data-label="{{ __('rewards.inventory.amount') }}"><span><strong class="admin-num">{{ format_number($item->amount) }}</strong>
                                    @if($item->status === 'revoked')<small>{{ __('rewards.inventory.original_amount') }}</small>@endif
                                </span></td>
                                <td data-label="{{ __('rewards.inventory.source') }}">{{ $item->grant->source_label ?: $item->grant->source_type }}</td>
                                <td data-label="{{ __('Status') }}">
                                    <span @class(['status-badge', 'status-badge-success' => $item->status === 'available', 'status-badge-warning' => $item->status === 'reserved', 'status-badge-muted' => ! in_array($item->status, ['available', 'reserved'], true)])>{{ __('rewards.inventory.'.($item->status === 'revoked' ? 'revoked_status' : $item->status)) }}</span>
                                </td>
                                <td data-label="{{ __('Date') }}">{{ $item->created_at?->format('d.m.Y H:i') }}</td>
                                @if($canManage)
                                    <td data-label="{{ __('Actions') }}">
                                        @if($item->status === 'available')
                                            <div class="admin-row-actions">
                                                <x-admin.button wire:navigate compact :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status, 'item' => $item->item_id])" :aria-label="__('rewards.inventory.add').' — '.$item->displayName($server)" :title="__('rewards.inventory.add')">+</x-admin.button>
                                                <x-admin.button wire:navigate compact :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status, 'revoke' => $item->id])" variant="danger">{{ __('rewards.inventory.revoke') }}</x-admin.button>
                                            </div>
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-admin.pagination :paginator="$items" :aria-label="__('Pages')" :pages-label="__('Pages')" :previous-label="__('Back')" :next-label="__('Next')" numbered />
        @endif
    </section>
</div>
@endsection
