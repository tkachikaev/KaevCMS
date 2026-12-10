<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\BetaTransferInvoiceApi;
use KaevCMS\Modules\Donations\Services\BetaTransferInvoiceOperations;
use KaevCMS\Modules\Donations\Services\BetaTransferVerification;
use KaevCMS\Modules\Donations\Services\DonationLiveActivation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentCheckout;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationBetaTransferInvoiceTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://merchant.betatransfer.io/api/';

    private const CREDENTIALS = ['api_key' => 'fixture-token', 'api_secret' => 'fixture-secret'];

    private const ID = '123456789';

    private const URL = 'https://processing.betatransfer.io/pay/123456789';

    private const TABLE = 'module_donation_betatransfer_attempts';

    private PaymentIntent $intent;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->intent = new PaymentIntent((string) Str::uuid(), 1, 'EUR', 1028, 2,
            'https://cms.test/payments/betatransfer/notify', 'https://cms.test/orders');
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function info(string $status = 'pending'): array
    {
        return ['id' => self::ID, 'orderId' => BetaTransferInvoiceApi::reference($this->intent->orderUuid),
            'type' => 'deposit', 'currency' => $this->intent->currencyCode,
            'amount' => '10.28', 'paidAmount' => '0.00', 'balanceAmount' => '999999.99999', 'status' => $status];
    }

    public function test_create_and_info_use_the_exact_eur_amount_reference_and_signature(): void
    {
        Http::fake(function (Request $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame(['token' => self::CREDENTIALS['api_key']], $query);
            parse_str($request->body(), $form);
            $reference = BetaTransferInvoiceApi::reference($this->intent->orderUuid);
            if (strtok($request->url(), '?') === self::API.'payment') {
                $expected = ['amount' => '10.28', 'currency' => 'eur', 'orderId' => $reference,
                    'urlResult' => $this->intent->notificationUrl, 'urlSuccess' => $this->intent->returnUrl,
                    'urlFail' => $this->intent->returnUrl];
                $this->assertSame([...$expected, 'sign' => md5(implode('', $expected).self::CREDENTIALS['api_secret'])], $form);

                return Http::response(['status' => 'success', 'id' => (int) self::ID, 'orderId' => $reference, 'url' => self::URL]);
            }
            $this->assertSame(self::API.'info', strtok($request->url(), '?'));
            $this->assertSame(['id' => self::ID, 'sign' => md5(self::ID.self::CREDENTIALS['api_secret'])], $form);

            return Http::response($this->info());
        });
        $api = app(BetaTransferInvoiceApi::class);
        $this->assertSame(['id' => self::ID, 'url' => self::URL], $api->createInvoice($this->intent, self::CREDENTIALS));
        $this->assertSame(['id' => self::ID, 'status' => 'pending', 'amountMinor' => 1028, 'paidMinor' => 0, 'orderMinor' => null,
            'referenceConfirmed' => true, 'reportedCurrency' => 'EUR', 'rawAmount' => '10.28', 'rawPaid' => '0.00', 'rawOrder' => null],
            $api->lookup($this->intent, self::CREDENTIALS, self::ID));
        Http::assertSentCount(2);
    }

    public function test_info_retains_other_currency_evidence_but_rejects_non_deposits(): void
    {
        Http::fake([self::API.'info*' => Http::sequence()->push(array_replace($this->info(), ['currency' => 'USD']))
            ->push(array_replace($this->info(), ['type' => 'withdrawal']))]);
        $api = app(BetaTransferInvoiceApi::class);
        $remote = $api->lookup($this->intent, self::CREDENTIALS, self::ID);
        $this->assertSame('USD', $remote['reportedCurrency']);
        $this->assertNull($remote['amountMinor']);
        $this->expectException(RuntimeException::class);
        $api->lookup($this->intent, self::CREDENTIALS, self::ID);
    }

    public function test_create_preserves_id_even_when_checkout_link_is_unsafe(): void
    {
        Http::fake([self::API.'payment*' => Http::response(['status' => 'success', 'id' => self::ID,
            'orderId' => BetaTransferInvoiceApi::reference($this->intent->orderUuid),
            'url' => 'https://processing.betatransfer.io.invalid.test/pay'])]);
        $this->assertSame(['id' => self::ID, 'url' => null], app(BetaTransferInvoiceApi::class)->createInvoice($this->intent, self::CREDENTIALS));
        $this->assertFalse(BetaTransferInvoiceApi::validCheckoutUrl('https://user@processing.betatransfer.io/pay'));
        $this->assertFalse(BetaTransferInvoiceApi::validCheckoutUrl('https://processing.betatransfer.io:8443/pay'));
    }

    private function attempt(?string $paymentId = null, ?string $url = null, string $currency = 'EUR', string $price = '10.28', int $exponent = 2): DonationPaymentPreparation
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate($currency, $price, true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'betatransfer', false, 'live', [$currency], self::CREDENTIALS);
        $user = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($user, $currency, 1, (string) Str::uuid());
        $this->intent = new PaymentIntent($order->order_uuid, 1, $currency, $order->total_minor, $exponent,
            'https://cms.test/payments/betatransfer/notify', 'https://cms.test/orders');
        $preparation = new DonationPaymentPreparation;
        $reference = BetaTransferInvoiceApi::reference($order->order_uuid);
        $preparation->forceFill(['order_id' => $order->id, 'provider_code' => 'betatransfer',
            'mode' => 'live', 'checkout_method' => 'GET', 'provider_label' => $reference,
            'payer_amount_minor' => $order->total_minor, 'currency_code' => $currency])->save();
        DB::table(self::TABLE)->insert([
            'preparation_id' => $preparation->id, 'order_uuid' => $order->order_uuid, 'merchant_reference' => $reference,
            'merchant_key_hash' => hash('sha256', self::CREDENTIALS['api_key']), 'amount_minor' => $order->total_minor,
            'currency_code' => $currency, 'currency_exponent' => $exponent, 'status' => $paymentId === null ? 'create_unknown' : 'created_unverified',
            'payment_id' => $paymentId, 'checkout_url' => $url, 'checkout_until' => $order->expires_at,
            'created_at' => now()->subMinutes(3), 'updated_at' => now(),
        ]);

        return $preparation;
    }

    public function test_lost_create_is_recovered_by_reference_without_recreating_or_crediting(): void
    {
        $preparation = $this->attempt();
        $reference = BetaTransferInvoiceApi::reference($this->intent->orderUuid);
        Http::fake(function (Request $request) use ($reference) {
            $this->assertSame(self::API.'info', strtok($request->url(), '?'));
            parse_str($request->body(), $form);
            $this->assertSame(['orderId' => $reference, 'sign' => md5($reference.self::CREDENTIALS['api_secret'])], $form);

            return Http::response($this->info('success'));
        });
        $operations = app(BetaTransferInvoiceOperations::class);
        $this->assertSame('review', $operations->reconcile($preparation, $this->intent, self::CREDENTIALS)['localStatus']);
        $this->assertDatabaseHas(self::TABLE, ['payment_id' => self::ID, 'status' => 'review', 'currency_code' => 'EUR']);
        try {
            $operations->create($preparation, $this->intent, self::CREDENTIALS);
            $this->fail('Disabled provider opened checkout.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_known_id_survives_failed_info_and_no_pending_reply_reopens_review(): void
    {
        $preparation = $this->attempt(self::ID, self::URL);
        Http::fake([self::API.'info*' => Http::sequence()->push('unavailable', 503)
            ->push($this->info())->push($this->info('checkPayment'))->push($this->info())]);
        $operations = app(BetaTransferInvoiceOperations::class);
        try {
            $operations->reconcile($preparation, $this->intent, self::CREDENTIALS);
            $this->fail('Failed Info was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas(self::TABLE, ['payment_id' => self::ID, 'status' => 'created_unverified']);
        }
        $this->assertSame('created', $operations->reconcile($preparation, $this->intent, self::CREDENTIALS)['localStatus']);
        $this->assertSame('review', $operations->reconcile($preparation, $this->intent, self::CREDENTIALS)['localStatus']);
        $this->assertSame('review', $operations->reconcile($preparation, $this->intent, self::CREDENTIALS)['localStatus']);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(4);
    }

    /** @return array<string,array{string,int,string}> */
    public static function createCurrencies(): array
    {
        return [
            'JPY' => ['JPY', 0, '1028.00'],
            'KWD' => ['KWD', 3, '1.028'],
        ];
    }

    #[DataProvider('createCurrencies')]
    public function test_create_signs_original_jpy_and_three_decimal_order_amounts(string $currency, int $exponent, string $amount): void
    {
        $api = app(BetaTransferInvoiceApi::class);
        $intent = new PaymentIntent((string) Str::uuid(), 1, $currency, 1028, $exponent,
            $this->intent->notificationUrl, $this->intent->returnUrl);
        $reference = BetaTransferInvoiceApi::reference($intent->orderUuid);
        Http::fake(function (Request $request) use ($intent, $reference, $currency, $amount) {
            parse_str($request->body(), $form);
            $this->assertSame($amount, $form['amount']);
            $this->assertSame(strtolower($currency), $form['currency']);
            $this->assertSame($reference, $form['orderId']);
            $this->assertSame(md5($amount.strtolower($currency).$reference.$intent->notificationUrl
                .$intent->returnUrl.$intent->returnUrl.self::CREDENTIALS['api_secret']), $form['sign']);

            return Http::response(['id' => self::ID, 'orderId' => $reference, 'status' => 'success', 'url' => self::URL]);
        });
        $this->assertSame(self::ID, $api->createInvoice($intent, self::CREDENTIALS)['id']);
    }

    /** @param array<string,string> $changes */
    private function notify(array $changes = [], bool $valid = true): TestResponse
    {
        $data = array_replace([
            'id' => self::ID, 'orderId' => BetaTransferInvoiceApi::reference($this->intent->orderUuid),
            'amount' => '10.28', 'orderAmount' => '10.28', 'currency' => 'EUR',
        ], $changes);
        $data['sign'] = $valid ? md5($data['amount'].$data['orderId'].self::CREDENTIALS['api_secret']) : str_repeat('0', 32);

        return $this->call('POST', '/payments/betatransfer/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($data));
    }

    /** @return array<string,mixed> */
    private function paidInfo(): array
    {
        return array_replace($this->info('success'), ['paidAmount' => '10.28', 'orderAmount' => '10.28']);
    }

    public function test_signed_success_is_independently_verified_and_credits_exactly_once(): void
    {
        $this->attempt(self::ID, self::URL);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        Http::fake([self::API.'info*' => Http::response($this->paidInfo())]);
        $this->notify([], false)->assertStatus(400);
        $this->notify(['currency' => 'USD'])->assertStatus(400);
        Http::assertNothingSent();
        $this->notify()->assertOk()->assertSeeText('OK');
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed', 'currency_code' => 'EUR']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'betatransfer', 'status' => 'credited']);
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(2);
    }

    public function test_callback_with_duplicate_form_fields_fails_before_network(): void
    {
        $this->attempt(self::ID, self::URL);
        config(['donation-payments.callbacks_enabled' => true]);
        $body = 'amount=10.28&amount=0&orderId='.BetaTransferInvoiceApi::reference($this->intent->orderUuid);
        $this->call('POST', '/payments/betatransfer/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body)->assertStatus(400);
        Http::assertNothingSent();
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_success_webhook_cannot_credit_partial_or_mismatched_api_evidence(): void
    {
        $this->attempt(self::ID, self::URL);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        Http::fake([self::API.'info*' => Http::sequence()
            ->push($this->info('pending'))
            ->push(array_replace($this->paidInfo(), ['currency' => 'USD']))
            ->push(array_replace($this->paidInfo(), ['paidAmount' => '9.28']))
            ->push(array_replace($this->paidInfo(), ['orderAmount' => '9.28']))]);
        $this->notify()->assertStatus(503);
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review']);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(4);
    }

    public function test_pending_receipt_rechecks_api_before_wallet_guard_reopens(): void
    {
        $this->attempt(self::ID, self::URL);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => false, 'wallet.enabled_sources.donations' => true]);
        Http::fake([self::API.'info*' => Http::sequence()
            ->push($this->paidInfo())
            ->push(array_replace($this->paidInfo(), ['status' => 'checkPayment']))
            ->push($this->paidInfo())]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'pending']);
        $this->assertDatabaseCount('wallet_entries', 0);
        config(['donation-payments.credits_enabled' => true]);
        $settlements = app(DonationPaymentSettlements::class);
        $this->assertSame(0, $settlements->retryPending());
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertSame(1, $settlements->retryPending());
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(3);
    }

    public function test_admin_recovery_requires_manage_permission_and_uses_original_reference(): void
    {
        $this->attempt();
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        Http::fake([self::API.'info*' => Http::response($this->paidInfo())]);
        $path = '/admin/extensions/donations/orders/'.$this->intent->orderUuid.'/betatransfer-recovery';
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post($path)->assertForbidden();
        Http::assertNothingSent();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin')->post($path)->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed', 'payment_id' => self::ID]);
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(1);
    }

    /** @return array<string,array{string,string,int,string}> */
    public static function currencies(): array
    {
        return [
            'USD' => ['USD', '10.28', 2, '10.28'],
            'KZT' => ['KZT', '10.28', 2, '10.28'],
            'JPY' => ['JPY', '1028', 0, '1028.00'],
            'KWD' => ['KWD', '1.028', 3, '1.028'],
        ];
    }

    #[DataProvider('currencies')]
    public function test_exact_amount_settlement_uses_order_currency_precision(string $currency, string $price, int $exponent, string $amount): void
    {
        $this->attempt(self::ID, self::URL, $currency, $price, $exponent);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        Http::fake([self::API.'info*' => Http::response(array_replace($this->info('success'), [
            'amount' => $amount, 'paidAmount' => $amount, 'orderAmount' => $amount,
        ]))]);
        $this->notify(['currency' => $currency, 'amount' => $amount, 'orderAmount' => $amount])->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_code' => 'betatransfer', 'currency_code' => $currency, 'payer_amount_minor' => 1028, 'status' => 'credited',
        ]);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_dispute_after_credit_remains_visible_without_automatic_debit(): void
    {
        $this->attempt(self::ID, self::URL);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        Http::fake([self::API.'info*' => Http::sequence()
            ->push($this->paidInfo())
            ->push(array_replace($this->paidInfo(), ['status' => 'checkPayment']))
            ->push($this->paidInfo())]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed']);
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'credited']);
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(3);
    }

    public function test_legacy_known_id_retains_review_without_credit_and_allows_operator_note(): void
    {
        $this->attempt(self::ID, self::URL);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        $legacy = $this->info('success');
        unset($legacy['orderId'], $legacy['paidAmount']);
        $legacy['amount'] = '9.28';
        Http::fake([self::API.'info*' => Http::response($legacy)]);
        $this->assertSame('review', app(BetaTransferVerification::class)->recover($this->intent->orderUuid));
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'reference_confirmed' => false, 'reported_amount_raw' => '9.28']);
        $revision = (int) DB::table(self::TABLE)->value('evidence_revision');
        $path = '/admin/extensions/donations/orders/'.$this->intent->orderUuid.'/betatransfer-review';
        $this->post($path, ['revision' => $revision, 'note' => 'Checked provider dashboard.'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'review', 'review_note' => 'Checked provider dashboard.']);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(1);
    }

    public function test_legacy_missing_reference_cannot_bind_unknown_callback_id(): void
    {
        $this->attempt();
        config(['donation-payments.callbacks_enabled' => true]);
        $legacy = $this->info('success');
        unset($legacy['orderId']);
        Http::fake([self::API.'info*' => Http::response($legacy)]);
        $this->notify()->assertStatus(503);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'create_unknown', 'payment_id' => null]);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_live_player_checkout_and_credit_work_without_admin_test_invoice(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        config(['donation-payments.checkout_enabled' => true, 'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        URL::forceRootUrl('https://cms.test');
        URL::forceScheme('https');
        app(DonationRates::class)->saveRate('EUR', '10.28', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'betatransfer', true, 'live', ['EUR'], self::CREDENTIALS);
        $this->assertTrue(app(DonationLiveActivation::class)->openForPlayers($owner));
        $user = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($user, 'EUR', 1, (string) Str::uuid());
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'EUR', 1028, 2,
            route('payments.betatransfer.notify'), route('modules.donations.orders.show', ['orderUuid' => $order->order_uuid]));
        $preparations = app(DonationPaymentPreparations::class);
        $preparations->prepare($user, $order->order_uuid, 'betatransfer');
        $checkout = app(DonationPaymentCheckout::class);
        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        Http::fake([
            self::API.'payment*' => Http::response(['status' => 'success', 'id' => self::ID,
                'orderId' => BetaTransferInvoiceApi::reference($order->order_uuid), 'url' => self::URL]),
            self::API.'info*' => Http::sequence()->push($this->info())->push($this->paidInfo()),
        ]);
        $this->assertSame(self::URL, $checkout->build($user, $order)->redirectUrl);
        $this->assertSame(self::URL, $checkout->build($user, $order)->redirectUrl);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed', 'currency_code' => 'EUR']);
        $this->assertDatabaseCount('module_donation_betatransfer_admin_tests', 0);
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(3);
    }
}
