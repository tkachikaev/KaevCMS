<section class="setup-card" data-testid="lava-tests">
    <h3 class="setup-card-title">{{ __('module-donations::messages.lava_test_title') }}</h3>
    <p class="admin-field-help">{{ __('module-donations::messages.lava_check_help') }}</p>
    @if(session('lava_check'))<p class="setup-status" role="status">{{ session('lava_check') }}</p>@endif
    @error('lava_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    @error('lava_test')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    <form method="POST" action="{{ route('admin.module-pages.donations.providers.lava.check', ['adminPath' => $adminPath]) }}">
        @csrf
        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.lava_check') }}</button>
    </form>
    <details class="setup-more" @if($lavaTests->isNotEmpty() || $errors->has('lava_test')) open @endif>
        <summary>{{ __('module-donations::messages.lava_test_payment') }}</summary>
        <p class="admin-field-help">{{ __('module-donations::messages.lava_test_help') }}</p>
        @if($webhookIsLocal)
            <p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>
        @elseif($lavaTestInstalled)
            <form method="POST" action="{{ route('admin.module-pages.donations.providers.lava.test.start', ['adminPath' => $adminPath]) }}" class="settings-form" autocomplete="off">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="form-group">
                    <label for="lava-test-amount">{{ __('module-donations::messages.lava_test_amount') }}</label>
                    <input id="lava-test-amount" name="amount" type="number" min="1" max="1000" step="0.01" value="10" required>
                </div>
                <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.lava_test_create') }}</button></div>
            </form>
        @else
            <p class="setup-warning">{{ __('module-donations::messages.lava_test_migration') }}</p>
        @endif
        @foreach($lavaTests as $test)
            <div class="setup-result">
                <strong>{{ \Illuminate\Support\Str::after($test->reference, 'lava-test-') }}</strong>
                <p>{{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->amount_minor, 2) }} RUB · API: {{ __('module-donations::messages.lava_test_state_'.$test->api_status) }}</p>
                <p>{{ __('module-donations::messages.lava_test_webhook') }}: {{ $test->webhook_status ? __('module-donations::messages.lava_test_state_'.$test->webhook_status) : '—' }}</p>
                <div class="setup-copy-row">
                    @if($test->shop_id === strtolower($publicMerchantId) && $test->api_status === 'created' && is_string($test->checkout_url) && is_string($test->invoice_id) && \KaevCMS\Modules\Donations\Services\LavaInvoiceApi::validCheckoutUrl($test->checkout_url, $test->invoice_id) && \Carbon\CarbonImmutable::parse($test->expires_at)->isFuture())
                        <a class="button button-secondary" href="{{ $test->checkout_url }}" target="_blank" rel="noopener noreferrer">{{ __('module-donations::messages.lava_test_open') }}</a>
                    @endif
                    <form method="POST" action="{{ route('admin.module-pages.donations.providers.lava.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}">
                        @csrf
                        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.lava_test_refresh') }}</button>
                    </form>
                </div>
            </div>
        @endforeach
    </details>
</section>
