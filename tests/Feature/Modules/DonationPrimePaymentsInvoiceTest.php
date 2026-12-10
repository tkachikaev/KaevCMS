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
use Illuminate\Testing\TestResponse;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\DonationLiveActivation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentCheckout;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\PrimePaymentsInvoiceApi;
use KaevCMS\Modules\Donations\Services\PrimePaymentsInvoiceOperations;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationPrimePaymentsInvoiceTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://pay.primepayments.io/API/v2/';

    private const CHECKOUT = 'https://pay.primepayments.io/API/v2//order_page.html?token=fixture';

    /** @var array<string,string> */
    private array $credentials = [
        'project_id' => '12345', 'secret_1' => 'fixture-prime-api', 'secret_2' => 'fixture-prime-hook',
    ];

    private PaymentIntent $intent;

    private DonationPaymentPreparation $preparation;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'primepayments', true, 'live', ['RUB'], $this->credentials);
        config([
            'donation-payments.checkout_enabled' => true,
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        app(DonationLiveActivation::class)->update($owner, 'live', null);
        $user = User::factory()->create(['email' => 'player@example.test', 'email_verified_at' => now()]);
        $order = app(DonationOrders::class)->createDraft($user, 'RUB', 1, (string) Str::uuid());
        $this->preparation = app(DonationPaymentPreparations::class)->prepare($user, $order->order_uuid, 'primepayments');
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2, '', '');
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function paymentStatusData(array $changes = []): array
    {
        return ['status' => 'OK', 'result' => array_replace([
            'order_id' => '7654321', 'innerID' => $this->intent->orderUuid,
            'sum' => '10.28', 'pay_status' => '0',
        ], $changes)];
    }

    public function test_create_claim_precedes_http_and_replay_never_creates_a_second_invoice(): void
    {
        Http::fake(function (Request $request) {
            $this->assertSame(self::API, $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            if ($request['action'] === 'initPayment') {
                $this->assertDatabaseHas('module_donation_primepayments_attempts', [
                    'order_uuid' => $this->intent->orderUuid, 'status' => 'creating',
                    'amount_minor' => 1028, 'currency_code' => 'RUB',
                ]);
                $this->assertSame('10.28', $request['sum']);
                $this->assertSame('player@example.test', $request['email']);
                $this->assertSame('RUB', $request['currency']);
                $this->assertSame($this->intent->orderUuid, $request['innerID']);
                $this->assertSame(md5('fixture-prime-apiinitPayment1234510.28RUB'.$this->intent->orderUuid.'player@example.test'), $request['sign']);
                $this->assertFalse(isset($request['directPay']));
                $this->assertFalse(isset($request['secret_1']));

                return Http::response(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321]);
            }
            $this->assertSame('getOrderInfo', $request['action']);
            $this->assertSame('7654321', $request['orderID']);
            $this->assertSame(md5('fixture-prime-apigetOrderInfo123457654321'), $request['sign']);
            $this->assertDatabaseHas('module_donation_primepayments_attempts', [
                'provider_order_id' => '7654321', 'status' => 'created_unverified',
            ]);

            return Http::response($this->paymentStatusData());
        });
        $service = app(PrimePaymentsInvoiceOperations::class);
        $this->assertSame(self::CHECKOUT, $service->create($this->preparation, $this->intent, $this->credentials)->redirectUrl);
        $this->assertSame(self::CHECKOUT, $service->create($this->preparation, $this->intent, $this->credentials)->redirectUrl);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['status' => 'created', 'provider_order_id' => '7654321']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_public_checkout_and_signed_create_allow_documented_currencyless_status(): void
    {
        $order = $this->preparation->order;
        $user = User::query()->findOrFail($order->user_id);
        $checkout = app(DonationPaymentCheckout::class);
        Http::fake([self::API => Http::sequence()
            ->push(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321])
            ->push($this->paymentStatusData())
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'USD']))
            ->push($this->paymentStatusData(['pay_status' => '1']))
            ->push($this->paymentStatusData(['pay_status' => '1']))]);

        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_primepayments_attempts', [
            'provider_order_id' => '7654321', 'signed_create_confirmed' => true, 'status' => 'created',
        ]);
        $this->notify()->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationProviderSettings::class)->save($owner, 'primepayments', false, 'live', ['RUB'], []);
        $this->assertFalse($checkout->available($user, $order));
        // Switching off new payments never drops already issued payment evidence.
        $this->notify()->assertOk()->assertSeeText('OK');
        $this->notify()->assertOk();
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        Http::assertSentCount(5);
    }

    public function test_uncertain_create_is_durable_and_not_retried(): void
    {
        Http::fake([self::API => Http::response('unavailable', 503)]);
        $service = app(PrimePaymentsInvoiceOperations::class);
        try {
            $service->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('Unknown Create result was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_primepayments_attempts', [
                'status' => 'create_unknown', 'provider_order_id' => null,
            ]);
        }
        try {
            $service->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('Unknown Create was retried.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_failed_lookup_keeps_original_provider_id_and_blocks_another_create(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321])
            ->push($this->paymentStatusData(['sum' => '10.29']))]);
        $service = app(PrimePaymentsInvoiceOperations::class);
        try {
            $service->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('Mismatched invoice was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_primepayments_attempts', [
                'status' => 'created_unverified', 'provider_order_id' => '7654321',
            ]);
        }
        try {
            $service->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('Unverified invoice was retried.');
        } catch (LogicException) {
            Http::assertSentCount(2);
        }
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_unsafe_checkout_url_is_not_exposed_and_missing_currency_is_not_proof(): void
    {
        foreach ([
            'http://pay.primepayments.io/API/v2/order_page.html',
            'https://pay.primepayments.io.evil.test/API/v2/order_page.html',
            'https://pay.primepayments.io/API/v2/../redirect',
            'https://pay.primepayments.io/API/v2/%2e%2e/redirect',
            'https://pay.primepayments.io/API/v2/order_page.html%0a',
        ] as $url) {
            $this->assertFalse(PrimePaymentsInvoiceApi::validCheckoutUrl($url));
        }
        Http::fake([self::API => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData(['currency' => 'USD']))]);
        $api = app(PrimePaymentsInvoiceApi::class);
        $this->assertFalse($api->lookup('7654321', $this->intent->orderUuid, 1028, $this->credentials, 'RUB')['currency_confirmed']);
        $this->expectException(RuntimeException::class);
        $api->lookup('7654321', $this->intent->orderUuid, 1028, $this->credentials, 'RUB');
    }

    private function bindInvoice(): void
    {
        DB::table('module_donation_primepayments_attempts')->insert([
            'preparation_id' => $this->preparation->id, 'order_uuid' => $this->intent->orderUuid,
            'project_id' => '12345', 'amount_minor' => 1028, 'currency_code' => 'RUB',
            'status' => 'created', 'provider_order_id' => '7654321',
            'checkout_url' => self::CHECKOUT, 'checkout_until' => now()->addMinutes(30),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string,string> $changes */
    private function notify(array $changes = [], ?string $key = null, string $suffix = ''): TestResponse
    {
        $fields = array_replace([
            'action' => 'order_payed', 'project' => '12345', 'orderID' => '7654321',
            'payWay' => '1', 'innerID' => $this->intent->orderUuid, 'sum' => '10.28',
            'currency' => 'RUB', 'webmaster_profit' => '9.00',
        ], $changes);
        $fields['sign'] = md5(($key ?? $this->credentials['secret_2']).$fields['orderID'].$fields['payWay'].$fields['innerID'].$fields['sum'].$fields['webmaster_profit']);

        return $this->call('POST', '/payments/primepayments/notify', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], http_build_query($fields, '', '&', PHP_QUERY_RFC3986).$suffix);
    }

    public function test_signed_notification_requires_original_invoice_and_independent_currency_proof(): void
    {
        $this->bindInvoice();
        Http::fake([self::API => Http::sequence()
            ->push($this->paymentStatusData(['pay_status' => '1']))
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))]);

        $this->notify(key: 'wrong-secret')->assertStatus(400);
        $this->notify(['orderID' => '7654322'])->assertStatus(400);
        $this->notify(['sum' => '10.29'])->assertStatus(400);
        $this->notify(['currency' => 'USD'])->assertStatus(400);
        $this->notify(suffix: '&sum=10.28')->assertStatus(400);
        Http::assertNothingSent();

        $this->notify()->assertStatus(503);
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['status' => 'currency_unverified']);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);

        $this->notify()->assertOk()->assertSeeText('OK');
        $this->notify()->assertOk();
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$this->intent->orderUuid, 'amount' => 1]);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'primepayments', 'status' => 'credited']);
        Http::assertSentCount(3);
    }

    public function test_pending_credit_is_rechecked_and_refund_blocks_wallet_credit(): void
    {
        $this->bindInvoice();
        Http::fake([self::API => Http::sequence()
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))
            ->push($this->paymentStatusData(['pay_status' => '3', 'currency' => 'RUB']))]);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'primepayments', 'status' => 'pending']);
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_code' => 'primepayments', 'status' => 'review', 'review_reason' => 'primepayments_refund_notified',
        ]);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(2);
    }

    public function test_unknown_invoice_cannot_be_bound_from_callback(): void
    {
        $this->bindInvoice();
        DB::table('module_donation_primepayments_attempts')->update(['provider_order_id' => null, 'status' => 'create_unknown']);
        Http::fake([]);
        $this->notify()->assertStatus(400);
        Http::assertNothingSent();
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['provider_order_id' => null, 'status' => 'create_unknown']);
    }

    public function test_admin_recovery_requires_manage_access_and_uses_original_provider_id(): void
    {
        $this->bindInvoice();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $url = '/admin/extensions/donations/orders/'.$this->intent->orderUuid.'/primepayments-recovery';
        Http::fake([self::API => Http::response($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))]);
        $this->actingAs($auditor, 'admin')->post($url)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner, 'admin')->post($url)->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $request): bool => $request['action'] === 'getOrderInfo' && $request['orderID'] === '7654321');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_admin_recovers_unknown_player_invoice_only_after_authenticated_lookup(): void
    {
        $this->bindInvoice();
        DB::table('module_donation_primepayments_attempts')->update([
            'provider_order_id' => null, 'checkout_url' => null, 'status' => 'create_unknown',
        ]);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $url = '/admin/extensions/donations/orders/'.$this->intent->orderUuid.'/primepayments-recovery';
        $fields = ['provider_order_id' => '7654321'];
        Http::fake([self::API => Http::sequence()
            ->push($this->paymentStatusData(['innerID' => 'unrelated']))
            ->push($this->paymentStatusData(['pay_status' => '1']))
            ->push($this->paymentStatusData(['pay_status' => '1']))
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))]);

        $this->actingAs($auditor, 'admin')->post($url, $fields)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner, 'admin')->post($url, $fields)->assertSessionHasErrors('primepayments_recovery');
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['status' => 'create_unknown', 'provider_order_id' => null]);
        $this->post($url, $fields)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_primepayments_attempts', [
            'status' => 'currency_unverified', 'provider_order_id' => '7654321', 'checkout_url' => null,
        ]);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->post($url, ['provider_order_id' => '7654322'])->assertSessionHasErrors('primepayments_recovery');
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request): bool => $request['action'] !== 'getOrderInfo');
    }

    public function test_documented_minimum_rejection_does_not_hold_player_credentials_hostage(): void
    {
        Http::fake([self::API => Http::response(['status' => 'ERROR', 'result' => 'Minimal amount: 50 RUB'])]);
        $service = app(PrimePaymentsInvoiceOperations::class);
        try {
            $service->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('Rejected Create was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_primepayments_attempts', ['status' => 'create_rejected', 'provider_order_id' => null]);
        }
        try {
            $service->create($this->preparation, $this->intent, $this->credentials);
            $this->fail('Rejected Create was repeated.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        $new = array_replace($this->credentials, ['secret_1' => 'rotated-fixture-key']);
        app(DonationProviderSettings::class)->save($owner, 'primepayments', false, 'live', ['RUB'], $new);
        $this->assertSame($new, app(DonationProviderSettings::class)->credentialsForDriver('primepayments'));
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    /** @return array<string,array{string}> */
    public static function nonRubCurrencies(): array
    {
        return [
            'USD' => ['USD'],
            'EUR' => ['EUR'],
            'UAH' => ['UAH'],
        ];
    }

    #[DataProvider('nonRubCurrencies')]
    public function test_non_rub_invoices_use_the_original_currency_in_create_and_lookup(string $currency): void
    {
        $api = app(PrimePaymentsInvoiceApi::class);
        $intent = new PaymentIntent((string) Str::uuid(), 1, $currency, 1028, 2, '', '');
        Http::fake(function (Request $request) use ($intent, $currency) {
            if ($request['action'] === 'initPayment') {
                $this->assertSame($currency, $request['currency']);
                $this->assertSame(md5('fixture-prime-apiinitPayment1234510.28'.$currency.$intent->orderUuid.'player@example.test'), $request['sign']);

                return Http::response(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321]);
            }

            return Http::response(['status' => 'OK', 'result' => ['order_id' => '7654321',
                'innerID' => $intent->orderUuid, 'sum' => '10.28', 'currency' => $currency, 'pay_status' => '1']]);
        });
        $this->assertSame('7654321', $api->initPayment($intent, $this->credentials, 'player@example.test')['id']);
        $this->assertTrue($api->lookup('7654321', $intent->orderUuid, 1028, $this->credentials, $currency)['currency_confirmed']);
    }

    public function test_non_rub_lookup_rejects_an_explicit_wrong_currency(): void
    {
        Http::fake([self::API => Http::response($this->paymentStatusData(['currency' => 'RUB', 'pay_status' => '1']))]);
        $this->expectException(RuntimeException::class);
        app(PrimePaymentsInvoiceApi::class)->lookup('7654321', $this->intent->orderUuid, 1028, $this->credentials, 'EUR');
    }

    public function test_eur_checkout_and_wallet_settlement_without_test_payment(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationRates::class)->saveRate('EUR', '10.28', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'primepayments', true, 'live', ['RUB', 'EUR'], $this->credentials);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $order = app(DonationOrders::class)->createDraft($user, 'EUR', 1, (string) Str::uuid());
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'EUR', 1028, 2, '', '');
        $preparation = app(DonationPaymentPreparations::class)->prepare($user, $order->order_uuid, 'primepayments');
        $this->assertSame('EUR', $preparation->currency_code);
        $this->assertContains('primepayments', array_column(app(DonationPaymentPreparations::class)->available('EUR'), 'code'));
        Http::fake([self::API => Http::sequence()
            ->push(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321])
            ->push($this->paymentStatusData())
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))
            ->push($this->paymentStatusData(['pay_status' => '1']))
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'EUR']))]);
        $checkout = app(DonationPaymentCheckout::class);
        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        $this->assertSame(self::CHECKOUT, $checkout->build($user, $order)->redirectUrl);
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['order_uuid' => $order->order_uuid,
            'currency_code' => 'EUR', 'signed_create_confirmed' => true]);
        $this->notify(['currency' => 'RUB'])->assertStatus(400);
        $this->notify(['currency' => 'EUR'])->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->notify(['currency' => 'EUR'])->assertOk();
        $this->notify(['currency' => 'EUR'])->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'primepayments',
            'currency_code' => 'EUR', 'status' => 'credited']);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_primepayments_admin_tests', 0);
        Http::assertSentCount(5);
    }
}
