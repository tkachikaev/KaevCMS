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
        <a class="button button-secondary" href="{{ route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server?->id, 'status' => $status, 'history' => 1]) }}#inventory-history">{{ __('rewards.inventory.view_history') }}</a>
    @endif
</div>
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
                        <x-admin.field for="inventory-remove-amount" name="amount" :label="__('rewards.inventory.amount')" :hint="__('rewards.inventory.withdraw_limit', ['amount' => format_number($withdraw->amount)])">
                            <input id="inventory-remove-amount" name="amount" type="text" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19" required value="{{ $oldText('amount') }}">
                        </x-admin.field>
                        <x-admin.field for="inventory-remove-reason" name="reason" :label="__('rewards.inventory.reason')">
                            <input id="inventory-remove-reason" name="reason" maxlength="190" value="{{ $oldText('reason') }}" placeholder="{{ __('rewards.inventory.optional') }}">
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
                <form method="POST" action="{{ route('admin.rewards.inventory.grant', $user) }}" class="inventory-grant-row" data-testid="admin-inventory-grant" data-inventory-grant
                    data-catalogue-url="{{ route('admin.rewards.inventory.catalogue', ['user' => $user, 'server' => $server]) }}"
                    data-no-matches="{{ __('rewards.inventory.no_matches') }}"
                    data-search-error="{{ __('rewards.inventory.search_error') }}"
                    data-select-item="{{ __('rewards.inventory.select_item') }}">
                    @csrf
                    <input type="hidden" name="server" value="{{ $server->id }}">
                    <input type="hidden" name="item_id" value="{{ $selectedItem['id'] ?? '' }}" data-inventory-item>
                    <input type="hidden" name="operation_key" value="{{ $oldText('operation_key', $operationKey) }}">
                    <div class="shop-item-search">
                        <label class="admin-field-label" for="inventory-item-search">{{ __('rewards.inventory.search') }}</label>
                        <div class="shop-item-search-field">
                            <span class="reward-queue-item-icon" data-inventory-icon aria-hidden="true" @if($selectedItem === null) hidden @endif>
                                @if($selectedItem !== null)
                                    @if($selectedItem['icon'])<img src="{{ $selectedItem['icon'] }}" width="32" height="32" alt="">@else{{ mb_strtoupper(mb_substr($selectedItem['name'], 0, 1)) }}@endif
                                @endif
                            </span>
                            <input id="inventory-item-search" type="search" role="combobox" aria-autocomplete="list" aria-controls="inventory-search-results" aria-expanded="false" autocomplete="off" maxlength="220" required
                                value="{{ $selectedItem !== null ? $selectedItem['name'].' · ID '.$selectedItem['id'] : $search }}" placeholder="{{ __('rewards.inventory.search') }}" data-inventory-search>
                        </div>
                        <ul id="inventory-search-results" class="shop-item-search-results" role="listbox" aria-label="{{ __('rewards.inventory.search') }}" hidden data-inventory-results></ul>
                    </div>
                    <x-admin.field for="inventory-grant-amount" name="amount" :label="__('rewards.inventory.amount')">
                        <input id="inventory-grant-amount" type="text" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19" name="amount" required value="{{ $oldText('amount', '1') }}">
                    </x-admin.field>
                    <x-admin.button type="submit" variant="primary" :disabled="$selectedItem === null" data-inventory-submit>{{ __('rewards.inventory.issue') }}</x-admin.button>
                    <x-admin.button wire:navigate :href="route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'status' => $status])">{{ __('Cancel') }}</x-admin.button>
                </form>
            </section>
        @endif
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
    @if($history !== null)
        <section class="form-card" id="inventory-history">
            <x-admin.card-heading :title="__('rewards.inventory.view_history')" />
            @if($history->isEmpty())
                <div class="admin-empty-state">{{ __('rewards.inventory.no_history') }}</div>
            @else
                <div class="admin-table-wrap audit-table-wrap">
                    <table class="admin-table admin-wallet-table">
                        <thead><tr>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('Operation') }}</th>
                            <th>{{ __('rewards.queue.journal.server') }}</th>
                            <th>{{ __('rewards.inventory.item') }}</th>
                            <th>{{ __('rewards.inventory.amount') }}</th>
                            <th>{{ __('rewards.inventory.reason') }}</th>
                            <th>{{ __('Actor') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach($history as $event)
                                @php
                                    $details = $event->details ?? [];
                                    $world = $servers->firstWhere('id', (int) ($details['game_server_id'] ?? 0));
                                    $isGrant = $event->action === 'reward.inventory_admin_granted';
                                @endphp
                                <tr>
                                    <td data-label="{{ __('Date') }}"><a wire:navigate href="{{ route('admin.logs.show', $event) }}">{{ $event->created_at?->format('d.m.Y H:i') }}</a></td>
                                    <td data-label="{{ __('Operation') }}">{{ $event->actionLabel() }}</td>
                                    <td data-label="{{ __('rewards.queue.journal.server') }}">{{ $world?->nameFor() ?? ('ID '.($details['game_server_id'] ?? '—')) }}</td>
                                    <td data-label="{{ __('rewards.inventory.item') }}">ID {{ $details['item_id'] ?? '—' }}</td>
                                    <td data-label="{{ __('rewards.inventory.amount') }}">
                                        <span><strong class="admin-num">{{ $isGrant ? '+' : '−' }}{{ format_number((int) ($isGrant ? ($details['amount'] ?? 0) : ($details['amount_removed'] ?? 0))) }}</strong>
                                            @if(!$isGrant)<small>{{ __('rewards.inventory.remaining', ['amount' => format_number((int) ($details['amount_after'] ?? 0))]) }}</small>@endif
                                        </span>
                                    </td>
                                    <td data-label="{{ __('rewards.inventory.reason') }}">{{ filled($details['reason'] ?? null) ? $details['reason'] : '—' }}</td>
                                    <td data-label="{{ __('Actor') }}">{{ $event->actorLabel() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-admin.pagination :paginator="$history" :aria-label="__('rewards.inventory.view_history')" fragment="inventory-history" numbered />
            @endif
        </section>
    @endif
</div>
@endsection
@push('scripts')
<script src="{{ asset('assets/admin/js/web-inventory.js') }}?v={{ cms_version() }}&amp;ui=compact" defer data-navigate-once></script>
@endpush
