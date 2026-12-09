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
use KaevCMS\Modules\Donations\Services\LavaInvoiceApi;
use KaevCMS\Modules\Donations\Services\LavaInvoiceOperations;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationLavaInvoiceTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://api.lava.ru/business/invoice/';

    private const INVOICE = '01fc840d-a0b1-43ca-b65d-ca713d8a1f95';

    private const SHOP = '4e48b574-48c4-4d35-a64d-6a0bb169d4fb';

    private const CHECKOUT = 'https://pay.lava.ru/invoice/'.self::INVOICE;

    /** @var array<string,string> */
    private array $credentials = [
        'shop_id' => self::SHOP,
        'api_key' => 'fake-lava-api-key',
        'webhook_key' => 'fake-lava-webhook-key',
    ];

    private PaymentIntent $intent;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->intent = new PaymentIntent(
            (string) Str::uuid(), 1, 'RUB', 1028, 2,
            'https://cms.test/payments/lava/notify', 'https://cms.test/orders',
        );
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function createData(): array
    {
        return [
            'id' => self::INVOICE,
            'shop_id' => self::SHOP,
            'amount' => 10.28,
            'status' => 0,
            'url' => self::CHECKOUT,
            'expired' => '2026-12-09 15:00:00',
        ];
    }

    /** @return array<string,mixed> */
    private function statusData(): array
    {
        return [
            'id' => self::INVOICE,
            'shop_id' => self::SHOP,
            'order_id' => $this->intent->orderUuid,
            'amount' => '10.2800',
            'status' => 'created',
            'expire' => '2026-12-09 15:00:00',
        ];
    }

    /** @param array<string,mixed> $data */
    private function responseBody(array $data): string
    {
        return json_encode(['status' => 200, 'status_check' => true, 'data' => $data], JSON_THROW_ON_ERROR);
    }

    public function test_create_sends_exact_signed_amount_and_verifies_original_invoice_before_returning_url(): void
    {
        Http::fake([
            self::API.'create' => Http::response($this->responseBody($this->createData())),
            self::API.'status' => Http::response($this->responseBody($this->statusData())),
        ]);

        $result = app(LavaInvoiceApi::class)->createInvoice($this->intent, $this->credentials, 30);

        $this->assertSame(['id' => self::INVOICE, 'url' => self::CHECKOUT], $result);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'create'
            && $request->method() === 'POST'
            && str_contains($request->body(), '"sum":10.28,')
            && $request['shopId'] === self::SHOP
            && $request['orderId'] === $this->intent->orderUuid
            && $request['hookUrl'] === $this->intent->notificationUrl
            && $request['expire'] === 30
            && $request->hasHeader('Signature', hash_hmac('sha256', $request->body(), $this->credentials['api_key'])));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'status'
            && $request->method() === 'POST'
            && $request['shopId'] === self::SHOP
            && $request['invoiceId'] === self::INVOICE
            && $request->hasHeader('Signature', hash_hmac('sha256', $request->body(), $this->credentials['api_key'])));
        Http::assertSentCount(2);
        $this->assertDatabaseCount('module_donation_orders', 0);
    }

    /** @return array<string,array{string,string,mixed,int}> */
    public static function mismatchedInvoiceEvidence(): array
    {
        return [
            'wrong checkout host' => ['create', 'url', 'https://pay.lava.ru.example.com/invoice/'.self::INVOICE, 1],
            'wrong checkout invoice' => ['create', 'url', 'https://pay.lava.ru/invoice/33908637-00e0-4f0d-a27d-d1d87d2f5033', 1],
            'foreign shop' => ['status', 'shop_id', '33908637-00e0-4f0d-a27d-d1d87d2f5033', 2],
            'different order' => ['status', 'order_id', '33908637-00e0-4f0d-a27d-d1d87d2f5033', 2],
            'different invoice' => ['status', 'id', '33908637-00e0-4f0d-a27d-d1d87d2f5033', 2],
            'fractional kopeck' => ['status', 'amount', '10.28000001', 2],
            'different currency' => ['status', 'currency', 'USD', 2],
            'already paid' => ['status', 'status', 'success', 2],
        ];
    }

    #[DataProvider('mismatchedInvoiceEvidence')]
    public function test_checkout_is_refused_when_remote_evidence_disagrees(string $phase, string $field, mixed $value, int $requests): void
    {
        $create = $this->createData();
        $status = $this->statusData();
        if ($phase === 'create') {
            $create[$field] = $value;
        } else {
            $status[$field] = $value;
        }
        Http::fake([
            self::API.'create' => Http::response($this->responseBody($create)),
            self::API.'status' => Http::response($this->responseBody($status)),
        ]);

        try {
            app(LavaInvoiceApi::class)->createInvoice($this->intent, $this->credentials, 30);
            $this->fail('Untrusted LAVA invoice was accepted.');
        } catch (RuntimeException) {
            Http::assertSentCount($requests);
            $this->assertDatabaseCount('module_donation_orders', 0);
        }
    }

    public function test_unknown_create_is_not_retried_and_lookup_uses_original_order(): void
    {
        Http::fake([
            self::API.'create' => Http::response('temporary upstream failure', 503),
            self::API.'status' => Http::response($this->responseBody($this->statusData())),
        ]);
        $api = app(LavaInvoiceApi::class);

        try {
            $api->createInvoice($this->intent, $this->credentials, 30);
            $this->fail('Unavailable LAVA API was accepted.');
        } catch (RuntimeException) {
            Http::assertSentCount(1);
        }

        $this->assertSame(['id' => self::INVOICE, 'status' => 'created'], $api->lookup($this->intent, $this->credentials));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'status'
            && $request['orderId'] === $this->intent->orderUuid
            && ! isset($request['invoiceId']));
        Http::assertSentCount(2);
    }

    public function test_attempt_evidence_prevents_reopening_an_unknown_or_untrusted_checkout(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'lava', false, 'live', ['RUB'], $this->credentials);
        $order = app(DonationOrders::class)->createDraft(User::factory()->create(), 'RUB', 1, (string) Str::uuid());
        $preparation = new DonationPaymentPreparation;
        $preparation->forceFill([
            'order_id' => $order->id,
            'provider_code' => 'lava',
            'mode' => 'live',
            'checkout_method' => 'GET',
            'provider_label' => $order->order_uuid,
            'payer_amount_minor' => $order->total_minor,
            'currency_code' => 'RUB',
        ])->save();
        $id = DB::table('module_donation_lava_attempts')->insertGetId([
            'preparation_id' => $preparation->id,
            'order_uuid' => $order->order_uuid,
            'shop_id' => self::SHOP,
            'amount_minor' => $order->total_minor,
            'currency_code' => 'RUB',
            'status' => 'create_unknown',
            'checkout_until' => now()->addMinutes(30),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::fake([]);
        $operations = app(LavaInvoiceOperations::class);
        foreach ([
            ['status' => 'create_unknown'],
            ['status' => 'created', 'invoice_id' => self::INVOICE, 'checkout_url' => 'https://example.com/'],
            ['status' => 'created', 'checkout_url' => self::CHECKOUT, 'checkout_until' => now()->subMinute()],
        ] as $changes) {
            DB::table('module_donation_lava_attempts')->where('id', $id)->update($changes);
            try {
                $operations->assertOpenable($preparation, self::SHOP);
                $this->fail('Untrusted attempt was reopened.');
            } catch (LogicException) {
                Http::assertNothingSent();
            }
        }

        $this->assertDatabaseCount('module_donation_lava_attempts', 1);
    }
}
