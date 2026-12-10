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
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationLiveActivation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentCheckout;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\EnotInvoiceApi;
use KaevCMS\Modules\Donations\Services\EnotInvoiceOperations;
use KaevCMS\Modules\Donations\Services\EnotPaymentVerification;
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

    private Admin $owner;

    private DonationPaymentPreparation $preparation;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $this->owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $this->owner);
        config([
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'donation-payments.bonus_quotes_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        app(DonationProviderSettings::class)->save($this->owner, 'enot', false, 'live', ['RUB'], $this->credentials);
        $bonuses = app(DonationBonusSettings::class);
        $bonuses->save(true, [['currency' => 'RUB', 'threshold' => '10.28', 'percent' => '100']],
            $bonuses->read()['snapshot'], $this->owner);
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

    /** Existing durable claim, as if a worker completed or lost its Create request. */
    private function existingAttempt(bool $unknown = false): void
    {
        DB::table('module_donation_enot_attempts')->insert([
            'preparation_id' => $this->preparation->id, 'order_uuid' => $this->intent->orderUuid,
            'shop_id' => $this->credentials['shop_id'], 'amount_minor' => 1028, 'currency_code' => 'RUB',
            'status' => $unknown ? 'create_unknown' : 'created',
            'invoice_id' => $unknown ? null : self::INVOICE,
            'checkout_url' => $unknown ? null : self::URL,
            'checkout_until' => now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fakePaidLookup(string $status = 'success', string $amount = '10.28'): void
    {
        Http::fake(['https://api.enot.io/invoice/info*' => Http::response([
            'status' => 200, 'status_check' => true, 'data' => [
                'invoice_id' => self::INVOICE, 'order_id' => $this->intent->orderUuid,
                'shop_id' => $this->credentials['shop_id'], 'status' => $status,
                'invoice_amount' => $amount, 'currency' => 'RUB',
            ],
        ])]);
    }

    /** @param array<string,mixed> $overrides */
    private function notify(array $overrides = [], bool $forged = false): TestResponse
    {
        $body = [
            'invoice_id' => self::INVOICE, 'status' => 'success', 'amount' => '10.28',
            'currency' => 'RUB', 'order_id' => $this->intent->orderUuid, 'type' => 1, 'code' => 1,
            'credited' => '9.00', 'custom_fields' => (object) [],
        ];
        $body = array_replace($body, $overrides);
        $sorted = $body;
        ksort($sorted, SORT_STRING);
        $signature = hash_hmac('sha256', json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $forged ? 'untrusted-key' : $this->credentials['webhook_key']);

        return $this->call('POST', '/payments/enot/notify', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_API_SHA256_SIGNATURE' => $signature,
        ], json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function test_admin_connection_check_is_read_only_and_reports_enabled_supported_currencies(): void
    {
        $endpoint = 'https://api.enot.io/shops/'.$this->credentials['shop_id'].'/payment-tariffs';
        Http::fake([$endpoint => Http::response([
            'status' => 200, 'status_check' => true, 'data' => ['tariffs' => [
                ['currency' => 'RUB', 'status' => 'enabled'],
                ['currency' => 'USD', 'status' => 'disabled'],
                ['currency' => 'RUB', 'status' => 'enabled'],
            ]],
        ])]);
        $this->actingAs($this->owner, 'admin')->post('/admin/extensions/donations/providers/enot/check')
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('enot_check');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === $endpoint && $request->hasHeader('x-api-key', 'fake-api-key'));
        $this->assertDatabaseCount('module_donation_enot_admin_tests', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Auditor]), 'admin')
            ->post('/admin/extensions/donations/providers/enot/check')->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_admin_test_invoice_replay_and_signed_success_never_create_player_credit(): void
    {
        $key = (string) Str::uuid();
        $reference = 'enot-test-'.$key;
        $data = ['invoice_id' => self::INVOICE, 'order_id' => $reference,
            'shop_id' => $this->credentials['shop_id'], 'invoice_amount' => '10.28', 'currency' => 'RUB'];
        Http::fake([
            'https://api.enot.io/invoice/create' => Http::response([
                'status' => 200, 'status_check' => true,
                'data' => ['id' => self::INVOICE, 'url' => self::URL, 'amount' => '10.28', 'currency' => 'RUB'],
            ]),
            'https://api.enot.io/invoice/info*' => Http::sequence()
                ->push(['status' => 200, 'status_check' => true, 'data' => [...$data, 'status' => 'created']])
                ->push(['status' => 200, 'status_check' => true, 'data' => [...$data, 'status' => 'success']])
                ->push(['status' => 200, 'status_check' => true, 'data' => [...$data, 'status' => 'success']]),
        ]);
        URL::forceScheme('https');
        $this->actingAs($this->owner, 'admin');
        $path = '/admin/extensions/donations/providers/enot/test';
        $this->post($path, ['request_key' => $key, 'amount' => '10.28'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path, ['request_key' => $key, 'amount' => '10.28'])->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_enot_admin_tests', ['reference' => $reference, 'api_status' => 'created']);
        $this->notify(['order_id' => $reference], forged: true)->assertStatus(400);
        Http::assertSentCount(2);
        $this->post($path.'/'.$reference.'/refresh')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_enot_admin_tests', [
            'reference' => $reference, 'api_status' => 'success', 'webhook_status' => null,
        ]);
        $this->notify(['order_id' => $reference])->assertOk();
        $this->assertDatabaseHas('module_donation_enot_admin_tests', [
            'reference' => $reference, 'api_status' => 'success', 'webhook_status' => 'success',
        ]);
        $this->assertDatabaseCount('module_donation_enot_admin_tests', 1);
        $this->assertDatabaseCount('module_donation_orders', 1);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'enot', 'enabled' => false]);
        Http::assertSentCount(4);
    }

    public function test_signed_success_requires_api_proof_and_credits_the_original_bonus_only_once(): void
    {
        $this->existingAttempt();
        $this->fakePaidLookup();
        // Rotated key is eligible only for already prepared orders; disabled
        // provider settings do not discard previously promised payments.
        app(DonationProviderSettings::class)->save($this->owner, 'enot', false, 'live', ['RUB'], [
            'webhook_key' => 'rotated-webhook-key',
        ]);
        $bonuses = app(DonationBonusSettings::class);
        $bonuses->save(false, [], $bonuses->read()['snapshot'], $this->owner);
        $this->notify(forged: true)->assertStatus(400);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertNothingSent();
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$this->intent->orderUuid, 'amount' => 2]);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_code' => 'enot', 'provider_payment_id' => self::INVOICE, 'status' => 'credited',
        ]);
        // A subsequent refund must not remove the credited coins.
        $this->notify(['status' => 'refund', 'type' => 2, 'code' => 20, 'refund_amount' => '10.28'])->assertOk();
        $this->assertDatabaseHas('module_donation_enot_attempts', ['status' => 'refund_notified']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_expired_invoice_is_closed_by_api_without_credit_or_recreation(): void
    {
        $this->existingAttempt(true);
        $this->fakePaidLookup('expired');
        $this->assertSame('unpaid', app(EnotPaymentVerification::class)->recover($this->intent->orderUuid));
        $this->assertDatabaseHas('module_donation_enot_attempts', ['status' => 'closed', 'invoice_id' => self::INVOICE]);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->activate();
        $this->expectException(LogicException::class);
        try {
            app(EnotInvoiceOperations::class)->create($this->preparation, $this->intent, $this->credentials);
        } finally {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        }
    }

    public function test_signed_notification_with_wrong_api_amount_never_credits(): void
    {
        $this->existingAttempt();
        $this->fakePaidLookup('success', '10.29');
        $this->notify()->assertStatus(503);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_lost_create_and_webhook_are_recovered_by_order_id_without_another_post(): void
    {
        $this->existingAttempt(true);
        $this->fakePaidLookup();
        $service = app(EnotPaymentVerification::class);
        $this->assertSame('credited', $service->recover($this->intent->orderUuid));
        $this->notify()->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), 'order_id='.$this->intent->orderUuid));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        $this->assertDatabaseHas('module_donation_enot_attempts', ['invoice_id' => self::INVOICE, 'status' => 'confirmed']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_refund_stops_pending_credit_even_after_the_credit_guard_reopens(): void
    {
        $this->existingAttempt();
        $this->fakePaidLookup();
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'pending']);
        $this->notify(['status' => 'refund', 'type' => 2, 'code' => 20, 'refund_amount' => '10.28'])->assertOk();
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'review', 'review_reason' => 'enot_refund_notified']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_pending_credit_rechecks_current_api_status_without_a_refund_webhook(): void
    {
        $this->existingAttempt();
        $status = 'success';
        Http::fake(['https://api.enot.io/invoice/info*' => function () use (&$status) {
            return Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'invoice_id' => self::INVOICE, 'order_id' => $this->intent->orderUuid,
                    'shop_id' => $this->credentials['shop_id'], 'status' => $status,
                    'invoice_amount' => '10.28', 'currency' => 'RUB',
                ],
            ]);
        }]);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'pending']);

        $status = 'refund';
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseHas('module_donation_enot_attempts', ['status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'review', 'review_reason' => 'enot_refund_notified']);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(2);
    }

    private function activate(): void
    {
        $this->actingAs($this->owner, 'admin');
        app(DonationProviderSettings::class)->save($this->owner, 'enot', true, 'live', ['RUB']);
        app(DonationLiveActivation::class)->update($this->owner, 'live', null);
        config(['donation-payments.checkout_enabled' => true]);
        URL::forceScheme('https');
    }

    public function test_create_checks_exact_terms_and_reuses_the_committed_invoice(): void
    {
        $this->activate();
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
        $checkout = app(DonationPaymentCheckout::class);
        $order = $this->preparation->order()->firstOrFail();
        $user = User::query()->findOrFail($order->user_id);
        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        $first = $checkout->build($user, $order);
        $second = $checkout->build($user, $order);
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
        app(DonationProviderSettings::class)->save($this->owner, 'enot', false, 'live', ['RUB']);
        $this->assertFalse($checkout->available($user, $order));
        $this->expectException(LogicException::class);
        try {
            $checkout->build($user, $order);
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_non_ruble_checkout_uses_the_authenticated_invoice_amount(): void
    {
        $intent = new PaymentIntent($this->intent->orderUuid, 1, 'USD', 1028, 2,
            $this->intent->notificationUrl, $this->intent->returnUrl);
        Http::fake([
            'https://api.enot.io/invoice/create' => Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'id' => self::INVOICE, 'url' => self::URL, 'amount' => '999.25', 'currency' => 'USD',
                ],
            ]),
            'https://api.enot.io/invoice/info*' => Http::response([
                'status' => 200, 'status_check' => true, 'data' => [
                    'invoice_id' => self::INVOICE, 'order_id' => $intent->orderUuid,
                    'shop_id' => $this->credentials['shop_id'], 'status' => 'created',
                    'invoice_amount' => '10.28', 'currency' => 'USD',
                ],
            ]),
        ]);

        $invoice = app(EnotInvoiceApi::class)->createInvoice($intent, $this->credentials, 30);
        $this->assertSame(['id' => self::INVOICE, 'url' => self::URL], $invoice);
        Http::assertSentCount(2);
    }

    public function test_unknown_creation_cannot_send_a_second_post(): void
    {
        $this->activate();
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
        $this->activate();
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
