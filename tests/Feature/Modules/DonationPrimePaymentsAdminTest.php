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
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationPrimePaymentsAdminTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://pay.primepayments.io/API/v2/';

    private const CHECKOUT = 'https://pay.primepayments.io/API/v2//order_page.html?token=fixture';

    private const PATH = '/admin/extensions/donations/providers/primepayments/test';

    /** @var array<string,string> */
    private array $credentials = [
        'project_id' => '12345', 'secret_1' => 'fixture-prime-api', 'secret_2' => 'fixture-prime-hook',
    ];

    private Admin $owner;

    private string $key;

    private string $reference;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->owner = Admin::factory()->create(['role' => AdminRole::Owner, 'email' => 'merchant@example.test']);
        $this->actingAs($this->owner, 'admin');
        app(DonationProviderSettings::class)->save($this->owner, 'primepayments', false, 'live', ['RUB'], $this->credentials);
        config(['donation-payments.callbacks_enabled' => true]);
        URL::forceRootUrl('https://cms.example.test');
        URL::forceScheme('https');
        $this->key = (string) Str::uuid();
        $this->reference = 'primepayments-test-'.$this->key;
        Http::preventStrayRequests();
    }

    /** @param array<string,string> $changes
     * @return array<string,mixed>
     */
    private function paymentStatusData(array $changes = []): array
    {
        return ['status' => 'OK', 'result' => array_replace([
            'order_id' => '7654321', 'innerID' => $this->reference, 'sum' => '10.28', 'pay_status' => '0',
        ], $changes)];
    }

    /** @return array<string,string> */
    private function form(): array
    {
        return ['request_key' => $this->key, 'amount' => '10.28', 'currency' => 'RUB'];
    }

    private function assertIsolated(): void
    {
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('module_donation_payment_preparations', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_admin_test_isolated_signed_and_replayed_without_second_create(): void
    {
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post(self::PATH, $this->form())->assertForbidden();
        Http::fake(function (Request $request) {
            $this->assertSame(self::API, $request->url());
            $this->assertSame(0, DB::transactionLevel());
            if ($request['action'] === 'initPayment') {
                $this->assertDatabaseHas('module_donation_primepayments_admin_tests', [
                    'reference' => $this->reference, 'api_status' => 'creating', 'amount_minor' => 1028,
                ]);
                $this->assertSame($this->reference, $request['innerID']);
                $this->assertSame('merchant@example.test', $request['email']);
                $this->assertSame('RUB', $request['currency']);
                $this->assertSame('10.28', $request['sum']);
                $this->assertSame('1', $request['needFailNotice']);
                $this->assertSame(md5('fixture-prime-apiinitPayment1234510.28RUB'.$this->reference.'merchant@example.test'), $request['sign']);

                return Http::response(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321]);
            }
            $this->assertSame('getOrderInfo', $request['action']);
            $this->assertSame('7654321', $request['orderID']);
            $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['provider_order_id' => '7654321']);

            return Http::response($this->paymentStatusData());
        });
        $this->actingAs($this->owner, 'admin')->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $this->post(self::PATH, array_replace($this->form(), ['amount' => '11.00']))->assertSessionHasErrors('primepayments_test');
        $other = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $this->actingAs($other, 'admin')->post(self::PATH.'/'.$this->reference.'/refresh')->assertSessionHasErrors('primepayments_test');
        $this->post(self::PATH, $this->form())->assertSessionHasErrors('primepayments_test');
        Http::assertSentCount(2);
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', [
            'reference' => $this->reference, 'api_status' => 'created', 'checkout_url' => self::CHECKOUT, 'webhook_status' => null,
        ]);
        $this->assertIsolated();
    }

    public function test_api_and_webhook_are_separate_and_signed_create_confirms_currency(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321])
            ->push($this->paymentStatusData())
            ->push($this->paymentStatusData(['pay_status' => '1']))
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))
            ->push($this->paymentStatusData(['pay_status' => '3', 'currency' => 'RUB']))]);
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $fields = [
            'action' => 'order_payed', 'project' => '12345', 'orderID' => '7654321',
            'payWay' => '1', 'innerID' => $this->reference, 'sum' => '10.28',
            'currency' => 'RUB', 'webmaster_profit' => '9.00',
        ];
        $fields['sign'] = str_repeat('0', 32);
        $this->call('POST', '/payments/primepayments/notify', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], http_build_query($fields))->assertStatus(400);
        Http::assertSentCount(2);
        $fields['sign'] = md5('fixture-prime-hook76543211'.$this->reference.'10.289.00');
        $this->call('POST', '/payments/primepayments/notify', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], http_build_query($fields))->assertOk()->assertSeeText('OK');
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', [
            'api_status' => 'success', 'webhook_status' => 'success', 'signed_create_confirmed' => true,
        ]);
        $url = self::PATH.'/'.$this->reference.'/refresh';
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['api_status' => 'success', 'webhook_status' => 'success']);
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['api_status' => 'refund', 'webhook_status' => 'success']);
        $this->assertIsolated();
    }

    public function test_unknown_create_recovers_only_authentic_original_id_without_another_create(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push('unavailable', 503)
            ->push($this->paymentStatusData(['innerID' => 'unrelated']))
            ->push($this->paymentStatusData(['pay_status' => '1', 'currency' => 'RUB']))]);
        $this->post(self::PATH, $this->form())->assertSessionHasErrors('primepayments_test');
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['api_status' => 'create_unknown', 'provider_order_id' => null]);
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        $url = self::PATH.'/'.$this->reference.'/refresh';
        $this->post($url)->assertSessionHasErrors('primepayments_test');
        $this->post($url, ['provider_order_id' => '7654321'])->assertSessionHasErrors('primepayments_test');
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['api_status' => 'create_unknown', 'provider_order_id' => null]);
        $this->post($url, ['provider_order_id' => '7654321'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', [
            'api_status' => 'success', 'provider_order_id' => '7654321', 'checkout_url' => null,
        ]);
        $this->post($url, ['provider_order_id' => '7654322'])->assertSessionHasErrors('primepayments_test');
        Http::assertSentCount(3);
        $this->assertIsolated();
    }

    public function test_documented_minimum_rejection_allows_rotation_but_uncertain_create_blocks_it(): void
    {
        Http::fake([self::API => Http::sequence()
            ->push(['status' => 'ERROR', 'result' => 'Minimal amount: 50 RUB'])
            ->push(['status' => 'ERROR', 'result' => 'Unclassified provider error'])]);
        $this->post(self::PATH, $this->form())->assertSessionHasErrors('primepayments_test');
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', [
            'reference' => $this->reference, 'api_status' => 'create_rejected', 'provider_order_id' => null,
        ]);
        $this->post(self::PATH, $this->form())->assertSessionHasNoErrors();
        Http::assertSentCount(1);

        $settings = app(DonationProviderSettings::class);
        $new = array_replace($this->credentials, ['secret_1' => 'rotated-fixture-key']);
        $settings->save($this->owner, 'primepayments', false, 'live', ['RUB'], $new);
        $this->assertSame($new, $settings->credentialsForDriver('primepayments'));

        $this->post(self::PATH, ['request_key' => (string) Str::uuid(), 'amount' => '10.28'])->assertSessionHasErrors('primepayments_test');
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['api_status' => 'create_unknown']);
        try {
            $settings->save($this->owner, 'primepayments', false, 'live', ['RUB'], $this->credentials);
            $this->fail('Uncertain Create allowed credential rotation.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($new, $settings->credentialsForDriver('primepayments'));
        }
        Http::assertSentCount(2);
        $this->assertIsolated();
    }

    public function test_eur_diagnostic_persists_original_currency_and_never_credits_wallet(): void
    {
        app(DonationProviderSettings::class)->save($this->owner, 'primepayments', false, 'live', ['RUB', 'EUR'], $this->credentials);
        Http::fake(function (Request $request) {
            if ($request['action'] === 'initPayment') {
                $this->assertSame('EUR', $request['currency']);
                $this->assertSame(md5('fixture-prime-apiinitPayment1234510.28EUR'.$this->reference.'merchant@example.test'), $request['sign']);

                return Http::response(['status' => 'OK', 'result' => self::CHECKOUT, 'order_id' => 7654321]);
            }

            return Http::response($this->paymentStatusData(['currency' => 'EUR']));
        });
        $this->post(self::PATH, array_replace($this->form(), ['currency' => 'EUR']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_primepayments_admin_tests', ['reference' => $this->reference,
            'currency_code' => 'EUR', 'amount_minor' => 1028, 'api_status' => 'created']);
        Http::assertSentCount(2);
        $this->assertIsolated();
    }
}
