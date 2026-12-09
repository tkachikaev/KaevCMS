<header class="setup-head">
    <span class="setup-logo"><img src="{{ asset('assets/modules/primepayments.png') }}" alt="" width="40" height="40"></span>
    <div class="setup-head-copy">
        <h2>{{ $driver->name() }}</h2>
        <p class="setup-status" data-status="off" role="status">{{ __('module-donations::messages.provider_status_off') }}</p>
    </div>
</header>
<p class="setup-card-help">{{ __('module-donations::messages.primepayments_setup_only') }}</p>
<section class="setup-card donations-provider-address">
    <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_notify_title') }}</h3>
    <div class="setup-copy-row">
        <input id="primepayments-callback-url" type="text" readonly value="{{ $webhookUrl }}" spellcheck="false" aria-label="{{ __('module-donations::messages.provider_notification_address') }}" data-donations-select-copy>
        <button class="button button-secondary" type="button" data-copy-target="#primepayments-callback-url" data-copied="{{ __('module-donations::messages.provider_copied') }}">{{ __('module-donations::messages.provider_copy') }}</button>
    </div>
    @if($webhookIsLocal)<p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>@endif
</section>
@if($errors->has('provider'))<p class="admin-field-error" role="alert">{{ $errors->first('provider') }}</p>@endif
<form method="POST" action="{{ route('admin.module-pages.donations.providers.update', ['adminPath' => $adminPath, 'providerCode' => 'primepayments']) }}" class="settings-form setup-form" autocomplete="off">
    @csrf @method('PUT')
    <input type="hidden" name="mode" value="live">
    <input type="hidden" name="enabled" value="0">
    <input type="hidden" name="currency_codes[]" value="RUB">
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_credentials_title') }}</h3>
        <div class="donations-provider-fields">
            @foreach($fields as $field => $spec)
                <div class="form-group">
                    <label for="primepayments-{{ $field }}">{{ $spec['label'] }}</label>
                    <input id="primepayments-{{ $field }}" name="credentials[{{ $field }}]" type="{{ $spec['secret'] ? 'password' : 'text' }}" value="{{ $field === 'project_id' ? $publicMerchantId : '' }}" maxlength="{{ $field === 'project_id' ? 20 : 1024 }}" autocomplete="{{ $spec['secret'] ? 'new-password' : 'off' }}" @disabled(request()->attributes->get('admin_read_only'))>
                    @if(in_array($field, $state['configured_fields'], true))
                        <small class="setup-saved">{{ __('module-donations::messages.freekassa_field_saved') }}</small>
                    @endif
                </div>
            @endforeach
        </div>
        <p class="admin-field-help">{{ __('module-donations::messages.primepayments_currency_help') }}</p>
    </section>
    @unless(request()->attributes->get('admin_read_only'))
        <div class="setup-savebar"><button class="button button-primary" type="submit">{{ __('module-donations::messages.provider_save_settings') }}</button></div>
    @endunless
</form>
@unless(request()->attributes->get('admin_read_only'))
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.primepayments_check_title') }}</h3>
        <p class="admin-field-help">{{ __('module-donations::messages.primepayments_check_help') }}</p>
        @if(session('primepayments_check'))<p class="setup-status" role="status">{{ session('primepayments_check') }}</p>@endif
        @error('primepayments_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
        <form method="POST" action="{{ route('admin.module-pages.donations.providers.primepayments.check', ['adminPath' => $adminPath]) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ __('module-donations::messages.primepayments_check') }}</button>
        </form>
    </section>
@endunless
