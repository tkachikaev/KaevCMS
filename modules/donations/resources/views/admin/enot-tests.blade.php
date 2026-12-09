<section class="setup-card" data-testid="enot-tests">
    <h3 class="setup-card-title">{{ __('module-donations::messages.enot_test_title') }}</h3>
    <p class="admin-field-help">{{ __('module-donations::messages.enot_check_help') }}</p>
    @if(session('enot_check'))<p class="setup-status" role="status">{{ session('enot_check') }}</p>@endif
    @error('enot_test')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    <form method="POST" action="{{ route('admin.module-pages.donations.providers.enot.check', ['adminPath' => $adminPath]) }}">
        @csrf
        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.enot_check') }}</button>
    </form>
    <details class="setup-more" @if($enotTests->isNotEmpty() || $errors->has('enot_test')) open @endif>
        <summary>{{ __('module-donations::messages.enot_test_payment') }}</summary>
        <p class="admin-field-help">{{ __('module-donations::messages.enot_test_help') }}</p>
        @if($webhookIsLocal)
            <p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>
        @elseif($enotTestInstalled)
            <form method="POST" action="{{ route('admin.module-pages.donations.providers.enot.test.start', ['adminPath' => $adminPath]) }}" class="settings-form" autocomplete="off">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="form-group">
                    <label for="enot-test-amount">{{ __('module-donations::messages.enot_test_amount') }}</label>
                    <input id="enot-test-amount" name="amount" type="number" min="1" max="1000" step="0.01" value="10" required>
                </div>
                <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.enot_test_create') }}</button></div>
            </form>
        @else
            <p class="setup-warning">{{ __('module-donations::messages.enot_test_migration') }}</p>
        @endif
        @foreach($enotTests as $test)
            <div class="setup-result">
                <strong>{{ \Illuminate\Support\Str::after($test->reference, 'enot-test-') }}</strong>
                <p>{{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->amount_minor, 2) }} RUB · API: {{ __('module-donations::messages.enot_test_state_'.$test->api_status) }}</p>
                <p>{{ __('module-donations::messages.enot_test_webhook') }}: {{ $test->webhook_status ? __('module-donations::messages.enot_test_state_'.$test->webhook_status) : '—' }}</p>
                <div class="setup-copy-row">
                    @if($test->shop_id === strtolower($publicMerchantId) && $test->api_status === 'created' && is_string($test->checkout_url) && \KaevCMS\Modules\Donations\Services\EnotInvoiceApi::validCheckoutUrl($test->checkout_url) && \Carbon\CarbonImmutable::parse($test->expires_at)->isFuture())
                        <a class="button button-secondary" href="{{ $test->checkout_url }}" target="_blank" rel="noopener noreferrer">{{ __('module-donations::messages.enot_test_open') }}</a>
                    @endif
                    <form method="POST" action="{{ route('admin.module-pages.donations.providers.enot.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}">
                        @csrf
                        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.enot_test_refresh') }}</button>
                    </form>
                </div>
            </div>
        @endforeach
    </details>
</section>
