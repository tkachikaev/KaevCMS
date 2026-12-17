@php($captcha = app(\App\Services\Auth\RegistrationTurnstile::class))
@if ($captcha->enabled() || ($turnstileTest ?? false))
    @php($captchaSettings = $captcha->values())
    @if ($captchaSettings['configured'])
        <div class="registration-turnstile" data-registration-turnstile
             data-sitekey="{{ $captchaSettings['site_key'] }}"
             data-action="{{ $turnstileAction }}"
             data-cdata="{{ $captcha->challengeData((string) session()->token(), $turnstileAction) }}"
             data-language="{{ in_array(app()->getLocale(), ['ru', 'en'], true) ? app()->getLocale() : 'auto' }}"
             data-theme="{{ ($activeTheme['slug'] ?? null) === 'default' ? 'dark' : 'auto' }}"
             data-failed="{{ __('Could not load the security challenge. Please refresh the page.') }}"></div>
        <noscript><p class="auth-info" role="alert">{{ __('Enable JavaScript to complete the security challenge.') }}</p></noscript>
    @else
        <p class="auth-info" role="alert">{{ __('Registration security is temporarily unavailable. Contact the site administrator.') }}</p>
    @endif
    @error('turnstile')<p class="auth-info" role="alert">{{ $message }}</p>@enderror
@endif
