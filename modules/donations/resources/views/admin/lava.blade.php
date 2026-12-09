<header class="setup-head">
    <div class="setup-head-copy">
        <h2>{{ $driver->name() }}</h2>
        <p class="setup-status" data-status="off" role="status">{{ __('module-donations::messages.provider_status_off') }}</p>
    </div>
</header>
<p class="setup-card-help">{{ __('module-donations::messages.lava_setup_only') }}</p>
@if($errors->has('provider'))<p class="admin-field-error" role="alert">{{ $errors->first('provider') }}</p>@endif
<form method="POST" action="{{ route('admin.module-pages.donations.providers.update', ['adminPath' => $adminPath, 'providerCode' => 'lava']) }}" class="settings-form setup-form" autocomplete="off">
    @csrf @method('PUT')
    <input type="hidden" name="mode" value="live">
    <input type="hidden" name="enabled" value="0">
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.provider_card_credentials_title') }}</h3>
        <div class="donations-provider-fields">
            @foreach($fields as $field => $spec)
                <div class="form-group">
                    <label for="lava-{{ $field }}">{{ $spec['label'] }}</label>
                    <input id="lava-{{ $field }}" name="credentials[{{ $field }}]" type="{{ $spec['secret'] ? 'password' : 'text' }}" value="{{ $field === 'shop_id' ? $publicMerchantId : '' }}" maxlength="{{ $field === 'shop_id' ? 36 : 1024 }}" autocomplete="{{ $spec['secret'] ? 'new-password' : 'off' }}" @disabled(request()->attributes->get('admin_read_only'))>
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
        </fieldset>
    </section>
    @unless(request()->attributes->get('admin_read_only'))
        <div class="setup-savebar">
            <button class="button button-primary" type="submit">{{ __('module-donations::messages.provider_save_settings') }}</button>
        </div>
    @endunless
</form>
@unless(request()->attributes->get('admin_read_only'))
    <section class="setup-card">
        <h3 class="setup-card-title">{{ __('module-donations::messages.lava_check') }}</h3>
        <p class="admin-field-help">{{ __('module-donations::messages.lava_check_help') }}</p>
        @if(session('lava_check'))<p class="setup-status" role="status">{{ session('lava_check') }}</p>@endif
        @error('lava_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
        <form method="POST" action="{{ route('admin.module-pages.donations.providers.lava.check', ['adminPath' => $adminPath]) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ __('module-donations::messages.lava_check') }}</button>
        </form>
    </section>
@endunless
