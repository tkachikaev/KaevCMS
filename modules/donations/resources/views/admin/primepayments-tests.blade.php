<section class="setup-card" data-testid="primepayments-tests">
    <h3 class="setup-card-title">{{ __('module-donations::messages.primepayments_check_title') }}</h3>
    <p class="admin-field-help">{{ __('module-donations::messages.primepayments_check_help') }}</p>
    @if(session('primepayments_check'))<p class="setup-status" role="status">{{ session('primepayments_check') }}</p>@endif
    @error('primepayments_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    @error('primepayments_test')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    <form method="POST" action="{{ route('admin.module-pages.donations.providers.primepayments.check', ['adminPath' => $adminPath]) }}">
        @csrf
        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.primepayments_check') }}</button>
    </form>
    <details class="setup-more" @if($primepaymentsTests->isNotEmpty() || $errors->has('primepayments_test')) open @endif>
        <summary>{{ __('module-donations::messages.primepayments_test_payment') }}</summary>
        <p class="admin-field-help">{{ __('module-donations::messages.primepayments_test_help') }}</p>
        @if($webhookIsLocal)
            <p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>
        @elseif($primepaymentsTestInstalled && $state['currency_codes'] !== [])
            <form method="POST" action="{{ route('admin.module-pages.donations.providers.primepayments.test.start', ['adminPath' => $adminPath]) }}" class="settings-form" autocomplete="off">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="setup-copy-row">
                    <div class="form-group">
                        <label for="primepayments-test-currency">{{ __('module-donations::messages.primepayments_test_currency') }}</label>
                        <select id="primepayments-test-currency" name="currency" required>
                            @foreach($state['currency_codes'] as $currency)
                                @if(in_array($currency, $driver->supportedCurrencies(), true))<option value="{{ $currency }}">{{ $currency }}</option>@endif
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                    <label for="primepayments-test-amount">{{ __('module-donations::messages.primepayments_test_amount') }}</label>
                    <input id="primepayments-test-amount" name="amount" type="number" min="1" max="1000" step="0.01" value="10" required>
                    </div>
                </div>
                <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.primepayments_test_create') }}</button></div>
            </form>
        @elseif(!$primepaymentsTestInstalled)
            <p class="setup-warning">{{ __('module-donations::messages.primepayments_test_migration') }}</p>
        @else
            <p class="admin-field-help">{{ __('module-donations::messages.primepayments_test_select_currency') }}</p>
        @endif
        @foreach($primepaymentsTests as $test)
            <div class="setup-result">
                <strong>{{ \Illuminate\Support\Str::after($test->reference, 'primepayments-test-') }}</strong>
                <p>{{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->amount_minor, 2) }} {{ $test->currency_code ?? 'RUB' }} · API: {{ __('module-donations::messages.primepayments_test_state_'.$test->api_status) }}</p>
                <p>{{ __('module-donations::messages.primepayments_invoice_id') }}: {{ $test->provider_order_id ?? '—' }}</p>
                <p>{{ __('module-donations::messages.primepayments_test_webhook') }}: {{ $test->webhook_status ? __('module-donations::messages.primepayments_test_state_'.$test->webhook_status) : '—' }}</p>
                @if($test->provider_order_id === null && $test->api_status !== 'create_rejected')<p class="admin-field-help">{{ __('module-donations::messages.primepayments_reconcile_help') }}</p>@endif
                @if($test->api_status === 'created' && $test->checkout_url === null)<p class="admin-field-help">{{ __('module-donations::messages.primepayments_test_link_unavailable') }}</p>@endif
                <div class="setup-copy-row">
                    @if($test->project_id === $publicMerchantId && $test->api_status === 'created' && is_string($test->checkout_url) && is_string($test->provider_order_id) && \KaevCMS\Modules\Donations\Services\PrimePaymentsInvoiceApi::validCheckoutUrl($test->checkout_url) && \Carbon\CarbonImmutable::parse($test->expires_at)->isFuture())
                        <a class="button button-secondary" href="{{ $test->checkout_url }}" target="_blank" rel="noopener noreferrer">{{ __('module-donations::messages.primepayments_test_open') }}</a>
                    @endif
                    @if($test->project_id === $publicMerchantId && $test->provider_order_id === null && in_array($test->api_status, ['create_unknown', 'creating'], true))
                        <form method="POST" action="{{ route('admin.module-pages.donations.providers.primepayments.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}" class="settings-form">
                            @csrf
                            <div class="form-group">
                                <label for="primepayments-recover-{{ $test->id }}">{{ __('module-donations::messages.primepayments_invoice_id') }}</label>
                                <input id="primepayments-recover-{{ $test->id }}" name="provider_order_id" type="text" inputmode="numeric" maxlength="20" autocomplete="off" required>
                            </div>
                            <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.primepayments_test_recover') }}</button></div>
                        </form>
                    @elseif($test->project_id === $publicMerchantId && $test->provider_order_id !== null)
                    <form method="POST" action="{{ route('admin.module-pages.donations.providers.primepayments.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}">
                        @csrf
                        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.primepayments_test_refresh') }}</button>
                    </form>
                    @endif
                </div>
            </div>
        @endforeach
    </details>
</section>
