<details class="setup-more" data-testid="betatransfer-tests" @if($betaTransferTests->isNotEmpty() || $errors->has('betatransfer_test')) open @endif>
    <summary>{{ __('module-donations::messages.betatransfer_test_payment') }}</summary>
    <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_test_help') }}</p>
    @if($webhookIsLocal)
        <p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>
    @elseif(!$betaTransferTestInstalled)
        <p class="setup-warning">{{ __('module-donations::messages.betatransfer_test_migration') }}</p>
    @elseif($betaTransferTestCurrencies === [] || $betaTransferMerchantHash === null)
        <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_test_configure') }}</p>
    @else
        <form method="POST" action="{{ route('admin.module-pages.donations.providers.betatransfer.test.start', ['adminPath' => $adminPath]) }}" class="settings-form" autocomplete="off">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="setup-copy-row">
                <div class="form-group">
                    <label for="betatransfer-test-currency">{{ __('module-donations::messages.betatransfer_test_currency') }}</label>
                    <select id="betatransfer-test-currency" name="currency" required>
                        @foreach($betaTransferTestCurrencies as $currency)
                            <option value="{{ $currency }}">{{ $currency }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="betatransfer-test-amount">{{ __('module-donations::messages.betatransfer_test_amount') }}</label>
                    <input id="betatransfer-test-amount" name="amount" type="number" min="0.001" max="1000" step="any" value="10" required>
                </div>
            </div>
            <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.betatransfer_test_create') }}</button></div>
        </form>
    @endif
    @foreach($betaTransferTests as $test)
        <div class="setup-result">
            <strong>#{{ $test->id }}</strong>
            <span class="admin-field-help">{{ \Carbon\CarbonImmutable::parse($test->created_at)->format('d.m.Y H:i') }}</span>
            <p>{{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->amount_minor, (int) $test->currency_exponent) }} {{ $test->currency_code }} · API: {{ __('module-donations::messages.betatransfer_test_state_'.$test->api_status) }}</p>
            <p>{{ __('module-donations::messages.betatransfer_invoice_id') }}: {{ $test->payment_id ?? '—' }} · {{ __('module-donations::messages.betatransfer_test_webhook') }}: {{ $test->webhook_status ? __('module-donations::messages.betatransfer_test_state_'.$test->webhook_status) : '—' }}</p>
            @if($test->reported_amount_minor !== null || $test->reported_paid_minor !== null)
                <p class="admin-field-help">
                    @if($test->reported_amount_minor !== null){{ __('module-donations::messages.betatransfer_reported_amount') }}: {{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->reported_amount_minor, (int) $test->currency_exponent) }} {{ $test->currency_code }}@endif
                    @if($test->reported_paid_minor !== null) · {{ __('module-donations::messages.betatransfer_reported_paid') }}: {{ app(\KaevCMS\Modules\Donations\Services\DonationMoney::class)->format((int) $test->reported_paid_minor, (int) $test->currency_exponent) }} {{ $test->currency_code }}@endif
                </p>
            @endif
            @if($test->payment_id === null)
                <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_test_reference') }}: {{ $test->reference }}</p>
                <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_reconcile_help') }}</p>
            @elseif($test->api_status === 'created_unverified' && $test->checkout_url === null)
                <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_test_link_unavailable') }}</p>
            @endif
            @if($test->api_status === 'review')
                <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_review_help') }}</p>
            @endif
            @if(in_array($test->api_status, ['created', 'created_unverified'], true) && \Carbon\CarbonImmutable::parse($test->expires_at)->isPast())
                <p class="admin-field-help">{{ __('module-donations::messages.betatransfer_test_window_expired') }}</p>
            @endif
            <div class="setup-copy-row">
                @if($test->merchant_key_hash === $betaTransferMerchantHash && $test->api_status === 'created' && \KaevCMS\Modules\Donations\Services\BetaTransferInvoiceApi::validCheckoutUrl($test->checkout_url) && \Carbon\CarbonImmutable::parse($test->expires_at)->isFuture())
                    <a class="button button-secondary" href="{{ $test->checkout_url }}" target="_blank" rel="noopener noreferrer">{{ __('module-donations::messages.betatransfer_test_open') }}</a>
                @endif
                @if($test->merchant_key_hash === $betaTransferMerchantHash && ($test->api_status !== 'creating' || \Carbon\CarbonImmutable::parse($test->created_at)->lessThanOrEqualTo(now()->subMinutes(2))))
                    <form method="POST" action="{{ route('admin.module-pages.donations.providers.betatransfer.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}">
                        @csrf
                        <input type="hidden" name="test_page" value="{{ $betaTransferTestPage }}">
                        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.betatransfer_recovery_start') }}</button>
                    </form>
                @endif
            </div>
        </div>
    @endforeach
    @if($betaTransferTestPages > 1)
        <div class="setup-copy-row">
            @if($betaTransferTestPage > 1)
                <a class="button button-secondary" href="{{ route('admin.module-pages.donations.providers.show', ['adminPath' => $adminPath, 'providerCode' => 'betatransfer', 'test_page' => $betaTransferTestPage - 1]) }}">{{ __('module-donations::messages.betatransfer_tests_previous') }}</a>
            @endif
            <span class="admin-field-help">{{ __('module-donations::messages.betatransfer_tests_page', ['page' => $betaTransferTestPage, 'pages' => $betaTransferTestPages]) }}</span>
            @if($betaTransferTestPage < $betaTransferTestPages)
                <a class="button button-secondary" href="{{ route('admin.module-pages.donations.providers.show', ['adminPath' => $adminPath, 'providerCode' => 'betatransfer', 'test_page' => $betaTransferTestPage + 1]) }}">{{ __('module-donations::messages.betatransfer_tests_next') }}</a>
            @endif
        </div>
    @endif
</details>
