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
use KaevCMS\Modules\Donations\Models\DonationOrder;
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

    /** @return array{Admin,User,DonationOrder} */
    private function preparePlayerOrder(): array
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        config([
            'donation-payments.checkout_enabled' => true,
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'donation-payments.bonus_quotes_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        app(DonationProviderSettings::class)->save($owner, 'lava', true, 'live', ['RUB'], $this->credentials);
        app(DonationLiveActivation::class)->update($owner, 'live', null);
        URL::forceScheme('https');
        $bonuses = app(DonationBonusSettings::class);
        $bonuses->save(true, [['currency' => 'RUB', 'threshold' => '10.28', 'percent' => '100']],
            $bonuses->read()['snapshot'], $owner);
        $user = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($user, 'RUB', 1, (string) Str::uuid());
        app(DonationPaymentPreparations::class)->prepare($user, $order->order_uuid, 'lava');
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2,
            route('payments.lava.notify'), route('modules.donations.orders.show', ['orderUuid' => $order->order_uuid]));

        return [$owner, $user, $order];
    }

    /** @param array<string,mixed> $overrides */
    private function notify(array $overrides = [], ?string $key = null): TestResponse
    {
        $body = json_encode(array_replace([
            'invoice_id' => self::INVOICE,
            'status' => 'success',
            'amount' => '10.28',
            'order_id' => $this->intent->orderUuid,
            'type' => 1,
            'credited' => '9.00',
        ], $overrides), JSON_THROW_ON_ERROR);

        // Sign exactly the bytes sent, not a re-encoded/sorted copy.
        return $this->call('POST', '/payments/lava/notify', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SIGNATURE' => hash_hmac('sha256', $body, $key ?? $this->credentials['webhook_key']),
        ], $body);
    }

    public function test_player_checkout_is_created_once_and_verified_payment_credits_frozen_bonus_once(): void
    {
        [$owner, $user, $order] = $this->preparePlayerOrder();
        Http::fake([
            self::API.'create' => Http::response($this->responseBody($this->createData())),
            self::API.'status' => Http::sequence()
                ->push($this->responseBody($this->statusData()))
                ->push($this->responseBody(array_replace($this->statusData(), ['status' => 'success', 'amount' => '10.29'])))
                ->push($this->responseBody(array_replace($this->statusData(), ['status' => 'success'])))
                ->push($this->responseBody(array_replace($this->statusData(), ['status' => 'success']))),
        ]);
        $checkout = app(DonationPaymentCheckout::class);
        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_lava_attempts', [
            'order_uuid' => $order->order_uuid, 'status' => 'created', 'invoice_id' => self::INVOICE,
        ]);

        $this->notify(key: 'untrusted-key')->assertStatus(400);
        Http::assertSentCount(2);
        $this->notify()->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);

        // Key rotation and disabling new checkouts cannot erase historical promises.
        app(DonationProviderSettings::class)->save($owner, 'lava', false, 'live', ['RUB'], [
            'webhook_key' => 'replacement-lava-webhook-key',
        ]);
        $bonuses = app(DonationBonusSettings::class);
        $bonuses->save(false, [], $bonuses->read()['snapshot'], $owner);
        $this->assertFalse($checkout->available($user, $order));
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        Http::assertSentCount(5);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$order->order_uuid, 'amount' => 2]);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'lava', 'status' => 'credited']);
    }

    public function test_unknown_creation_is_durable_and_authorized_recovery_never_creates_another_invoice(): void
    {
        [$owner, $user, $order] = $this->preparePlayerOrder();
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'status' => Http::response($this->responseBody(array_replace($this->statusData(), ['status' => 'success']))),
        ]);
        $checkout = app(DonationPaymentCheckout::class);
        for ($i = 0; $i < 2; $i++) {
            try {
                $checkout->build($user, $order);
                $this->fail('Uncertain Create was exposed.');
            } catch (LogicException) {
                Http::assertSentCount(1);
            }
        }
        $this->assertDatabaseHas('module_donation_lava_attempts', ['status' => 'create_unknown', 'invoice_id' => null]);
        $this->assertDatabaseCount('module_donation_lava_attempts', 1);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $url = '/admin/extensions/donations/orders/'.$order->order_uuid.'/lava-recovery';
        $this->actingAs($auditor, 'admin')->post($url)->assertForbidden();
        Http::assertSentCount(1);
        $this->actingAs($owner, 'admin')->post($url)->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'status'
            && $request['orderId'] === $order->order_uuid);
        $this->assertDatabaseHas('module_donation_lava_attempts', ['status' => 'confirmed', 'invoice_id' => self::INVOICE]);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$order->order_uuid, 'amount' => 2]);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
    }

    public function test_unknown_creation_recovers_original_open_checkout_without_another_create(): void
    {
        [$owner, $user, $order] = $this->preparePlayerOrder();
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'status' => Http::response($this->responseBody($this->statusData())),
        ]);
        $checkout = app(DonationPaymentCheckout::class);
        try {
            $checkout->build($user, $order);
            $this->fail('Uncertain Create was exposed.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->actingAs($owner, 'admin')->post('/admin/extensions/donations/orders/'.$order->order_uuid.'/lava-recovery')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_lava_attempts', [
            'order_uuid' => $order->order_uuid, 'status' => 'created', 'invoice_id' => self::INVOICE,
            'checkout_url' => self::CHECKOUT,
        ]);
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_pending_credit_is_rechecked_against_api_and_refund_blocks_credit(): void
    {
        [, $user, $order] = $this->preparePlayerOrder();
        Http::fake([
            self::API.'create' => Http::response($this->responseBody($this->createData())),
            self::API.'status' => Http::sequence()
                ->push($this->responseBody($this->statusData()))
                ->push($this->responseBody(array_replace($this->statusData(), ['status' => 'success'])))
                ->push($this->responseBody(array_replace($this->statusData(), ['status' => 'refund']))),
        ]);
        app(DonationPaymentCheckout::class)->build($user, $order);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'lava', 'status' => 'pending']);
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseHas('module_donation_lava_attempts', ['status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'review', 'review_reason' => 'lava_refund_notified']);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(4);
    }

    public function test_admin_test_payment_is_isolated_and_webhook_is_verified_separately(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $other = Admin::factory()->create(['role' => AdminRole::Administrator]);
        config([
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        app(DonationProviderSettings::class)->save($owner, 'lava', false, 'live', [], $this->credentials);
        URL::forceScheme('https');
        $key = (string) Str::uuid();
        $reference = 'lava-test-'.$key;
        $status = array_replace($this->statusData(), ['order_id' => $reference]);
        Http::fake([
            self::API.'create' => Http::response($this->responseBody($this->createData())),
            self::API.'status' => Http::sequence()
                ->push($this->responseBody($status))
                ->push($this->responseBody(array_replace($status, ['status' => 'success'])))
                ->push($this->responseBody(array_replace($status, ['status' => 'success']))),
        ]);
        $path = '/admin/extensions/donations/providers/lava/test';
        $payload = ['request_key' => $key, 'amount' => '10.28'];
        $this->actingAs($auditor, 'admin')->post($path, $payload)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner, 'admin')->post($path, $payload)->assertSessionHasNoErrors();
        $this->post($path, $payload)->assertSessionHasNoErrors();
        $this->post($path, ['request_key' => $key, 'amount' => '11.00'])->assertSessionHasErrors('lava_test');
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_lava_admin_tests', [
            'reference' => $reference, 'admin_id' => $owner->id, 'api_status' => 'created', 'invoice_id' => self::INVOICE,
        ]);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'create'
            && $request['orderId'] === $reference
            && str_contains($request->body(), '"sum":10.28,'));
        $this->actingAs($other, 'admin')->post($path.'/'.$reference.'/refresh')->assertSessionHasErrors('lava_test');
        $this->notify(['order_id' => $reference], key: 'untrusted-key')->assertStatus(400);
        Http::assertSentCount(2);

        $this->actingAs($owner, 'admin')->post($path.'/'.$reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_lava_admin_tests', [
            'reference' => $reference, 'api_status' => 'success', 'webhook_status' => null,
        ]);
        $this->notify(['order_id' => $reference])->assertOk();
        $this->assertDatabaseHas('module_donation_lava_admin_tests', [
            'reference' => $reference, 'api_status' => 'success', 'webhook_status' => 'success',
        ]);
        $this->assertDatabaseCount('module_donation_lava_admin_tests', 1);
        $this->assertDatabaseCount('module_donation_lava_attempts', 0);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'lava', 'enabled' => false]);
        Http::assertSentCount(4);
    }

    public function test_admin_unknown_create_recovers_original_open_invoice_link(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        config(['donation-payments.callbacks_enabled' => true]);
        app(DonationProviderSettings::class)->save($owner, 'lava', false, 'live', [], $this->credentials);
        URL::forceScheme('https');
        $key = (string) Str::uuid();
        $reference = 'lava-test-'.$key;
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'status' => Http::response($this->responseBody(array_replace($this->statusData(), ['order_id' => $reference]))),
        ]);
        $path = '/admin/extensions/donations/providers/lava/test';
        $payload = ['request_key' => $key, 'amount' => '10.28'];
        $this->post($path, $payload)->assertSessionHasErrors('lava_test');
        $this->post($path.'/'.$reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_lava_admin_tests', [
            'reference' => $reference, 'api_status' => 'created', 'invoice_id' => self::INVOICE,
            'checkout_url' => self::CHECKOUT, 'webhook_status' => null,
        ]);
        $this->post($path, $payload)->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_orders', 0);
    }

    public function test_admin_unknown_create_can_only_be_reconciled_without_another_create(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        config(['donation-payments.callbacks_enabled' => true]);
        app(DonationProviderSettings::class)->save($owner, 'lava', false, 'live', [], $this->credentials);
        URL::forceScheme('https');
        $key = (string) Str::uuid();
        $reference = 'lava-test-'.$key;
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'status' => Http::response($this->responseBody(array_replace($this->statusData(), [
                'order_id' => $reference, 'status' => 'expired',
            ]))),
        ]);
        $path = '/admin/extensions/donations/providers/lava/test';
        $payload = ['request_key' => $key, 'amount' => '10.28'];
        $this->post($path, $payload)->assertSessionHasErrors('lava_test');
        $this->assertDatabaseHas('module_donation_lava_admin_tests', ['reference' => $reference, 'api_status' => 'create_unknown']);
        $this->post($path, $payload)->assertSessionHasNoErrors();
        Http::assertSentCount(1);

        $this->put('/admin/extensions/donations/providers/lava', [
            'enabled' => '0', 'mode' => 'live',
            'credentials' => ['shop_id' => '33908637-00e0-4f0d-a27d-d1d87d2f5033'],
        ])->assertSessionHasErrors('provider');
        $this->post($path.'/'.$reference.'/refresh')->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'status'
            && $request['orderId'] === $reference && ! isset($request['invoiceId']));
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_lava_admin_tests', ['reference' => $reference, 'api_status' => 'expired']);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }
}
