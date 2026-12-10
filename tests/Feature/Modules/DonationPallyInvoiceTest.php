<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationLiveActivation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentCheckout;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\PallyInvoiceApi;
use KaevCMS\Modules\Donations\Services\PallyInvoiceOperations;
use KaevCMS\Modules\Donations\Services\PallyVerification;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationPallyInvoiceTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://pally.info/api/v1/bill/';

    private const BILL = 'BillTest123';

    private const CHECKOUT = 'https://pally.info/transfer/'.self::BILL;

    /** @var array<string,string> */
    private array $credentials = ['shop_id' => 'ShopTest123', 'api_token' => 'fake-pally-token'];

    private PaymentIntent $intent;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->intent = new PaymentIntent((string) Str::uuid(), 1, 'RUB', 1028, 2,
            'https://cms.test/payments/pally/notify', 'https://cms.test/orders');
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function statusData(): array
    {
        return [
            'success' => true, 'id' => self::BILL, 'order_id' => $this->intent->orderUuid,
            'status' => 'NEW', 'type' => 'NORMAL', 'active' => true,
            'amount' => 10.28, 'currency_in' => $this->intent->currencyCode,
        ];
    }

    public function test_create_and_status_use_exact_terms_and_bearer_authentication(): void
    {
        Http::fake([
            self::API.'create' => Http::response(['success' => 'true', 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::response($this->statusData()),
        ]);
        $api = app(PallyInvoiceApi::class);
        $this->assertSame(['id' => self::BILL, 'url' => self::CHECKOUT], $api->createInvoice($this->intent, $this->credentials, 600));
        $this->assertSame(['id' => self::BILL, 'status' => 'NEW', 'active' => true, 'activityKnown' => true], $api->lookup($this->intent, $this->credentials, self::BILL));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::API.'create'
            && $request->hasHeader('Authorization', 'Bearer fake-pally-token')
            && $request['amount'] === '10.28' && $request['currency_in'] === 'RUB'
            && $request['shop_id'] === 'ShopTest123' && $request['order_id'] === $this->intent->orderUuid
            && $request['type'] === 'normal' && $request['payer_pays_commission'] === '0');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::API.'status?id='.self::BILL
            && $request->hasHeader('Authorization', 'Bearer fake-pally-token'));
        Http::assertSentCount(2);
        $this->assertDatabaseCount('module_donation_orders', 0);
    }

    /** @return array<string,array{string,mixed}> */
    public static function mismatchedStatus(): array
    {
        return [
            'wrong bill' => ['id', 'OtherBill'],
            'wrong order' => ['order_id', 'OtherOrder'],
            'wrong shop' => ['shop_id', 'OtherShop'],
            'wrong currency' => ['currency_in', 'USD'],
            'fractional kopeck' => ['amount', '10.28000001'],
            'wrong amount' => ['amount', '10.29'],
            'reusable bill' => ['type', 'MULTI'],
            'unknown status' => ['status', 'UNKNOWN'],
        ];
    }

    #[DataProvider('mismatchedStatus')]
    public function test_status_rejects_mismatched_evidence(string $field, mixed $value): void
    {
        Http::fake([self::API.'status*' => Http::response(array_replace($this->statusData(), [$field => $value]))]);
        $this->expectException(RuntimeException::class);
        app(PallyInvoiceApi::class)->lookup($this->intent, $this->credentials, self::BILL);
    }

    public function test_invalid_checkout_link_preserves_known_bill_id(): void
    {
        Http::fake([self::API.'create' => Http::response([
            'success' => true, 'bill_id' => self::BILL, 'link_page_url' => 'https://pally.info.example.test/transfer/'.self::BILL,
        ])]);
        $this->assertSame(['id' => self::BILL, 'url' => null],
            app(PallyInvoiceApi::class)->createInvoice($this->intent, $this->credentials, 600));
        Http::assertSentCount(1);
    }

    public function test_create_failure_is_not_retried(): void
    {
        Http::fake([self::API.'create' => Http::response('unavailable', 503)]);
        try {
            app(PallyInvoiceApi::class)->createInvoice($this->intent, $this->credentials, 600);
            $this->fail('Unconfirmed Create accepted.');
        } catch (RuntimeException) {
            Http::assertSentCount(1);
        }
    }

    private function prepareInvoice(bool $withBonus = false, string $currency = 'RUB'): DonationPaymentPreparation
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate($currency, '10.28', true, $owner);
        $settings = app(DonationProviderSettings::class);
        $settings->save($owner, 'pally', true, 'live', [$currency], $this->credentials);
        config([
            'donation-payments.checkout_enabled' => true,
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'donation-payments.bonus_quotes_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        app(DonationLiveActivation::class)->update($owner, 'live', null);
        if ($withBonus) {
            $bonuses = app(DonationBonusSettings::class);
            $bonuses->save(true, [['currency' => $currency, 'threshold' => '10.28', 'percent' => '100']],
                $bonuses->read()['snapshot'], $owner);
        }
        $user = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($user, $currency, 1, (string) Str::uuid());
        $preparation = app(DonationPaymentPreparations::class)->prepare($user, $order->order_uuid, 'pally');
        $this->credentials = $settings->credentialsForDriver('pally');
        $this->intent = new PaymentIntent($order->order_uuid, 1, $currency, 1028, 2,
            'https://cms.test/payments/pally/notify', 'https://cms.test/orders');

        return $preparation;
    }

    public function test_known_bill_survives_failed_lookup_and_retry_never_creates_another_bill(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::response('unavailable', 503),
        ]);
        $operations = app(PallyInvoiceOperations::class);
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unverified invoice was opened.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_pally_attempts', [
                'preparation_id' => $preparation->id, 'invoice_id' => self::BILL,
                'status' => 'created_unverified', 'amount_minor' => 1028,
            ]);
        }
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unverified invoice was recreated.');
        } catch (LogicException) {
            Http::assertSentCount(2);
        }
        $this->assertDatabaseCount('module_donation_pally_attempts', 1);
    }

    public function test_unknown_create_claim_prevents_second_post(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([self::API.'create' => Http::response('unavailable', 503)]);
        $operations = app(PallyInvoiceOperations::class);
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unknown invoice was opened.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_pally_attempts', [
                'preparation_id' => $preparation->id, 'invoice_id' => null, 'status' => 'create_unknown',
            ]);
        }
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unknown invoice was recreated.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->assertDatabaseCount('module_donation_pally_attempts', 1);
    }

    public function test_verified_invoice_is_reused_without_another_create(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::response($this->statusData()),
        ]);
        $operations = app(PallyInvoiceOperations::class);
        $checkout = $operations->create($preparation, $this->intent, $this->credentials);
        $this->assertSame(self::CHECKOUT, $checkout->redirectUrl);
        $this->assertSame(self::BILL, $checkout->providerPaymentId);
        $operations->assertOpenable($preparation, $this->credentials['shop_id']);
        $reused = $operations->create($preparation, $this->intent, $this->credentials);
        $this->assertSame($checkout->redirectUrl, $reused->redirectUrl);
        $this->assertSame($checkout->providerPaymentId, $reused->providerPaymentId);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('module_donation_pally_attempts', 1);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
    }

    /**
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    private function paymentData(array $changes = []): array
    {
        return array_replace([
            'success' => true, 'id' => 'PaymentFixture123', 'bill_id' => self::BILL,
            'status' => 'SUCCESS', 'amount' => '10.28', 'currency_in' => $this->intent->currencyCode,
            'refunded_amount' => '0.00', 'refunds' => [], 'chargeback' => [],
        ], $changes);
    }

    /** @param array<string,string> $changes */
    private function notify(array $changes = []): TestResponse
    {
        $data = array_replace([
            'InvId' => $this->intent->orderUuid, 'OutSum' => '10.28', 'CurrencyIn' => $this->intent->currencyCode,
            'Status' => 'SUCCESS', 'TrsId' => self::BILL, 'Commission' => '0.20',
            'SignatureValue' => strtoupper(md5('10.28:'.$this->intent->orderUuid.':'.$this->credentials['api_token'])),
        ], $changes);

        return $this->call('POST', '/payments/pally/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($data));
    }

    public function test_standard_checkout_and_verified_callback_credit_original_bonus_once_after_provider_is_disabled(): void
    {
        $preparation = $this->prepareInvoice(true);
        $order = $preparation->order;
        $user = User::query()->findOrFail($order->user_id);
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->statusData())->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))->push(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::response($this->paymentData()),
        ]);
        $checkout = app(DonationPaymentCheckout::class);
        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        Http::assertSentCount(2);
        $this->notify(['SignatureValue' => str_repeat('0', 32)])->assertStatus(400);
        Http::assertSentCount(2);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationProviderSettings::class)->save($owner, 'pally', false, 'live', ['RUB']);
        $bonuses = app(DonationBonusSettings::class);
        $bonuses->save(false, [], $bonuses->read()['snapshot'], $owner);
        $this->assertFalse($checkout->available($user, $order));
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$order->order_uuid, 'amount' => 2]);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_code' => 'pally', 'provider_payment_id' => 'PaymentFixture123', 'status' => 'credited',
        ]);
    }

    public function test_payment_api_mismatch_cannot_credit_and_pending_refund_is_not_replayed(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->statusData())
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::sequence()
                ->push($this->paymentData(['bill_id' => 'WrongBill']))
                ->push($this->paymentData())
                ->push($this->paymentData(['refunded_amount' => '1.00'])),
        ]);
        app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify()->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'pally', 'status' => 'pending']);
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'pally', 'status' => 'review']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_browser_return_does_not_confirm_or_credit_payment(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([]);
        $this->post('/payments/pally/return', ['InvId' => $this->intent->orderUuid, 'OutSum' => '10.28'])
            ->assertStatus(303)->assertRedirect(route('modules.donations.orders.show', ['orderUuid' => $this->intent->orderUuid]));
        $this->get('/payments/pally/return?InvId='.$this->intent->orderUuid)
            ->assertStatus(303)->assertRedirect(route('modules.donations.orders.show', ['orderUuid' => $this->intent->orderUuid]));
        Http::assertNothingSent();
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_pally_attempts', 0);
        $this->assertDatabaseHas('module_donation_orders', ['id' => $preparation->order_id, 'status' => 'draft']);
    }

    public function test_unknown_bill_requires_manager_and_authenticated_original_shop_search(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'search*' => Http::sequence()
                ->push(['success' => true, 'data' => []])
                ->push(['success' => true, 'data' => [['id' => self::BILL]]]),
            self::API.'status*' => Http::response(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::response($this->paymentData()),
        ]);
        try {
            app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unknown invoice was opened.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'create_unknown', 'invoice_id' => null]);
        }
        $this->notify()->assertStatus(400);
        Http::assertSentCount(1);
        $url = '/admin/extensions/donations/orders/'.$this->intent->orderUuid.'/pally-recovery';
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($auditor, 'admin')->post($url, ['invoice_id' => self::BILL])->assertForbidden();
        Http::assertSentCount(1);
        $this->actingAs($owner, 'admin')->post($url, ['invoice_id' => self::BILL])->assertSessionHasErrors('pally_recovery');
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'create_unknown', 'invoice_id' => null]);
        $this->post($url, ['invoice_id' => self::BILL])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_pally_attempts', ['invoice_id' => self::BILL, 'status' => 'confirmed']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_payment_id' => 'PaymentFixture123', 'status' => 'credited']);
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), self::API.'search?')
            && str_contains($request->url(), 'shop_id='.$this->credentials['shop_id']));
        Http::assertSentCount(7);
    }

    /** @return array<string,array{string,string}> */
    public static function disputeCurrencies(): array
    {
        return ['RUB' => ['RUB', 'RUB'], 'EUR with USD refund' => ['EUR', 'USD'], 'USD' => ['USD', 'USD']];
    }

    #[DataProvider('disputeCurrencies')]
    public function test_failed_refund_does_not_block_normal_payment_and_confirmed_chargeback_moves_pending_to_review(string $currency, string $refundCurrency): void
    {
        $preparation = $this->prepareInvoice(false, $currency);
        $failedRefund = ['id' => 'RefundFailed123', 'entity_type' => 'payment', 'entity_id' => 'PaymentFixture123',
            'status' => 'FAIL', 'amount' => '1.00', 'currency' => $refundCurrency];
        $chargeback = ['id' => 'DisputeFixture123', 'payment_id' => 'PaymentFixture123', 'status' => 'SUCCESS'];
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->statusData())
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::sequence()
                ->push($this->paymentData(['refunds' => [$failedRefund]]))
                ->push($this->paymentData(['chargeback' => $chargeback]))
                ->push($this->paymentData(['chargeback' => $chargeback])),
        ]);
        app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'pally', 'status' => 'pending']);
        $data = ['InvId' => $this->intent->orderUuid, 'Id' => 'DisputeFixture123', 'BillId' => self::BILL,
            'PaymentId' => 'PaymentFixture123', 'Status' => 'SUCCESS', 'SignatureValue' => str_repeat('0', 32)];
        $send = fn (array $fields): TestResponse => $this->call('POST', '/payments/pally/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($fields));
        $send($data)->assertStatus(400);
        $data['SignatureValue'] = strtoupper(md5(self::BILL.':PaymentFixture123:DisputeFixture123:'.$this->credentials['api_token']));
        $send($data)->assertOk();
        $send($data)->assertOk();
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'pally', 'currency_code' => $currency, 'status' => 'review']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_explicit_rejection_does_not_lock_credentials_and_never_retries_create(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([self::API.'create' => Http::response(['message' => 'api:error.invalid_amount'], 403)]);
        try {
            app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
            $this->fail('Rejected invoice opened.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'create_rejected', 'invoice_id' => null]);
        }
        try {
            app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
            $this->fail('Rejected invoice recreated.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        $settings = app(DonationProviderSettings::class);
        $settings->save($owner, 'pally', true, 'live', ['RUB'], ['api_token' => 'rotated-fixture-token']);
        $this->assertSame('rotated-fixture-token', $settings->credentialsForDriver('pally')['api_token']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_pending_reversal_can_clear_after_independent_failed_status_without_duplicate_credit(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['id' => 'RefundPending123', 'entity_type' => 'payment', 'entity_id' => 'PaymentFixture123',
            'status' => 'PROCESS', 'amount' => '1.00', 'currency' => 'RUB'];
        $failed = array_replace($refund, ['status' => 'FAIL']);
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->statusData())
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::sequence()
                ->push($this->paymentData(['refunds' => [$refund]]))
                ->push($this->paymentData(['refunds' => [$failed]]))
                ->push($this->paymentData(['refunds' => [$failed]])),
        ]);
        app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'reversal_pending']);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertSame('credited', app(PallyVerification::class)->recover($this->intent->orderUuid));
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'confirmed']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_underpayment_is_recorded_without_automatic_credit(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->statusData())
                ->push(array_replace($this->statusData(), ['status' => 'UNDERPAID'])),
        ]);
        app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify(['Status' => 'UNDERPAID', 'OutSum' => '5.00',
            'SignatureValue' => strtoupper(md5('5.00:'.$this->intent->orderUuid.':'.$this->credentials['api_token']))])->assertOk();
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'underpaid']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_confirmed_reversal_remains_on_review_even_if_later_api_omits_it(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['id' => 'RefundPending123', 'entity_type' => 'payment', 'entity_id' => 'PaymentFixture123',
            'status' => 'PROCESS', 'amount' => '1.00', 'currency' => 'RUB'];
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->statusData())
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::sequence()
                ->push($this->paymentData(['refunds' => [$refund]]))
                ->push($this->paymentData(['refunded_amount' => '1.00', 'refunds' => [array_replace($refund, ['status' => 'SUCCESS'])]]))
                ->push($this->paymentData()),
        ]);
        app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'reversal_pending']);
        $this->assertSame('review', app(PallyVerification::class)->recover($this->intent->orderUuid));
        $this->assertDatabaseHas('module_donation_pally_attempts', ['status' => 'refund_notified']);
        $this->assertSame('review', app(PallyVerification::class)->recover($this->intent->orderUuid));
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    /** @return array<string,array{string}> */
    public static function additionalCurrencies(): array
    {
        return ['USD' => ['USD'], 'EUR' => ['EUR']];
    }

    #[DataProvider('additionalCurrencies')]
    public function test_non_rub_checkout_and_credit_preserve_original_currency(string $currency): void
    {
        $preparation = $this->prepareInvoice(true, $currency);
        Http::fake([
            self::API.'create' => function (Request $request) use ($currency) {
                $this->assertSame($currency, $request['currency_in']);
                $this->assertSame('10.28', $request['amount']);

                return Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]);
            },
            self::API.'status*' => Http::sequence()->push($this->statusData())
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS']))
                ->push(array_replace($this->statusData(), ['status' => 'SUCCESS'])),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->paymentData()]]),
            'https://pally.info/api/v1/payment/status*' => Http::sequence()
                ->push($this->paymentData(['currency_in' => 'RUB']))
                ->push($this->paymentData())->push($this->paymentData()),
        ]);
        app(PallyInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->assertDatabaseHas('module_donation_pally_attempts', ['currency_code' => $currency, 'amount_minor' => 1028]);
        $this->notify(['CurrencyIn' => 'RUB'])->assertStatus(400);
        $this->notify()->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'pally',
            'currency_code' => $currency, 'status' => 'credited']);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$this->intent->orderUuid, 'amount' => 2]);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_pally_admin_tests', 0);
    }
}
