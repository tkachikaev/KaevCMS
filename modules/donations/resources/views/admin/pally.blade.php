<header class="setup-head">
    <span class="setup-logo"><img src="{{ asset('assets/modules/pally.png') }}" alt="" width="40" height="40"></span>
    <div class="setup-head-copy">
        <h2>{{ $driver->name() }}</h2>
        @php($pallyActive = $state['enabled'] && $diagnostic['state'] === 'local_ok' && \KaevCMS\Modules\Donations\Services\DonationPaymentCheckout::enabled())
        <p class="setup-status" data-status="{{ $pallyActive ? 'live' : 'off' }}" role="status">{{ __('module-donations::messages.provider_status_'.($pallyActive ? 'live' : 'off')) }}</p>
    </div>
</header>
<p class="setup-card-help">{{ __('module-donations::messages.pally_setup_help') }}</p>
<section class="setup-card donations-provider-address">
    <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_notify_title') }}</h3>
    <div class="setup-copy-row">
        <input id="pally-callback-url" type="text" readonly value="{{ $webhookUrl }}" spellcheck="false" aria-label="{{ __('module-donations::messages.provider_notification_address') }}" data-donations-select-copy>
        <button class="button button-secondary" type="button" data-copy-target="#pally-callback-url" data-copied="{{ __('module-donations::messages.provider_copied') }}">{{ __('module-donations::messages.provider_copy') }}</button>
    </div>
    <p class="admin-field-help">{{ __('module-donations::messages.pally_return_help') }}</p>
    <div class="setup-copy-row">
        <input id="pally-return-url" type="text" readonly value="{{ route('payments.pally.return') }}" spellcheck="false" aria-label="{{ __('module-donations::messages.pally_return_help') }}" data-donations-select-copy>
        <button class="button button-secondary" type="button" data-copy-target="#pally-return-url" data-copied="{{ __('module-donations::messages.provider_copied') }}">{{ __('module-donations::messages.provider_copy') }}</button>
    </div>
    @if($webhookIsLocal)<p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>@endif
</section>
@if($errors->has('provider'))<p class="admin-field-error" role="alert">{{ $errors->first('provider') }}</p>@endif
<form method="POST" action="{{ route('admin.module-pages.donations.providers.update', ['adminPath' => $adminPath, 'providerCode' => 'pally']) }}" class="settings-form setup-form" autocomplete="off">
    @csrf @method('PUT')
    <input type="hidden" name="mode" value="live">
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_credentials_title') }}</h3>
        <div class="donations-provider-fields">
            @foreach($fields as $field => $spec)
                <div class="form-group">
                    <label for="pally-{{ $field }}">{{ $spec['label'] }}</label>
                    <input id="pally-{{ $field }}" name="credentials[{{ $field }}]" type="{{ $spec['secret'] ? 'password' : 'text' }}" value="{{ $field === 'shop_id' ? $publicMerchantId : '' }}" maxlength="{{ $field === 'shop_id' ? 128 : 1024 }}" autocomplete="{{ $spec['secret'] ? 'new-password' : 'off' }}" @disabled(request()->attributes->get('admin_read_only'))>
                    @if(in_array($field, $state['configured_fields'], true))
                        <small class="setup-saved">{{ __('module-donations::messages.freekassa_field_saved') }}</small>
                    @endif
                </div>
            @endforeach
        </div>
        <p class="admin-field-help">{{ __('module-donations::messages.pally_signature_help') }}</p>
    </section>
    <section class="setup-card">
        <fieldset class="setup-chips">
            <legend>{{ __('module-donations::messages.provider_checkout_currencies') }}</legend>
            <div class="setup-chip-list">
                @foreach($availableCurrencies as $code)
                    <label class="setup-chip"><input type="checkbox" name="currency_codes[]" value="{{ $code }}" @checked(in_array($code, $state['currency_codes'], true)) @disabled(request()->attributes->get('admin_read_only'))><span>{{ $code }}</span></label>
                @endforeach
            </div>
        </fieldset>
    </section>
    <div class="setup-savebar">
        <x-admin.toggle id="pally-enabled" name="enabled" :label="__('module-donations::messages.pally_enabled')" :checked="$state['enabled']" :disabled="request()->attributes->get('admin_read_only')" />
        @unless(request()->attributes->get('admin_read_only'))<button class="button button-primary" type="submit">{{ __('module-donations::messages.provider_save_settings') }}</button>@endunless
    </div>
</form>
@unless(request()->attributes->get('admin_read_only'))
    <section class="setup-card" data-testid="pally-tests">
        <h3 class="setup-card-title">{{ __('module-donations::messages.pally_check_title') }}</h3>
        <p class="admin-field-help">{{ __('module-donations::messages.pally_check_help') }}</p>
        @if(session('pally_check'))<p class="setup-status" role="status">{{ session('pally_check') }}</p>@endif
        @error('pally_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
        <form method="POST" action="{{ route('admin.module-pages.donations.providers.pally.check', ['adminPath' => $adminPath]) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ __('module-donations::messages.pally_check') }}</button>
        </form>
    </section>
@endunless
