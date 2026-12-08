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
    <x-admin.card>
        <x-admin.card-heading :title="__('module-donations::messages.bonuses_title')" :description="__('module-donations::messages.bonuses_help')" />
        @if(config('donation-payments.bonus_quotes_enabled') !== true)
            <p class="admin-field-help">{{ __('module-donations::messages.bonuses_setup_only') }}</p>
        @endif
        <x-admin.toggle id="donations-bonuses-enabled" name="enabled" :label="__('module-donations::messages.bonuses_enabled')" :checked="(bool) old('enabled', $state['enabled'])" :disabled="$readOnly" />
        <p class="admin-field-help">{{ __('module-donations::messages.bonuses_currency_help') }}</p>
        @foreach($errors->all() as $error)<p class="admin-field-error" role="alert">{{ $error }}</p>@endforeach
        <div data-donation-bonus-list>
            @foreach($rows as $index => $row)
                @include('module-donations::admin.bonus-row')
            @endforeach
        </div>
        <div class="admin-empty-state" data-donation-bonus-empty @if($rows !== []) hidden @endif>{{ __('module-donations::messages.bonus_empty') }}</div>
        @unless($readOnly)
            <x-admin.button type="button" data-donation-bonus-add>{{ __('module-donations::messages.bonus_add') }}</x-admin.button>
            <template data-donation-bonus-template>
                @include('module-donations::admin.bonus-row', ['index' => '__INDEX__', 'row' => []])
            </template>
        @endunless
    </x-admin.card>
    @unless($readOnly)
        <input type="hidden" name="rule_count" value="{{ count($rows) }}">
        <div class="donations-save-bar">
            <x-admin.button type="submit" variant="primary">{{ __('module-donations::messages.save_all') }}</x-admin.button>
        </div>
    @endunless
</form>
@endsection
@push('scripts')
<script src="{{ asset('assets/modules/donations-admin.js') }}?v={{ cms_version() }}" defer data-navigate-once></script>
@endpush
