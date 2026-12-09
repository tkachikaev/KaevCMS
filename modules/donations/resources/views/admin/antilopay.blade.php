<header class="setup-head">
    <span class="setup-logo" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M7 15h4"/></svg></span>
    <div class="setup-head-copy">
        <h2>{{ $driver->name() }}</h2>
        @php($antilopayActive = $state['enabled'] && $diagnostic['state'] === 'local_ok' && \KaevCMS\Modules\Donations\Services\DonationPaymentCheckout::enabled())
        <p class="setup-status" data-status="{{ $antilopayActive ? 'live' : 'off' }}" role="status">{{ __('module-donations::messages.provider_status_'.($antilopayActive ? 'live' : 'off')) }}</p>
    </div>
</header>
<p class="setup-card-help">{{ __('module-donations::messages.antilopay_setup_help') }}</p>
<section class="setup-card donations-provider-address">
    <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_notify_title') }}</h3>
    <div class="setup-copy-row">
        <input id="antilopay-callback-url" type="text" readonly value="{{ $webhookUrl }}" spellcheck="false" aria-label="{{ __('module-donations::messages.provider_notification_address') }}" data-donations-select-copy>
        <button class="button button-secondary" type="button" data-copy-target="#antilopay-callback-url" data-copied="{{ __('module-donations::messages.provider_copied') }}">{{ __('module-donations::messages.provider_copy') }}</button>
    </div>
    <p class="admin-field-help">{{ __('module-donations::messages.antilopay_notify_help') }}</p>
    @if($webhookIsLocal)<p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>@endif
</section>
@if($errors->has('provider'))<p class="admin-field-error" role="alert">{{ $errors->first('provider') }}</p>@endif
<form method="POST" action="{{ route('admin.module-pages.donations.providers.update', ['adminPath' => $adminPath, 'providerCode' => 'antilopay']) }}" class="settings-form setup-form" autocomplete="off">
    @csrf @method('PUT')
    <input type="hidden" name="mode" value="live">
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_credentials_title') }}</h3>
        <div class="donations-provider-fields">
            @foreach($fields as $field => $spec)
                @if(!in_array($field, ['secret_key', 'callback_key'], true))
                    <div class="form-group">
                        <label for="antilopay-{{ $field }}">{{ $spec['label'] }}</label>
                        <input id="antilopay-{{ $field }}" name="credentials[{{ $field }}]" type="{{ $spec['secret'] ? 'password' : 'text' }}" value="{{ $field === 'project_id' ? $publicMerchantId : '' }}" maxlength="128" autocomplete="{{ $spec['secret'] ? 'new-password' : 'off' }}" spellcheck="false" @disabled(request()->attributes->get('admin_read_only'))>
                        @if(in_array($field, $state['configured_fields'], true))
                            <small class="setup-saved">{{ __('module-donations::messages.freekassa_field_saved') }}</small>
                        @endif
                    </div>
                @endif
            @endforeach
        </div>
        @foreach(['secret_key', 'callback_key'] as $field)
            <div class="form-group">
                <label for="antilopay-{{ $field }}">{{ $fields[$field]['label'] }}</label>
                <textarea id="antilopay-{{ $field }}" name="credentials[{{ $field }}]" rows="4" maxlength="{{ \KaevCMS\Modules\Donations\Services\AntilopayKeys::MAX_KEY_BYTES }}" autocomplete="off" spellcheck="false" autocapitalize="off" @disabled(request()->attributes->get('admin_read_only'))></textarea>
                @if(in_array($field, $state['configured_fields'], true))
                    <small class="setup-saved">{{ __('module-donations::messages.freekassa_field_saved') }}</small>
                @endif
            </div>
        @endforeach
        <p class="admin-field-help">{{ __('module-donations::messages.antilopay_key_help') }}</p>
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
        <x-admin.toggle id="antilopay-enabled" name="enabled" :label="__('module-donations::messages.antilopay_enabled')" :checked="$state['enabled']" :disabled="request()->attributes->get('admin_read_only')" />
        @unless(request()->attributes->get('admin_read_only'))<button class="button button-primary" type="submit">{{ __('module-donations::messages.provider_save_settings') }}</button>@endunless
    </div>
</form>
@unless(request()->attributes->get('admin_read_only'))
    <section class="setup-card" data-testid="antilopay-tests">
        <h3 class="setup-card-title">{{ __('module-donations::messages.antilopay_check_title') }}</h3>
        <p class="admin-field-help">{{ __('module-donations::messages.antilopay_check_help') }}</p>
        @if(session('antilopay_check'))<p class="setup-status" role="status">{{ session('antilopay_check') }}</p>@endif
        @error('antilopay_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
        <form method="POST" action="{{ route('admin.module-pages.donations.providers.antilopay.check', ['adminPath' => $adminPath]) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ __('module-donations::messages.antilopay_check') }}</button>
        </form>
    </section>
@endunless
