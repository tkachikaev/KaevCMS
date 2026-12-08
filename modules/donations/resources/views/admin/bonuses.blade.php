@extends('admin.layouts.panel')
@section('title', __('module-donations::messages.admin_title'))
@section('docs', 'donations')
@section('content')
@php
    $readOnly = (bool) request()->attributes->get('admin_read_only');
    $pending = old('rules');
    if (! $readOnly && old('rule_count') !== null && is_array($pending ?? [])) {
        $rows = array_filter(array_slice($pending ?? [], 0, $maxRules, true), static fn ($row, $key) => is_array($row) && ctype_digit((string) $key), ARRAY_FILTER_USE_BOTH);
    }
    $snapshot = old('snapshot', $state['snapshot']);
@endphp
@include('module-donations::admin.navigation')
<form method="POST" action="{{ route('admin.module-pages.donations.bonuses.save', ['adminPath' => $adminPath]) }}" data-donation-bonuses data-max-rules="{{ $maxRules }}">
    @csrf @method('PUT')
    <input type="hidden" name="snapshot" value="{{ is_string($snapshot) ? $snapshot : '' }}">
    <div class="donations-layout">
        <x-admin.card>
            <x-admin.card-heading :title="__('module-donations::messages.bonuses_title')" :description="__('module-donations::messages.bonuses_help')">
                @unless($readOnly)
                    <x-slot:actions>
                        <x-admin.button type="button" compact data-donation-bonus-add>{{ __('module-donations::messages.bonus_add') }}</x-admin.button>
                    </x-slot:actions>
                @endunless
            </x-admin.card-heading>
            @if(config('donation-payments.bonus_quotes_enabled') !== true)
                <p class="admin-field-help">{{ __('module-donations::messages.bonuses_setup_only') }}</p>
            @endif
            @foreach($errors->all() as $error)<p class="admin-field-error" role="alert">{{ $error }}</p>@endforeach
            <div class="donations-bonus-list">
                <div class="donations-bonus-head" data-donation-bonus-head @if($rows === []) hidden @endif aria-hidden="true">
                    <span>{{ __('module-donations::messages.currency') }}</span>
                    <span>{{ __('module-donations::messages.bonus_threshold') }}</span>
                    <span>{{ __('module-donations::messages.bonus_percent') }}</span>
                </div>
                <div data-donation-bonus-list>
                    @foreach($rows as $index => $row)
                        @include('module-donations::admin.bonus-row')
                    @endforeach
                </div>
                <div class="admin-empty-state" data-donation-bonus-empty @if($rows !== []) hidden @endif>{{ __('module-donations::messages.bonus_empty') }}</div>
            </div>
            @unless($readOnly)
                <template data-donation-bonus-template>
                    @include('module-donations::admin.bonus-row', ['index' => '__INDEX__', 'row' => []])
                </template>
            @endunless
        </x-admin.card>
        <aside class="donations-side">
            <x-admin.card>
                <x-admin.card-heading :title="__('module-donations::messages.general_settings')" />
                <x-admin.toggle id="donations-bonuses-enabled" name="enabled" :label="__('module-donations::messages.bonuses_enabled')" :hint="__('module-donations::messages.bonuses_currency_help')" :checked="(bool) old('enabled', $state['enabled'])" :disabled="$readOnly" />
            </x-admin.card>
        </aside>
    </div>
    @unless($readOnly)
        <input type="hidden" name="rule_count" value="{{ count($rows) }}">
        <div class="donations-save-bar">
            <p data-donations-save-status data-dirty="{{ __('module-donations::messages.unsaved_changes') }}" role="status" hidden></p>
            <x-admin.button type="submit" variant="primary">{{ __('module-donations::messages.save_all') }}</x-admin.button>
        </div>
    @endunless
</form>
@endsection
@push('scripts')
<script src="{{ asset('assets/modules/donations-admin.js') }}?v={{ cms_version() }}&amp;ui=bonus-list" defer data-navigate-once></script>
@endpush
