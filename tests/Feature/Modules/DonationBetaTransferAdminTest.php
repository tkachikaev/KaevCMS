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
use KaevCMS\Modules\Donations\Services\DonationRates;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationBetaTransferAdminTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://merchant.betatransfer.io/api/';

    private const TABLE = 'module_donation_betatransfer_admin_tests';

    private const PATH = '/admin/extensions/donations/providers/betatransfer';

    private const CREDENTIALS = ['api_key' => 'fixture-token', 'api_secret' => 'fixture-secret'];

    private const ID = '123456789';

    private const URL = 'https://processing.betatransfer.io/pay/123456789';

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
        app(DonationRates::class)->saveRate('EUR', '10.28', true, $this->owner);
        app(DonationRates::class)->saveRate('JPY', '100', true, $this->owner);
        app(DonationProviderSettings::class)->save($this->owner, 'betatransfer', false, 'live', ['EUR', 'JPY'], self::CREDENTIALS);
        config(['donation-payments.callbacks_enabled' => true, 'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        URL::forceRootUrl('https://cms.test');
        URL::forceScheme('https');
        $this->key = (string) Str::uuid();
        $this->reference = 'bttest'.str_replace('-', '', $this->key);
        Http::preventStrayRequests();
    }

    /** @return array<string,string> */
    private function info(string $status = 'pending', string $currency = 'EUR', string $amount = '10.28'): array
    {
        return ['id' => self::ID, 'orderId' => $this->reference, 'type' => 'deposit', 'currency' => $currency,
            'amount' => $amount, 'paidAmount' => $status === 'success' ? $amount : '0', 'orderAmount' => $amount,
            'balanceAmount' => '123.456', 'status' => $status];
    }

    private function start(string $currency = 'EUR', string $amount = '10.28'): \Illuminate\Testing\TestResponse
    {
        return $this->post(self::PATH.'/test', ['request_key' => $this->key, 'currency' => $currency, 'amount' => $amount]);
    }

    private function notify(string $currency = 'EUR', string $amount = '10.28'): \Illuminate\Testing\TestResponse
    {
        $body = http_build_query(['id' => self::ID, 'orderId' => $this->reference, 'amount' => $amount,
            'orderAmount' => $amount, 'currency' => $currency, 'sign' => md5($amount.$this->reference.self::CREDENTIALS['api_secret'])]);

        return $this->call('POST', '/payments/betatransfer/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);
    }

    private function assertIsolated(): void
    {
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('module_donation_payment_preparations', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_real_diagnostic_claim_is_committed_and_webhook_is_separate_from_api(): void
    {
        Http::fake([
            self::API.'payment*' => function (Request $request) {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseHas(self::TABLE, ['reference' => $this->reference, 'api_status' => 'creating']);
                parse_str($request->body(), $form);
                $this->assertSame($this->reference, $form['orderId']);
                $this->assertSame('10.28', $form['amount']);
                $this->assertSame('eur', $form['currency']);
                $this->assertSame('https://cms.test', rtrim($form['urlSuccess'], '/'));

                return Http::response(['status' => 'success', 'id' => self::ID, 'url' => self::URL]);
            },
            self::API.'info*' => Http::sequence()->push($this->info())->push($this->info('success'))->push($this->info('success')),
        ]);
        $this->start()->assertSessionHasNoErrors();
        $this->start()->assertSessionHasNoErrors();
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseHas(self::TABLE, ['payment_id' => self::ID, 'api_status' => 'created', 'webhook_status' => null]);
        $this->post(self::PATH.'/test/'.$this->reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'webhook_status' => null]);
        $this->notify()->assertOk()->assertSeeText('OK');
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'webhook_status' => 'success']);
        Http::assertSentCount(4);
        $this->assertIsolated();
    }

    public function test_lost_create_recovers_in_jpy_without_second_create(): void
    {
        Http::fake([self::API.'payment*' => Http::response('unavailable', 503),
            self::API.'info*' => function (Request $request) {
                parse_str($request->body(), $form);
                if (isset($form['orderId'])) {
                    $this->assertSame($this->reference, $form['orderId']);
                } else {
                    $this->assertSame(self::ID, $form['id']);
                }

                return Http::response($this->info('success', 'JPY', '100.00'));
            }]);
        $this->start('JPY', '100')->assertSessionHasErrors('betatransfer_test');
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'create_unknown', 'currency_code' => 'JPY', 'amount_minor' => 100]);
        $this->start('JPY', '100')->assertSessionHasNoErrors();
        $this->post(self::PATH.'/test/'.$this->reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'payment_id' => self::ID, 'webhook_status' => null]);
        $this->notify('JPY', '100.00')->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'payment_id' => self::ID, 'webhook_status' => 'success']);
        Http::assertSentCount(3);
        $this->assertIsolated();
    }

    public function test_auditor_and_unsupported_or_fractional_currency_cannot_create(): void
    {
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin');
        $this->start()->assertForbidden();
        $this->actingAs($this->owner, 'admin');
        $this->start('USD', '10')->assertSessionHasErrors('betatransfer_test');
        $this->start('JPY', '1.001')->assertSessionHasErrors('betatransfer_test');
        $this->assertDatabaseCount(self::TABLE, 0);
        Http::assertNothingSent();
        $this->assertIsolated();
    }

    public function test_pending_diagnostic_blocks_credential_change_and_other_admin_recovery(): void
    {
        Http::fake([self::API.'payment*' => Http::response(['status' => 'success', 'id' => self::ID, 'url' => self::URL]),
            self::API.'info*' => Http::response($this->info()),
            self::API.'account-info*' => Http::response('unavailable', 503)]);
        $this->start()->assertSessionHasNoErrors();
        try {
            app(DonationProviderSettings::class)->save($this->owner, 'betatransfer', false, 'live', ['EUR', 'JPY'], ['api_secret' => 'replacement']);
            $this->fail('Outstanding diagnostic lost its credential scope.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(self::CREDENTIALS, app(DonationProviderSettings::class)->credentialsForDriver('betatransfer'));
        }
        $other = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $this->actingAs($other, 'admin')->post(self::PATH.'/test/'.$this->reference.'/refresh')->assertForbidden();
        Http::assertSentCount(3);
        $this->assertIsolated();
    }

    public function test_same_token_secret_recovery_keeps_diagnostic_reference(): void
    {
        Http::fake([self::API.'payment*' => Http::response('unavailable', 503),
            self::API.'account-info*' => Http::response(['account' => ['lockAccount' => false, 'lockWithdrawal' => false], 'balance' => ['EUR' => '0.00']])]);
        $this->start()->assertSessionHasErrors('betatransfer_test');
        $settings = app(DonationProviderSettings::class);
        $settings->save($this->owner, 'betatransfer', false, 'live', ['EUR', 'JPY'], ['api_secret' => 'replacement']);
        $this->assertSame('replacement', $settings->credentialsForDriver('betatransfer')['api_secret']);
        $this->assertDatabaseHas(self::TABLE, ['reference' => $this->reference, 'api_status' => 'create_unknown']);
        try {
            $settings->save($this->owner, 'betatransfer', false, 'live', ['EUR', 'JPY'], ['api_key' => 'other-merchant']);
            $this->fail('Outstanding invoice rebound.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(self::CREDENTIALS['api_key'], $settings->credentialsForDriver('betatransfer')['api_key']);
        }
        Http::assertSentCount(2);
        $this->assertIsolated();
    }

    public function test_temporary_verification_can_resolve_to_confirmed_diagnostic(): void
    {
        Http::fake([self::API.'payment*' => Http::response(['status' => 'success', 'id' => self::ID, 'url' => self::URL]),
            self::API.'info*' => Http::sequence()->push($this->info('verification'))->push($this->info('success'))]);
        $this->start()->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'verification', 'confirmed_at' => null]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['api_status' => 'success', 'webhook_status' => 'success']);
        $this->assertIsolated();
    }
}
