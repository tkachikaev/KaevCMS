<section class="setup-card" data-testid="pally-tests">
    <h3 class="setup-card-title">{{ __('module-donations::messages.pally_check_title') }}</h3>
    <p class="admin-field-help">{{ __('module-donations::messages.pally_check_help') }}</p>
    @if(session('pally_check'))<p class="setup-status" role="status">{{ session('pally_check') }}</p>@endif
    @error('pally_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    @error('pally_test')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    <form method="POST" action="{{ route('admin.module-pages.donations.providers.pally.check', ['adminPath' => $adminPath]) }}">
        @csrf
        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.pally_check') }}</button>
    </form>
    <details class="setup-more" @if($pallyTests->isNotEmpty() || $errors->has('pally_test')) open @endif>
        <summary>{{ __('module-donations::messages.pally_test_payment') }}</summary>
        <p class="admin-field-help">{{ __('module-donations::messages.pally_test_help') }}</p>
        @if($webhookIsLocal)
            <p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>
        @elseif($pallyTestInstalled && array_intersect($state['currency_codes'], $driver->supportedCurrencies()) !== [])
            <form method="POST" action="{{ route('admin.module-pages.donations.providers.pally.test.start', ['adminPath' => $adminPath]) }}" class="settings-form" autocomplete="off">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="setup-copy-row">
                    <div class="form-group">
                        <label for="pally-test-currency">{{ __('module-donations::messages.pally_test_currency') }}</label>
                        <select id="pally-test-currency" name="currency" required>
                            @foreach(array_intersect($state['currency_codes'], $driver->supportedCurrencies()) as $currency)
                                <option value="{{ $currency }}">{{ $currency }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="pally-test-amount">{{ __('module-donations::messages.pally_test_amount') }}</label>
                        <input id="pally-test-amount" name="amount" type="number" min="1" max="1000" step="0.01" value="10" required>
                    </div>
                </div>
                <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.pally_test_create') }}</button></div>
            </form>
        @elseif(!$pallyTestInstalled)
            <p class="setup-warning">{{ __('module-donations::messages.pally_test_migration') }}</p>
        @else
            <p class="admin-field-help">{{ __('module-donations::messages.pally_test_select_currency') }}</p>
        @endif
        @foreach($pallyTests as $test)
            <div class="setup-result">
                <strong>#{{ $test->id }}</strong>
                <span class="admin-field-help">{{ \Carbon\CarbonImmutable::parse($test->created_at)->format('Y-m-d H:i') }}</span>
                <p>{{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->amount_minor, 2) }} {{ $test->currency_code ?? 'RUB' }} · API: {{ __('module-donations::messages.pally_test_state_'.$test->api_status) }}</p>
                <p>{{ __('module-donations::messages.pally_invoice_id') }}: {{ $test->invoice_id ?? '—' }}</p>
                <p>{{ __('module-donations::messages.pally_test_webhook') }}: {{ $test->webhook_status ? __('module-donations::messages.pally_test_state_'.$test->webhook_status) : '—' }}</p>
                @if($test->invoice_id === null && $test->api_status !== 'create_rejected')<p class="admin-field-help">{{ __('module-donations::messages.pally_reconcile_help') }}</p>@endif
                @if($test->api_status === 'created' && $test->checkout_url === null)<p class="admin-field-help">{{ __('module-donations::messages.pally_test_link_unavailable') }}</p>@endif
                <div class="setup-copy-row">
                    @if($test->shop_id === $publicMerchantId && $test->api_status === 'created' && is_string($test->checkout_url) && is_string($test->invoice_id) && \KaevCMS\Modules\Donations\Services\PallyInvoiceApi::validCheckoutUrl($test->checkout_url, $test->invoice_id) && \Carbon\CarbonImmutable::parse($test->expires_at)->isFuture())
                        <a class="button button-secondary" href="{{ $test->checkout_url }}" target="_blank" rel="noopener noreferrer">{{ __('module-donations::messages.pally_test_open') }}</a>
                    @endif
                    @if($test->shop_id === $publicMerchantId && $test->invoice_id === null && ($test->api_status === 'create_unknown' || ($test->api_status === 'creating' && \Carbon\CarbonImmutable::parse($test->created_at)->lessThanOrEqualTo(now()->subMinutes(2)))))
                        <form method="POST" action="{{ route('admin.module-pages.donations.providers.pally.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}" class="settings-form">
                            @csrf
                            <div class="form-group">
                                <label for="pally-recover-{{ $test->id }}">{{ __('module-donations::messages.pally_invoice_id') }}</label>
                                <input id="pally-recover-{{ $test->id }}" name="invoice_id" type="text" maxlength="128" autocomplete="off" required>
                            </div>
                            <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.pally_test_recover') }}</button></div>
                        </form>
                    @elseif($test->shop_id === $publicMerchantId && $test->invoice_id !== null)
                    <form method="POST" action="{{ route('admin.module-pages.donations.providers.pally.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}">
                        @csrf
                        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.pally_test_refresh') }}</button>
                    </form>
                    @endif
                </div>
            </div>
        @endforeach
    </details>
</section>
