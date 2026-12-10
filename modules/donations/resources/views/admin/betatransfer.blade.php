<header class="setup-head">
    <span class="setup-logo" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M7 15h4"/></svg></span>
    <div class="setup-head-copy">
        <h2>{{ $driver->name() }}</h2>
        @php($betaTransferActive = $state['enabled'] && $diagnostic['state'] === 'local_ok' && \KaevCMS\Modules\Donations\Services\DonationPaymentCheckout::enabled())
        <p class="setup-status" data-status="{{ $betaTransferActive ? 'live' : 'off' }}" role="status">{{ __('module-donations::messages.provider_status_'.($betaTransferActive ? 'live' : 'off')) }}</p>
    </div>
</header>
<p class="setup-card-help">{{ __('module-donations::messages.betatransfer_setup_help') }}</p>
<section class="setup-card donations-provider-address">
    <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_notify_title') }}</h3>
    <div class="setup-copy-row">
        <input id="betatransfer-callback-url" type="text" readonly value="{{ $webhookUrl }}" spellcheck="false" aria-label="{{ __('module-donations::messages.provider_notification_address') }}" data-donations-select-copy>
        <button class="button button-secondary" type="button" data-copy-target="#betatransfer-callback-url" data-copied="{{ __('module-donations::messages.provider_copied') }}">{{ __('module-donations::messages.provider_copy') }}</button>
    </div>
    <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_notify_help') }}</p>
    @if($webhookIsLocal)<p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>@endif
</section>
@if($errors->has('provider'))<p class="admin-field-error" role="alert">{{ $errors->first('provider') }}</p>@endif
<form method="POST" action="{{ route('admin.module-pages.donations.providers.update', ['adminPath' => $adminPath, 'providerCode' => 'betatransfer']) }}" class="settings-form setup-form" autocomplete="off">
    @csrf @method('PUT')
    <input type="hidden" name="mode" value="live">
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_credentials_title') }}</h3>
        <div class="donations-provider-fields">
            @foreach($fields as $field => $spec)
                <div class="form-group">
                    <label for="betatransfer-{{ $field }}">{{ $spec['label'] }}</label>
                    <input id="betatransfer-{{ $field }}" name="credentials[{{ $field }}]" type="password" value="" maxlength="512" autocomplete="new-password" spellcheck="false" autocapitalize="off" @disabled(request()->attributes->get('admin_read_only'))>
                    @if(in_array($field, $state['configured_fields'], true))
                        <small class="setup-saved">{{ __('module-donations::messages.freekassa_field_saved') }}</small>
                    @endif
                </div>
            @endforeach
        </div>
    </section>
    <section class="setup-card">
        <fieldset class="setup-chips">
            <legend>{{ __('module-donations::messages.provider_checkout_currencies') }}</legend>
            <div class="setup-chip-list">
                @foreach($availableCurrencies as $code)
                    <label class="setup-chip"><input type="checkbox" name="currency_codes[]" value="{{ $code }}" @checked(in_array($code, $state['currency_codes'], true)) @disabled(request()->attributes->get('admin_read_only'))><span>{{ $code }}</span></label>
                @endforeach
            </div>
            <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_currency_help') }}</p>
            @if(session()->has('betatransfer_order_currencies'))
                @php($reportedCurrencies = session('betatransfer_order_currencies'))
                <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_currency_available') }}: {{ implode(', ', $reportedCurrencies) ?: '—' }}</p>
                @if(array_diff($state['currency_codes'], $reportedCurrencies) !== [])
                    <p class="setup-warning">{{ __('module-donations::messages.betatransfer_currency_unconfirmed') }}: {{ implode(', ', array_diff($state['currency_codes'], $reportedCurrencies)) }}</p>
                @endif
            @elseif(session('betatransfer_currency_check_failed'))
                <p class="setup-warning">{{ __('module-donations::messages.betatransfer_currency_check_failed') }}</p>
            @endif
        </fieldset>
    </section>
    <div class="setup-savebar">
        <x-admin.toggle id="betatransfer-enabled" name="enabled" :label="__('module-donations::messages.betatransfer_enabled')" :checked="$state['enabled']" :disabled="request()->attributes->get('admin_read_only')" />
        @unless(request()->attributes->get('admin_read_only'))<button class="button button-primary" type="submit">{{ __('module-donations::messages.provider_save_settings') }}</button>@endunless
    </div>
</form>
@unless(request()->attributes->get('admin_read_only'))
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.betatransfer_check_title') }}</h3>
        <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_check_help') }}</p>
        @if(session('betatransfer_check'))<p class="setup-status" role="status">{{ session('betatransfer_check') }}</p>@endif
        @error('betatransfer_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
        @error('betatransfer_test')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
        <form method="POST" action="{{ route('admin.module-pages.donations.providers.betatransfer.check', ['adminPath' => $adminPath]) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ __('module-donations::messages.betatransfer_check') }}</button>
        </form>
        @include('module-donations::admin.betatransfer-tests')
    </section>
@endunless
