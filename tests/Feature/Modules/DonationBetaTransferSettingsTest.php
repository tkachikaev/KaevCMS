<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationBetaTransferSettingsTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://merchant.betatransfer.io/api/account-info';

    private const PATH = '/admin/extensions/donations/providers/betatransfer';

    private const CREDENTIALS = ['api_key' => 'fixture-public-key', 'api_secret' => 'fixture-private-key'];

    private Admin $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($this->owner, 'admin');
        Http::preventStrayRequests();
        app(DonationRates::class)->saveRate('RUB', '10', true, $this->owner);
    }

    public function test_credentials_are_encrypted_and_checkout_can_be_enabled_without_diagnostics(): void
    {
        $this->get('/admin/extensions/donations/providers')->assertOk()->assertSee('BetaTransfer');
        $this->put(self::PATH, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => self::CREDENTIALS])
            ->assertSessionHasNoErrors();
        $settings = app(DonationProviderSettings::class);
        $this->assertSame(self::CREDENTIALS, $settings->credentialsForDriver('betatransfer'));
        $ciphertext = (string) DB::table('module_donation_provider_settings')->where('provider_code', 'betatransfer')->value('credentials_ciphertext');
        foreach (self::CREDENTIALS as $secret) {
            $this->assertStringNotContainsString($secret, $ciphertext);
            $this->get(self::PATH)->assertOk()->assertDontSee($secret);
        }
        $this->put(self::PATH, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => ['api_key' => '', 'api_secret' => '']])
            ->assertSessionHasNoErrors();
        $this->assertSame(self::CREDENTIALS, $settings->credentialsForDriver('betatransfer'));
        config(['donation-payments.checkout_enabled' => true, 'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true, 'wallet.enabled_sources.donations' => true]);
        $this->put(self::PATH, ['enabled' => '1', 'mode' => 'live', 'currency_codes' => ['RUB']])->assertSessionHasNoErrors();
        $this->assertTrue($settings->isAvailableForLivePayment('betatransfer', 'RUB'));
        $this->assertSame('local_ok', $settings->localDiagnostic('betatransfer')['state']);
        $this->assertContains('betatransfer', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'betatransfer', 'enabled' => true]);
        $this->assertDatabaseCount('module_donation_betatransfer_admin_tests', 0);
        $this->get(self::PATH)->assertOk()->assertSee('data-status="live"', false);
        $this->put(self::PATH, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB']])->assertSessionHasNoErrors();
        $this->assertFalse($settings->isAvailableForLivePayment('betatransfer', 'RUB'));
        $this->assertNotContains('betatransfer', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        Http::assertNothingSent();
    }

    public function test_read_only_probe_signs_saved_credentials_and_never_discloses_balance(): void
    {
        app(DonationProviderSettings::class)->save($this->owner, 'betatransfer', false, 'live', ['RUB'], self::CREDENTIALS);
        Http::fake(function (Request $request) {
            $this->assertSame('GET', $request->method());
            $this->assertContains(strtok($request->url(), '?'), [self::API, 'https://merchant.betatransfer.io/api/payment-system']);
            $this->assertSame(0, DB::transactionLevel());
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame(['token' => self::CREDENTIALS['api_key'], 'sign' => md5(self::CREDENTIALS['api_key'].self::CREDENTIALS['api_secret'])], $query);

            if (strtok($request->url(), '?') === 'https://merchant.betatransfer.io/api/payment-system') {
                return Http::response([
                    ['type' => 'deposit', 'paymentSystem' => 'Fixture', 'orderCurrency' => [
                        'eur' => ['balanceCurrency' => 'USD'], 'KZT' => ['balanceCurrency' => 'USDT'],
                        'JPY' => ['balanceCurrency' => 'USD'], 'USDT' => ['balanceCurrency' => 'USDT'],
                    ]],
                    ['type' => 'withdrawal', 'paymentSystem' => 'Withdraw', 'orderCurrency' => ['RUB' => ['balanceCurrency' => 'RUB']]],
                ]);
            }

            return Http::response(['account' => ['lockAccount' => false, 'lockWithdrawal' => false], 'balance' => ['USD' => '123456.78', 'USDT' => '0.12345678']]);
        });
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post(self::PATH.'/check')->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($this->owner, 'admin')->post(self::PATH.'/check', ['api_key' => 'untrusted', 'url' => 'https://invalid.test'])
            ->assertSessionHasNoErrors()->assertSessionHas('betatransfer_check')
            ->assertSessionHas('betatransfer_order_currencies', ['EUR', 'JPY', 'KZT']);
        $this->get(self::PATH)->assertOk()->assertDontSee('123456.78')->assertDontSee(self::CREDENTIALS['api_key']);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_probe_rejects_locked_accounts_malformed_responses_and_redirects(): void
    {
        app(DonationProviderSettings::class)->save($this->owner, 'betatransfer', false, 'live', ['RUB'], self::CREDENTIALS);
        Http::fake([self::API.'*' => Http::sequence()
            ->push(['account' => ['lockAccount' => true, 'lockWithdrawal' => false], 'balance' => ['RUB' => '0']])
            ->push(['account' => ['lockAccount' => false, 'lockWithdrawal' => true], 'balance' => ['RUB' => '0']])
            ->push(['error' => 'private-provider-message'])
            ->push('private-provider-message', 403)
            ->push('', 302, ['Location' => 'https://invalid.test'])]);
        foreach (['locked', 'withdrawal_locked', 'response', 'access', 'unavailable'] as $reason) {
            $this->post(self::PATH.'/check')->assertSessionHasErrors([
                'betatransfer_check' => __('module-donations::messages.betatransfer_check_'.$reason),
            ]);
            $this->assertStringNotContainsString('private-provider-message', session('errors')->first('betatransfer_check'));
        }
        Http::assertSentCount(5);
    }

    public function test_multiple_currencies_can_be_saved_without_enabling_player_checkout(): void
    {
        $codes = ['RUB', 'EUR', 'USD', 'KZT', 'UAH', 'JPY', 'KWD'];
        $this->put(self::PATH, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => $codes, 'credentials' => self::CREDENTIALS])
            ->assertSessionHasNoErrors();
        $settings = app(DonationProviderSettings::class);
        $state = collect($settings->overview())->firstWhere('code', 'betatransfer');
        $this->assertSame($codes, $state['currency_codes']);
        foreach ($codes as $currency) {
            $this->assertFalse($settings->isAvailableForLivePayment('betatransfer', $currency));
        }
        $this->put(self::PATH, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => ['USDT']])
            ->assertSessionHasErrors('provider');
        Http::assertNothingSent();
    }

    public function test_incomplete_or_invalid_credentials_are_not_saved(): void
    {
        foreach ([['api_key' => 'only-key'], ['api_key' => 'key with spaces', 'api_secret' => 'secret'], ['api_key' => str_repeat('a', 513), 'api_secret' => 'secret']] as $invalid) {
            try {
                app(DonationProviderSettings::class)->save($this->owner, 'betatransfer', false, 'live', ['RUB'], $invalid);
                $this->fail('Invalid credentials saved.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseMissing('module_donation_provider_settings', ['provider_code' => 'betatransfer']);
            }
        }
        Http::assertNothingSent();
    }
}
