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
use KaevCMS\Modules\Donations\Providers\AntilopayProvider;
use KaevCMS\Modules\Donations\Services\AntilopayKeys;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationAntilopaySettingsTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://lk.antilopay.com/api/v1/project/balance';

    private const PATH = '/admin/extensions/donations/providers/antilopay';

    private Admin $owner;

    /** @var array<string,string> */
    private array $credentials;

    private string $merchantPublicKey;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $this->owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($this->owner, 'admin');
        [$private, $this->merchantPublicKey] = $this->keyPair();
        [, $callback] = $this->keyPair();
        $this->credentials = [
            'project_id' => 'project-fixture-123',
            'secret_id' => 'secret-fixture-123',
            'secret_key' => $private,
            'callback_key' => $callback,
        ];
        Http::preventStrayRequests();
    }

    /** @return array{string,string} */
    private function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertNotFalse($key);
        $private = '';
        $this->assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);

        return [$private, $details['key']];
    }

    private function saveCredentials(): void
    {
        app(DonationProviderSettings::class)->save($this->owner, 'antilopay', false, 'live', ['RUB'], $this->credentials);
    }

    public function test_credentials_are_encrypted_and_normal_checkout_can_be_enabled_without_probe(): void
    {
        app(DonationRates::class)->saveRate('RUB', '10', true, $this->owner);
        $this->get(self::PATH)->assertOk()->assertSee('Antilopay');
        // Realistic RSA key exceeds the standard 1024-byte token limit.
        $this->assertGreaterThan(1024, strlen($this->credentials['secret_key']));
        $this->put(self::PATH, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => $this->credentials,
        ])->assertSessionHasNoErrors();

        $settings = app(DonationProviderSettings::class);
        $stored = $settings->credentialsForDriver('antilopay');
        $this->assertSame($this->credentials['project_id'], $stored['project_id']);
        $this->assertSame($this->credentials['secret_id'], $stored['secret_id']);
        // Laravel trims surrounding whitespace on request inputs.
        $this->assertSame(trim($this->credentials['secret_key']), trim($stored['secret_key']));
        $this->assertSame(trim($this->credentials['callback_key']), trim($stored['callback_key']));
        $encrypted = DB::table('module_donation_provider_settings')->where('provider_code', 'antilopay')->value('credentials_ciphertext');
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $encrypted);
        $this->assertStringNotContainsString('secret-fixture-123', (string) $encrypted);
        $this->get(self::PATH)->assertOk()->assertDontSee('secret-fixture-123')->assertDontSee('-----BEGIN');
        $this->put(self::PATH, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'],
            'credentials' => ['secret_key' => '', 'callback_key' => '', 'secret_id' => ''],
        ])->assertSessionHasNoErrors();
        $this->assertSame($stored, $settings->credentialsForDriver('antilopay'));

        $this->put(self::PATH, ['enabled' => '1', 'mode' => 'live', 'currency_codes' => ['RUB']])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'antilopay', 'enabled' => true]);
        $this->assertTrue($settings->isAvailableForLivePayment('antilopay', 'RUB'));
        $this->assertContains('antilopay', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        $this->put(self::PATH, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB']])->assertSessionHasNoErrors();
        $this->assertFalse($settings->isAvailableForLivePayment('antilopay', 'RUB'));
        Http::assertNothingSent();
    }

    public function test_raw_base64_and_pem_sign_the_exact_bytes_and_reject_wrong_keys(): void
    {
        $rawPrivate = preg_replace('/-----[A-Z ]+-----|\s+/', '', $this->credentials['secret_key']);
        $rawPublic = preg_replace('/-----[A-Z ]+-----|\s+/', '', $this->merchantPublicKey);
        $this->assertIsString($rawPrivate);
        $this->assertIsString($rawPublic);
        $body = '{"project_identificator":"project-fixture-123"}';
        $signature = AntilopayKeys::sign($body, $rawPrivate);
        $this->assertTrue(AntilopayKeys::verify($body, $signature, $rawPublic));
        $this->assertFalse(AntilopayKeys::verify($body.' ', $signature, $rawPublic));
        $this->assertFalse(AntilopayKeys::verify($body, $signature, $this->credentials['callback_key']));
        $this->assertFalse(AntilopayKeys::verify($body, 'invalid!', $rawPublic));

        $this->expectException(InvalidArgumentException::class);
        app(AntilopayProvider::class)->assertConfiguration(
            array_replace($this->credentials, ['callback_key' => $this->credentials['secret_key']]), 'live',
        );
    }

    public function test_probe_uses_saved_project_and_signed_body_and_never_exposes_provider_data(): void
    {
        $this->saveCredentials();
        Http::fake(function (Request $request) {
            $this->assertSame(self::API, $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertTrue($request->hasHeader('X-Apay-Secret-Id', 'secret-fixture-123'));
            $this->assertTrue($request->hasHeader('X-Apay-Sign-Version', '1'));
            $this->assertSame(['project_identificator' => 'project-fixture-123'], json_decode($request->body(), true));
            $this->assertTrue(AntilopayKeys::verify($request->body(), $request->header('X-Apay-Sign')[0], $this->merchantPublicKey));

            return Http::response(['project_identificator' => 'project-fixture-123', 'rub' => [
                'available' => 125000.25, 'blocked' => 0, 'withdraw' => 0,
            ]]);
        });

        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post(self::PATH.'/check')->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($this->owner, 'admin')->post(self::PATH.'/check', ['project_id' => 'untrusted'])
            ->assertSessionHasNoErrors()->assertSessionHas('antilopay_check');
        $this->get(self::PATH)->assertOk()->assertDontSee('125000.25')->assertDontSee('secret-fixture-123');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_probe_rejects_other_project_and_redacts_provider_error(): void
    {
        $this->saveCredentials();
        Http::fake([self::API => Http::sequence()
            ->push(['project_identificator' => 'other-project', 'rub' => ['available' => 1, 'blocked' => 0, 'withdraw' => 0]])
            ->push(['code' => 42, 'error' => 'private-provider-message'])
            ->push(['error' => 'private-provider-message'], 403)]);
        for ($i = 0; $i < 3; $i++) {
            $this->post(self::PATH.'/check')->assertSessionHasErrors('antilopay_check');
            $this->assertStringNotContainsString('private-provider-message', session('errors')->first('antilopay_check'));
        }
        Http::assertSentCount(3);
        $this->assertDatabaseCount('module_donation_orders', 0);
    }

    public function test_invalid_or_oversized_keys_are_rejected_without_writing_credentials(): void
    {
        $this->put(self::PATH, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'],
            'credentials' => array_replace($this->credentials, ['secret_key' => str_repeat('A', AntilopayKeys::MAX_KEY_BYTES + 1)]),
        ])->assertSessionHasErrors('provider');
        $this->assertDatabaseCount('module_donation_provider_settings', 0);
        $this->put(self::PATH, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'],
            'credentials' => array_replace($this->credentials, ['secret_key' => $this->merchantPublicKey]),
        ])->assertSessionHasErrors('provider');
        $this->assertDatabaseCount('module_donation_provider_settings', 0);
        Http::assertNothingSent();
    }
}
