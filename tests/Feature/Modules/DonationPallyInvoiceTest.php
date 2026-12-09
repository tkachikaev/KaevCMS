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
use Illuminate\Support\Str;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\PallyInvoiceApi;
use KaevCMS\Modules\Donations\Services\PallyInvoiceOperations;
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
            'amount' => 10.28, 'currency_in' => 'RUB',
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
        $this->assertSame(['id' => self::BILL, 'status' => 'NEW', 'active' => true], $api->lookup($this->intent, $this->credentials, self::BILL));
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

    private function prepareInvoice(): DonationPaymentPreparation
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        $settings = app(DonationProviderSettings::class);
        $settings->save($owner, 'pally', false, 'live', ['RUB'], $this->credentials);
        // Exercise the A2 service against an isolated fixture; public routing
        // and activation are covered separately when the callback is connected.
        DB::table('module_donation_provider_settings')->where('provider_code', 'pally')->update(['enabled' => true]);
        DB::table('module_donation_live_settings')->where('id', 1)->update(['mode' => 'live']);
        config([
            'donation-payments.checkout_enabled' => true,
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        $order = app(DonationOrders::class)->createDraft(User::factory()->create(), 'RUB', 1, (string) Str::uuid());
        $preparation = new DonationPaymentPreparation;
        $preparation->forceFill([
            'order_id' => $order->id,
            'provider_code' => 'pally',
            'mode' => 'live',
            'checkout_method' => 'GET',
            'provider_label' => $order->order_uuid,
            'payer_amount_minor' => $order->total_minor,
            'currency_code' => 'RUB',
        ])->save();
        $this->credentials = $settings->credentialsForDriver('pally');
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2,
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
}
