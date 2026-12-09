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
use KaevCMS\Modules\Donations\Services\PrimePaymentsInvoiceApi;
use KaevCMS\Modules\Donations\Services\PrimePaymentsInvoiceOperations;
use LogicException;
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
        app(DonationProviderSettings::class)->save($owner, 'primepayments', false, 'live', ['RUB'], $this->credentials);
        config([
            'donation-payments.checkout_enabled' => true,
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        // Exercise the internal engine only, with disposable synthetic state.
        // The actual A2 provider remains non-routable and refuses activation.
        DB::table('module_donation_provider_settings')->where('provider_code', 'primepayments')->update(['enabled' => true]);
        DB::table('module_donation_live_settings')->where('id', 1)->update(['mode' => 'live']);
        $user = User::factory()->create(['email' => 'player@example.test', 'email_verified_at' => now()]);
        $order = app(DonationOrders::class)->createDraft($user, 'RUB', 1, (string) Str::uuid());
        $this->preparation = new DonationPaymentPreparation;
        $this->preparation->forceFill([
            'order_id' => $order->id, 'provider_code' => 'primepayments', 'mode' => 'live',
            'checkout_method' => 'GET', 'provider_label' => $order->order_uuid,
            'payer_amount_minor' => $order->total_minor, 'currency_code' => 'RUB',
        ])->save();
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2, '', '');
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function status(array $changes = []): array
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

            return Http::response($this->status());
        });
        $service = app(PrimePaymentsInvoiceOperations::class);
        $this->assertSame(self::CHECKOUT, $service->create($this->preparation, $this->intent, $this->credentials)->redirectUrl);
        $this->assertSame(self::CHECKOUT, $service->create($this->preparation, $this->intent, $this->credentials)->redirectUrl);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_primepayments_attempts', ['status' => 'created', 'provider_order_id' => '7654321']);
        $this->assertDatabaseCount('wallet_entries', 0);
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
            ->push($this->status(['sum' => '10.29']))]);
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
        Http::fake([self::API => Http::sequence()->push($this->status())->push($this->status(['currency' => 'USD']))]);
        $api = app(PrimePaymentsInvoiceApi::class);
        $this->assertFalse($api->lookup('7654321', $this->intent->orderUuid, 1028, $this->credentials)['currency_confirmed']);
        $this->expectException(RuntimeException::class);
        $api->lookup('7654321', $this->intent->orderUuid, 1028, $this->credentials);
    }
}
