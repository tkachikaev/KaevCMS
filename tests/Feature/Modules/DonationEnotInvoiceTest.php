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
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\EnotInvoiceOperations;
use LogicException;
use RuntimeException;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationEnotInvoiceTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const INVOICE = '3fa85f64-5717-4562-b3fc-2c963f66afa6';

    private const URL = 'https://enot.io/pay/a6eee926-2679-741b-77a2-15789a3aa6cf';

    /** @var array<string,string> */
    private array $credentials = [
        'shop_id' => '33908637-00e0-4f0d-a27d-d1d87d2f5033',
        'api_key' => 'fake-api-key', 'webhook_key' => 'fake-webhook-key',
    ];

    private PaymentIntent $intent;

    private DonationPaymentPreparation $preparation;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        $order = app(DonationOrders::class)->createDraft(User::factory()->create(), 'RUB', 1, (string) Str::uuid());
        $this->preparation = new DonationPaymentPreparation;
        $this->preparation->forceFill([
            'order_id' => $order->id, 'provider_code' => 'enot', 'mode' => 'live',
            'checkout_method' => 'GET', 'provider_label' => $order->order_uuid,
            'payer_amount_minor' => $order->total_minor, 'currency_code' => 'RUB',
        ])->save();
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2,
            'https://cms.test/payments/enot/notify', 'https://cms.test/orders/'.$order->order_uuid);
        Http::preventStrayRequests();
    }

    public function test_create_checks_exact_terms_and_reuses_the_committed_invoice(): void
    {
        Http::fake([
            'https://api.enot.io/invoice/create' => Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'id' => self::INVOICE, 'url' => self::URL, 'amount' => '10.28', 'currency' => 'RUB',
                ],
            ]),
            'https://api.enot.io/invoice/info*' => Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'invoice_id' => self::INVOICE, 'order_id' => $this->intent->orderUuid,
                    'shop_id' => $this->credentials['shop_id'], 'status' => 'created',
                    'invoice_amount' => 10.28, 'currency' => 'RUB',
                ],
            ]),
        ]);
        $operations = app(EnotInvoiceOperations::class);
        $first = $operations->create($this->preparation, $this->intent, $this->credentials);
        $second = $operations->create($this->preparation, $this->intent, $this->credentials);
        $this->assertSame(self::URL, $first->redirectUrl);
        $this->assertSame($first->providerPaymentId, $second->providerPaymentId);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.enot.io/invoice/create'
            && $request->hasHeader('x-api-key', 'fake-api-key')
            && str_contains($request->body(), '"amount":10.28')
            && $request['order_id'] === $this->intent->orderUuid);
        $this->assertDatabaseHas('module_donation_enot_attempts', [
            'preparation_id' => $this->preparation->id, 'status' => 'created', 'invoice_id' => self::INVOICE,
        ]);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
    }

    public function test_unknown_creation_cannot_send_a_second_post(): void
    {
        Http::fake(['https://api.enot.io/invoice/create' => Http::failedConnection()]);
        $operations = app(EnotInvoiceOperations::class);
        try {
            $operations->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('A failed connection cannot return a checkout.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_enot_attempts', ['status' => 'create_unknown']);
        }
        $this->expectException(LogicException::class);
        try {
            $operations->create($this->preparation, $this->intent, $this->credentials);
        } finally {
            // The durable claim survives network errors and prevents a new request.
            $this->assertDatabaseCount('module_donation_enot_attempts', 1);
            $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        }
    }

    public function test_mismatched_remote_order_is_never_exposed_as_checkout(): void
    {
        Http::fake([
            'https://api.enot.io/invoice/create' => Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'id' => self::INVOICE, 'url' => self::URL, 'amount' => '10.28', 'currency' => 'RUB',
                ],
            ]),
            'https://api.enot.io/invoice/info*' => Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'invoice_id' => self::INVOICE, 'order_id' => $this->intent->orderUuid,
                    'shop_id' => $this->credentials['shop_id'], 'status' => 'created',
                    'invoice_amount' => 10.29, 'currency' => 'RUB',
                ],
            ]),
        ]);
        $this->expectException(RuntimeException::class);
        try {
            app(EnotInvoiceOperations::class)->create($this->preparation, $this->intent, $this->credentials);
        } finally {
            $this->assertDatabaseHas('module_donation_enot_attempts', ['status' => 'create_unknown', 'checkout_url' => null]);
            $this->assertDatabaseCount('module_donation_payment_receipts', 0);
            Http::assertSentCount(2);
        }
    }
}
