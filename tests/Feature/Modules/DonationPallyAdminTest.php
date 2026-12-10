<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationPallyAdminTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://pally.info/api/v1/bill/';

    private const PAYMENT = 'https://pally.info/api/v1/payment/status*';

    private const BILL = 'BillTest123';

    private const CHECKOUT = 'https://pally.info/transfer/'.self::BILL;

    private const PATH = '/admin/extensions/donations/providers/pally/test';

    private const TABLE = 'module_donation_pally_admin_tests';

    private Admin $owner;

    private string $key;

    private string $reference;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($this->owner, 'admin');
        app(DonationProviderSettings::class)->save($this->owner, 'pally', false, 'live', ['RUB'], [
            'shop_id' => 'ShopTest123', 'api_token' => 'fixture-pally-api', 'signature_token' => 'fixture-pally-hook',
        ]);
        config(['donation-payments.callbacks_enabled' => true]);
        URL::forceRootUrl('https://cms.example.test');
        URL::forceScheme('https');
        $this->key = (string) Str::uuid();
        $this->reference = 'pally-test-'.$this->key;
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function bill(string $status = 'NEW'): array
    {
        return ['success' => true, 'id' => self::BILL, 'order_id' => $this->reference,
            'status' => $status, 'type' => 'NORMAL', 'active' => $status === 'NEW',
            'amount' => '10.28', 'currency_in' => 'RUB'];
    }

    /**
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    private function payment(array $changes = []): array
    {
        return array_replace(['success' => true, 'id' => 'PaymentTest123', 'bill_id' => self::BILL,
            'status' => 'SUCCESS', 'amount' => '10.28', 'currency_in' => 'RUB',
            'refunded_amount' => '0.00', 'refunds' => [], 'chargeback' => []], $changes);
    }

    /** @return array<string,string> */
    private function form(): array
    {
        return ['request_key' => $this->key, 'amount' => '10.28', 'currency' => 'RUB'];
    }

    /** @param array<string,string> $data */
    private function notify(array $data): TestResponse
    {
        return $this->call('POST', '/payments/pally/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($data));
    }

    private function assertIsolated(): void
    {
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('module_donation_payment_preparations', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_admin_test_isolated_and_replayed_without_second_create(): void
    {
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post(self::PATH, $this->form())->assertForbidden();
        Http::fake(function (Request $request) {
            $this->assertSame(0, DB::transactionLevel());
            if ($request->url() === self::API.'create') {
                $this->assertDatabaseHas(self::TABLE, ['reference' => $this->reference, 'api_status' => 'creating', 'amount_minor' => 1028]);
                $this->assertSame('POST', $request->method());
                $this->assertSame($this->reference, $request['order_id']);
                $this->assertSame('10.28', $request['amount']);
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer fixture-pally-api'));

                return Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]);
            }
            $this->assertSame(self::API.'status?id='.self::BILL, $request->url());
            $this->assertDatabaseHas(self::TABLE, ['invoice_id' => self::BILL, 'api_status' => 'created_unverified']);

            return Http::response($this->bill());
        });
        $this->actingAs($this->owner, 'admin')->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $other = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $this->actingAs($other, 'admin')->post(self::PATH.'/'.$this->reference.'/refresh')->assertSessionHasErrors('pally_test');
        Http::assertSentCount(2);
        $this->assertDatabaseHas(self::TABLE, ['reference' => $this->reference, 'api_status' => 'created', 'webhook_status' => null]);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'pally', 'enabled' => false]);
        $this->assertIsolated();
    }

    public function test_api_and_webhook_are_independent_and_refund_is_verified(): void
    {
        $refund = ['id' => 'RefundTest123', 'entity_type' => 'payment', 'entity_id' => 'PaymentTest123',
            'status' => 'SUCCESS', 'amount' => '1.00', 'currency' => 'RUB'];
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::sequence()->push($this->bill())->push($this->bill('SUCCESS'))->push($this->bill('SUCCESS'))->push($this->bill('SUCCESS')),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$this->payment()]]),
            self::PAYMENT => Http::sequence()->push($this->payment())->push($this->payment())
                ->push($this->payment(['refunded_amount' => '1.00', 'refunds' => [$refund]])),
        ]);
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $this->post(self::PATH.'/'.$this->reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'webhook_status' => null]);
        $data = ['InvId' => $this->reference, 'OutSum' => '10.28', 'CurrencyIn' => 'RUB',
            'Status' => 'SUCCESS', 'TrsId' => self::BILL, 'SignatureValue' => str_repeat('0', 32)];
        $this->notify($data)->assertStatus(400);
        $data['SignatureValue'] = strtoupper(md5('10.28:'.$this->reference.':fixture-pally-hook'));
        $this->notify($data)->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'webhook_status' => 'success']);
        $data = ['InvId' => $this->reference, 'Id' => 'RefundTest123', 'BillId' => self::BILL, 'PaymentId' => 'PaymentTest123',
            'Status' => 'SUCCESS', 'Amount' => '1.00', 'Currency' => 'RUB',
            'SignatureValue' => strtoupper(md5('1.00:RUB:'.self::BILL.':PaymentTest123:RefundTest123:fixture-pally-hook'))];
        $this->notify($data)->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'review', 'webhook_status' => 'review']);
        $this->assertIsolated();
    }

    public function test_unknown_create_recovery_requires_shop_evidence_and_never_recreates(): void
    {
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'search*' => Http::sequence()->push(['success' => true, 'data' => []])
                ->push(['success' => true, 'data' => [['id' => self::BILL]]]),
            self::API.'status*' => Http::response($this->bill()),
        ]);
        $this->post(self::PATH, $this->form())->assertSessionHasErrors('pally_test');
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $url = self::PATH.'/'.$this->reference.'/refresh';
        $this->post($url, ['invoice_id' => self::BILL])->assertSessionHasErrors('pally_test');
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'create_unknown', 'invoice_id' => null]);
        $this->post($url, ['invoice_id' => self::BILL])->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'created', 'invoice_id' => self::BILL, 'checkout_url' => null]);
        $this->post($url, ['invoice_id' => 'DifferentBill'])->assertSessionHasErrors('pally_test');
        Http::assertSentCount(5);
        $this->assertIsolated();
    }

    public function test_rejected_test_allows_signature_reset_and_does_not_recreate(): void
    {
        Http::fake([self::API.'create' => Http::response(['message' => 'api:error.invalid_amount'], 403)]);
        $this->post(self::PATH, $this->form())->assertSessionHasErrors('pally_test');
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'create_rejected', 'invoice_id' => null]);
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $settings = app(DonationProviderSettings::class);
        $settings->save($this->owner, 'pally', false, 'live', ['RUB'], clearPallySignature: true);
        $this->assertArrayNotHasKey('signature_token', $settings->credentialsForDriver('pally'));
        Http::assertSentCount(1);
        $this->assertIsolated();
    }

    public function test_owner_can_reconcile_inactive_administrators_test(): void
    {
        $creator = Admin::factory()->create(['role' => AdminRole::Administrator]);
        Http::fake([
            self::API.'create' => Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]),
            self::API.'status*' => Http::response($this->bill()),
        ]);
        $this->actingAs($creator, 'admin')->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $creator->forceFill(['is_active' => false])->save();
        $this->actingAs($this->owner, 'admin')->post(self::PATH.'/'.$this->reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['admin_id' => $creator->getKey(), 'api_status' => 'created']);
        Http::assertSentCount(3);
        $this->assertIsolated();
    }

    public function test_eur_diagnostic_persists_currency_and_checks_payment_without_wallet_credit(): void
    {
        app(DonationProviderSettings::class)->save($this->owner, 'pally', false, 'live', ['RUB', 'EUR'], []);
        $bill = array_replace($this->bill(), ['currency_in' => 'EUR']);
        $paid = array_replace($this->bill('SUCCESS'), ['currency_in' => 'EUR']);
        $payment = $this->payment(['currency_in' => 'EUR']);
        Http::fake([
            self::API.'create' => function (Request $request) {
                $this->assertSame('EUR', $request['currency_in']);

                return Http::response(['success' => true, 'bill_id' => self::BILL, 'link_page_url' => self::CHECKOUT]);
            },
            self::API.'status*' => Http::sequence()->push($bill)->push($paid),
            self::API.'payments*' => Http::response(['success' => true, 'data' => [$payment]]),
            self::PAYMENT => Http::response($payment),
        ]);
        $this->post(self::PATH, array_replace($this->form(), ['currency' => 'EUR']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['currency_code' => 'EUR', 'api_status' => 'created']);
        $data = ['InvId' => $this->reference, 'OutSum' => '10.28', 'CurrencyIn' => 'EUR',
            'Status' => 'SUCCESS', 'TrsId' => self::BILL,
            'SignatureValue' => strtoupper(md5('10.28:'.$this->reference.':fixture-pally-hook'))];
        $this->notify(array_replace($data, ['CurrencyIn' => 'USD']))->assertStatus(400);
        $this->notify($data)->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['currency_code' => 'EUR', 'api_status' => 'success', 'webhook_status' => 'success']);
        $this->assertIsolated();
    }
}
