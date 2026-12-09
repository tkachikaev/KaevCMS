<section class="setup-card" data-testid="antilopay-tests">
    <h3 class="setup-card-title">{{ __('module-donations::messages.antilopay_check_title') }}</h3>
    <p class="admin-field-help">{{ __('module-donations::messages.antilopay_check_help') }}</p>
    @if(session('antilopay_check'))<p class="setup-status" role="status">{{ session('antilopay_check') }}</p>@endif
    @error('antilopay_check')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    @error('antilopay_test')<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
    <form method="POST" action="{{ route('admin.module-pages.donations.providers.antilopay.check', ['adminPath' => $adminPath]) }}">
        @csrf
        <button type="submit" class="button button-secondary">{{ __('module-donations::messages.antilopay_check') }}</button>
    </form>
    <details class="setup-more" @if($antilopayTests->isNotEmpty() || $errors->has('antilopay_test')) open @endif>
        <summary>{{ __('module-donations::messages.antilopay_test_payment') }}</summary>
        <p class="admin-field-help">{{ __('module-donations::messages.antilopay_test_help') }}</p>
        @if($webhookIsLocal)
            <p class="setup-warning">{{ __('module-donations::messages.provider_https_warning') }}</p>
        @elseif($antilopayTestInstalled)
            <form method="POST" action="{{ route('admin.module-pages.donations.providers.antilopay.test.start', ['adminPath' => $adminPath]) }}" class="settings-form" autocomplete="off">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="form-group">
                    <label for="antilopay-test-amount">{{ __('module-donations::messages.antilopay_test_amount') }}</label>
                    <input id="antilopay-test-amount" name="amount" type="number" min="1" max="1000" step="0.01" value="10" required>
                </div>
                <div><button type="submit" class="button button-secondary">{{ __('module-donations::messages.antilopay_test_create') }}</button></div>
            </form>
        @else
            <p class="setup-warning">{{ __('module-donations::messages.antilopay_test_migration') }}</p>
        @endif
        @foreach($antilopayTests as $test)
            <div class="setup-result">
                <strong>#{{ $test->id }}</strong>
                <span class="admin-field-help">{{ \Carbon\CarbonImmutable::parse($test->created_at)->format('d.m.Y H:i') }}</span>
                <p>{{ format_money((int) $test->amount_minor / 100, 'RUB') }} · API: {{ __('module-donations::messages.antilopay_test_state_'.$test->api_status) }}</p>
                <p>{{ __('module-donations::messages.antilopay_invoice_id') }}: {{ $test->payment_id ?? '—' }}</p>
                <p>{{ __('module-donations::messages.antilopay_test_webhook') }}: {{ $test->webhook_status ? __('module-donations::messages.antilopay_test_state_'.$test->webhook_status) : '—' }}</p>
                @if(($test->refund_webhook_status ?? null) !== null)
                    <p>{{ __('module-donations::messages.antilopay_refund_webhook') }}: {{ __('module-donations::messages.antilopay_test_state_'.$test->refund_webhook_status) }}</p>
                @endif
                @if(in_array($test->api_status, ['created', 'created_unverified'], true) && \Carbon\CarbonImmutable::parse($test->expires_at)->isPast())
                    <p class="admin-field-help">{{ __('module-donations::messages.antilopay_test_window_expired') }}</p>
                @endif
                @if($test->api_status === 'reversal_pending' && array_intersect(['legacy', 'payment'], \KaevCMS\Modules\Donations\Services\AntilopayReversalEvidence::holds($test->reversal_holds ?? null, $test->api_status)) !== [])
                    <p class="admin-field-help">{{ __('module-donations::messages.antilopay_reversal_manual') }}</p>
                @endif
                @if($test->payment_id === null)
                    <p class="admin-field-help">{{ __('module-donations::messages.antilopay_test_reference') }}: {{ $test->reference }}</p>
                    <p class="admin-field-help">{{ __('module-donations::messages.antilopay_test_reconcile_help') }}</p>
                @endif
                @if($test->api_status === 'created_unverified' && $test->payment_id !== null && $test->checkout_url === null)<p class="admin-field-help">{{ __('module-donations::messages.antilopay_test_link_unavailable') }}</p>@endif
                <div class="setup-copy-row">
                    @if($test->project_id === $publicMerchantId && $test->api_status === 'created' && is_string($test->checkout_url) && is_string($test->payment_id) && \KaevCMS\Modules\Donations\Services\AntilopayInvoiceApi::validCheckoutUrl($test->checkout_url) && \Carbon\CarbonImmutable::parse($test->expires_at)->isFuture() && $antilopayTestInstalled && app(\KaevCMS\Modules\Donations\Services\AntilopayRefundInbox::class)->state($test->project_id, $test->payment_id) === 'none')
                        <a class="button button-secondary" href="{{ $test->checkout_url }}" target="_blank" rel="noopener noreferrer">{{ __('module-donations::messages.antilopay_test_open') }}</a>
                    @endif
                    @if($test->project_id === $publicMerchantId && ($test->api_status !== 'creating' || \Carbon\CarbonImmutable::parse($test->created_at)->lessThanOrEqualTo(now()->subMinutes(2))))
                        <form method="POST" action="{{ route('admin.module-pages.donations.providers.antilopay.test.refresh', ['adminPath' => $adminPath, 'reference' => $test->reference]) }}">
                            @csrf
                            <input type="hidden" name="test_page" value="{{ $antilopayTestPage }}">
                            <button type="submit" class="button button-secondary">{{ __('module-donations::messages.antilopay_test_refresh') }}</button>
                        </form>
                    @endif
                </div>
            </div>
        @endforeach
        @if($antilopayTestPages > 1)
            <div class="setup-copy-row">
                @if($antilopayTestPage > 1)
                    <a class="button button-secondary" href="{{ route('admin.module-pages.donations.providers.show', ['adminPath' => $adminPath, 'providerCode' => 'antilopay', 'test_page' => $antilopayTestPage - 1]) }}">{{ __('module-donations::messages.antilopay_tests_previous') }}</a>
                @endif
                <span class="admin-field-help">{{ __('module-donations::messages.antilopay_tests_page', ['page' => $antilopayTestPage, 'pages' => $antilopayTestPages]) }}</span>
                @if($antilopayTestPage < $antilopayTestPages)
                    <a class="button button-secondary" href="{{ route('admin.module-pages.donations.providers.show', ['adminPath' => $adminPath, 'providerCode' => 'antilopay', 'test_page' => $antilopayTestPage + 1]) }}">{{ __('module-donations::messages.antilopay_tests_next') }}</a>
                @endif
            </div>
        @endif
    </details>
</section>
