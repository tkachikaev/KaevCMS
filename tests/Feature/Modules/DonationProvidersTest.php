<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Services\AuditLogger;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationProviderRegistry;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use RuntimeException;
use Tests\Fixtures\Donations\FakePaymentDriverAlpha;
use Tests\Fixtures\Donations\FakePaymentDriverBeta;
use Tests\TestCase;

final class DonationProvidersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
    }

    private function fakeDrivers(): void
    {
        $this->app->instance(DonationProviderRegistry::class,
            new DonationProviderRegistry([FakePaymentDriverAlpha::class, FakePaymentDriverBeta::class]));
        $this->app->forgetInstance(DonationProviderSettings::class);
    }

    public function test_installed_providers_are_allowlisted_and_payments_are_still_guarded(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin')->get('/admin/extensions/donations/providers')
            ->assertOk()->assertSee('yoomoney');
        $this->assertDatabaseCount('module_donation_provider_settings', 0);
        $this->post('/modules/donations/payment/webhook')->assertNotFound();
        // Checkout is a guarded GET preview; local POST never submits to the provider.
        $this->post('/modules/donations/orders/00000000-0000-0000-0000-000000000000/checkout')->assertStatus(405);
    }

    public function test_enot_configuration_is_private_and_activation_is_explicit(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        $service = app(DonationProviderSettings::class);
        $this->actingAs($owner, 'admin')->get('/admin/extensions/donations/providers/enot')->assertOk();
        $credentials = [
            'shop_id' => '33908637-00e0-4f0d-a27d-d1d87d2f5033',
            'api_key' => 'test-api-key',
            'webhook_key' => 'test-webhook-key',
        ];
        $service->save($owner, 'enot', false, 'live', ['RUB'], $credentials);
        $this->assertSame($credentials, $service->credentialsForDriver('enot'));
        $raw = DB::table('module_donation_provider_settings')->where('provider_code', 'enot')->value('credentials_ciphertext');
        $this->assertStringNotContainsString('test-api-key', (string) $raw);
        $this->get('/admin/extensions/donations/providers/enot')->assertOk()
            ->assertDontSee('test-api-key')->assertDontSee('test-webhook-key');
        $this->assertFalse($service->isAvailableForLivePayment('enot', 'RUB'));
        $this->assertNotContains('enot', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        $this->put('/admin/extensions/donations/providers/enot', [
            'enabled' => '1', 'mode' => 'live', 'currency_codes' => ['RUB'],
        ])->assertSessionHasNoErrors();
        $this->assertTrue($service->isAvailableForLivePayment('enot', 'RUB'));
        $this->assertContains('enot', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        $service->save($owner, 'enot', false, 'live', ['RUB']);
        $this->assertNotContains('enot', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
    }

    public function test_lava_credentials_are_private_and_activation_requires_supported_currency(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        $service = app(DonationProviderSettings::class);
        $credentials = [
            'shop_id' => '33908637-00e0-4f0d-a27d-d1d87d2f5033',
            'api_key' => 'lava-api-key',
            'webhook_key' => 'lava-webhook-key',
        ];
        $url = '/admin/extensions/donations/providers/lava';
        $this->actingAs($owner, 'admin')->put($url, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => $credentials,
        ])->assertSessionHasNoErrors();
        $this->assertSame($credentials, $service->credentialsForDriver('lava'));
        $raw = DB::table('module_donation_provider_settings')->where('provider_code', 'lava')->value('credentials_ciphertext');
        $this->assertStringNotContainsString('lava-api-key', (string) $raw);
        $this->assertStringNotContainsString('lava-webhook-key', (string) $raw);
        $this->get($url)->assertOk()->assertDontSee('lava-api-key')->assertDontSee('lava-webhook-key');
        $this->put($url, [
            'enabled' => '1', 'mode' => 'live', 'currency_codes' => ['USD'],
        ])->assertSessionHasErrors('provider');
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'lava', 'enabled' => false]);
        $this->assertFalse($service->isAvailableForLivePayment('lava', 'RUB'));
        $this->assertNotContains('lava', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
    }

    public function test_lava_connection_probe_is_signed_read_only_and_restricted_to_managers(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        app(DonationProviderSettings::class)->save($owner, 'lava', false, 'live', [], [
            'shop_id' => '33908637-00e0-4f0d-a27d-d1d87d2f5033',
            'api_key' => 'lava-api-key',
            'webhook_key' => 'lava-webhook-key',
        ]);
        $endpoint = 'https://api.lava.ru/business/invoice/get-available-tariffs';
        Http::preventStrayRequests();
        Http::fake([$endpoint => Http::sequence()
            ->push(['status' => 200, 'status_check' => true, 'data' => [
                ['status' => 1, 'service_id' => 'card', 'currency' => 'RUB'],
            ]])
            ->push(['status' => 200, 'status_check' => false, 'data' => []])]);
        $url = '/admin/extensions/donations/providers/lava/check';
        $this->actingAs($auditor, 'admin')->post($url)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner, 'admin')->post($url)->assertSessionHasNoErrors()->assertSessionHas('lava_check');

        $expectedBody = '{"shopId":"33908637-00e0-4f0d-a27d-d1d87d2f5033"}';
        Http::assertSent(fn (Request $request): bool => $request->url() === $endpoint
            && $request->method() === 'POST'
            && $request->body() === $expectedBody
            && $request->hasHeader('Signature', hash_hmac('sha256', $expectedBody, 'lava-api-key')));
        Http::assertSentCount(1);

        $this->post($url)->assertSessionHasErrors('lava_check');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'lava', 'enabled' => false]);
    }

    public function test_primepayments_can_enable_and_disable_checkout_and_keeps_secrets_private(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        $service = app(DonationProviderSettings::class);
        $credentials = [
            'project_id' => '12345',
            'secret_1' => 'prime-api-secret',
            'secret_2' => 'prime-hook-secret',
        ];
        $url = '/admin/extensions/donations/providers/primepayments';
        $this->actingAs($owner, 'admin')->get($url)->assertOk();
        $this->put($url, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => $credentials,
        ])->assertSessionHasNoErrors();
        $this->assertSame($credentials, $service->credentialsForDriver('primepayments'));
        $raw = DB::table('module_donation_provider_settings')->where('provider_code', 'primepayments')->value('credentials_ciphertext');
        $this->assertStringNotContainsString('prime-api-secret', (string) $raw);
        $this->assertStringNotContainsString('prime-hook-secret', (string) $raw);
        $this->get($url)->assertOk()->assertDontSee('prime-api-secret')->assertDontSee('prime-hook-secret');
        $this->put($url, [
            'enabled' => '1', 'mode' => 'live', 'currency_codes' => ['RUB'],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'primepayments', 'enabled' => true]);
        $this->assertTrue($service->isAvailableForLivePayment('primepayments', 'RUB'));
        $this->assertContains('primepayments', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        $this->put($url, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'],
        ])->assertSessionHasNoErrors();
        $this->assertFalse($service->isAvailableForLivePayment('primepayments', 'RUB'));
        $this->assertNotContains('primepayments', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
    }

    public function test_primepayments_probe_is_read_only_signed_and_manager_only(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        app(DonationProviderSettings::class)->save($owner, 'primepayments', false, 'live', ['RUB'], [
            'project_id' => '12345', 'secret_1' => 'prime-api-secret', 'secret_2' => 'prime-hook-secret',
        ]);
        $endpoint = 'https://pay.primepayments.io/API/v2/';
        Http::preventStrayRequests();
        Http::fake([$endpoint => Http::sequence()
            ->push(['status' => 'OK', 'result' => ['status' => 'ACTIVE', 'payWays' => [
                'RUB' => [1 => ['min_sum' => '10.00', 'max_sum' => '1000.00']],
            ]]])
            ->push(['status' => 'ERROR', 'result' => 'secret response must not be exposed'])]);
        $url = '/admin/extensions/donations/providers/primepayments/check';
        $this->actingAs($auditor, 'admin')->post($url)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner, 'admin')->post($url)->assertSessionHasNoErrors()->assertSessionHas('primepayments_check');
        Http::assertSent(fn (Request $request): bool => $request->url() === $endpoint
            && $request->method() === 'POST' && $request['action'] === 'getProjectInfo'
            && $request['project'] === '12345'
            && $request['sign'] === md5('prime-api-secretgetProjectInfo12345')
            && ! isset($request['secret_1']) && ! isset($request['secret_2']));
        $this->post($url)->assertSessionHasErrors('primepayments_check');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'primepayments', 'enabled' => false]);
    }

    public function test_pally_configuration_is_encrypted_and_checkout_can_be_enabled(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        $service = app(DonationProviderSettings::class);
        $url = '/admin/extensions/donations/providers/pally';
        $credentials = [
            'shop_id' => 'FixtureShop123',
            'api_token' => '123|fixture-api-token',
            'signature_token' => 'fixture-signature-token',
        ];
        $this->actingAs($owner, 'admin')->get($url)->assertOk();
        $this->put($url, [
            'enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => $credentials,
        ])->assertSessionHasNoErrors();
        $this->assertSame($credentials, $service->credentialsForDriver('pally'));
        $ciphertext = DB::table('module_donation_provider_settings')->where('provider_code', 'pally')->value('credentials_ciphertext');
        $this->assertStringNotContainsString($credentials['api_token'], (string) $ciphertext);
        $this->assertStringNotContainsString($credentials['signature_token'], (string) $ciphertext);
        $this->get($url)->assertOk()->assertDontSee($credentials['api_token'])->assertDontSee($credentials['signature_token']);
        $this->put($url, [
            'enabled' => '1', 'mode' => 'live', 'currency_codes' => ['RUB'],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'pally', 'enabled' => true]);
        $this->assertContains('pally', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
        $this->put($url, ['enabled' => '0', 'mode' => 'live', 'currency_codes' => ['RUB']])->assertSessionHasNoErrors();
        $this->assertNotContains('pally', array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code'));
    }

    public function test_pally_probe_uses_saved_shop_and_bearer_token_without_creating_invoices(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($owner, 'admin');
        $credentials = ['shop_id' => 'FixtureShop123', 'api_token' => '123|fixture-api-token'];
        app(DonationProviderSettings::class)->save($owner, 'pally', false, 'live', ['RUB'], $credentials);
        Http::preventStrayRequests();
        Http::fake(['https://pally.info/api/v1/bill/search*' => Http::sequence()
            ->push(['success' => true, 'data' => []])
            ->push(['success' => false, 'message' => 'private-provider-message'], 403)
            ->push(['success' => true, 'data' => 'invalid'])]);
        $url = '/admin/extensions/donations/providers/pally/check';
        $this->actingAs($auditor, 'admin')->post($url)->assertForbidden();
        Http::assertNothingSent();
        $this->actingAs($owner, 'admin')->post($url, ['shop_id' => 'forged-shop'])->assertSessionHasNoErrors()->assertSessionHas('pally_check');
        $this->post($url)->assertSessionHasErrors('pally_check');
        $this->assertStringNotContainsString('private-provider-message', session('errors')->first('pally_check'));
        $this->post($url)->assertSessionHasErrors('pally_check');
        Http::assertSentCount(3);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://pally.info/api/v1/bill/search?')
                && $request->hasHeader('Authorization', 'Bearer 123|fixture-api-token')
                && ($query['shop_id'] ?? null) === 'FixtureShop123' && ($query['per_page'] ?? null) === '1';
        });
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'pally', 'enabled' => false]);
    }

    public function test_multiple_independent_provider_configs_encrypted_and_never_echoed(): void
    {
        $this->fakeDrivers();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        app(DonationRates::class)->saveRate('USD', '1', true, $owner);
        $service = app(DonationProviderSettings::class);
        $service->save($owner, 'fixture_alpha', true, 'live', ['RUB', 'USD'], ['api_secret' => 'alpha-top-secret']);
        $service->save($owner, 'fixture_beta', true, 'live', ['USD'], ['api_secret' => 'beta-top-secret']);
        $this->assertDatabaseCount('module_donation_provider_settings', 2);
        $raw = DB::table('module_donation_provider_settings')->where('provider_code', 'fixture_alpha')->value('credentials_ciphertext');
        $this->assertNotSame('alpha-top-secret', $raw);
        $this->assertStringNotContainsString('alpha-top-secret', $raw);
        $this->assertSame(['api_secret' => 'alpha-top-secret'], $service->credentialsForDriver('fixture_alpha'));
        $this->assertSame(['api_secret' => 'beta-top-secret'], $service->credentialsForDriver('fixture_beta'));
        $this->assertTrue($service->isAvailableForLivePayment('fixture_alpha', 'RUB'));
        $this->assertSame('local_ok', $service->localDiagnostic('fixture_alpha')['state']);
        $this->assertFalse($service->isAvailableForLivePayment('fixture_beta', 'RUB'));
        $this->assertTrue($service->isAvailableForLivePayment('fixture_beta', 'USD'));
        $this->actingAs($owner, 'admin')->get('/admin/extensions/donations/providers/fixture_alpha')
            ->assertOk()->assertDontSee('alpha-top-secret')->assertDontSee('beta-top-secret');
        $this->assertSame(2, AuditLog::query()->where('action', 'donations.provider_updated')->count());
        $this->assertStringNotContainsString('alpha-top-secret', json_encode(AuditLog::query()->where('action', 'donations.provider_updated')->first()->details ?? [], JSON_THROW_ON_ERROR));
    }

    public function test_test_mode_and_disabled_or_unpriced_currency_are_not_live_available(): void
    {
        $this->fakeDrivers();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $service = app(DonationProviderSettings::class);
        $service->save($owner, 'fixture_alpha', true, 'test', ['RUB'], ['api_secret' => 'secret']);
        $this->assertFalse($service->isAvailableForLivePayment('fixture_alpha', 'RUB'));
        $service->save($owner, 'fixture_alpha', true, 'live', ['RUB']);
        $this->assertFalse($service->isAvailableForLivePayment('fixture_alpha', 'RUB'));
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        $this->assertTrue($service->isAvailableForLivePayment('fixture_alpha', 'RUB'));
        $this->assertSame('local_ok', $service->localDiagnostic('fixture_alpha')['state']);
        $service->save($owner, 'fixture_alpha', false, 'live', ['RUB']);
        $this->assertFalse($service->isAvailableForLivePayment('fixture_alpha', 'RUB'));
    }

    public function test_rejects_unregistered_driver_invalid_keys_currency_and_missing_secret(): void
    {
        $this->fakeDrivers();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $service = app(DonationProviderSettings::class);
        foreach ([
            ['unknown', true, 'live', ['RUB'], ['api_secret' => 'x']],
            ['fixture_alpha', true, 'live', ['HKD'], ['api_secret' => 'x']],
            ['fixture_alpha', true, 'live', [['RUB']], ['api_secret' => 'x']],
            ['fixture_alpha', true, 'live', ['RUB', 'RUB'], ['api_secret' => 'x']],
            ['fixture_alpha', true, 'live', ['RUB'], ['api_secret' => ['nested-secret']]],
            ['fixture_alpha', true, 'live', ['RUB'], [0 => 'secret']],
            ['fixture_alpha', true, 'live', ['RUB'], ['api_key_class' => 'App\\Models\\User']],
            ['fixture_alpha', true, 'live', ['RUB'], []],
        ] as $args) {
            try {
                $service->save($owner, ...$args);
                $this->fail('Invalid provider configuration was accepted.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
        }
        $this->assertDatabaseCount('module_donation_provider_settings', 0);
    }

    public function test_blank_credential_field_keeps_previous_encrypted_secret_in_http_form(): void
    {
        $this->fakeDrivers();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'fixture_alpha', true, 'live', ['RUB'], ['api_secret' => 'original-secret']);
        $this->actingAs($owner, 'admin')->put('/admin/extensions/donations/providers/fixture_alpha', [
            'enabled' => '1', 'mode' => 'live', 'currency_codes' => ['RUB'], 'credentials' => ['api_secret' => ''],
        ])->assertRedirect();
        $this->assertSame(['api_secret' => 'original-secret'], app(DonationProviderSettings::class)->credentialsForDriver('fixture_alpha'));
        $this->actingAs($owner, 'admin')->put('/admin/extensions/donations/providers/fixture_alpha', [
            'enabled' => '1', 'mode' => 'live', 'currency_codes' => ['EUR'], 'credentials' => ['api_secret' => 'unexpected-secret'],
        ])->assertSessionHasErrors('provider');
        $this->assertSame(['api_secret' => 'original-secret'], app(DonationProviderSettings::class)->credentialsForDriver('fixture_alpha'));
        $this->assertSame([], session('_old_input', []), 'Secret input must never be flashed on validation errors.');
    }

    public function test_permissions_and_direct_service_authorization(): void
    {
        $this->fakeDrivers();
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);
        $this->actingAs($auditor, 'admin')->get('/admin/extensions/donations/providers')->assertOk();
        $this->actingAs($auditor, 'admin')->get('/admin/extensions/donations/providers/fixture_alpha')->assertOk();
        $this->actingAs($auditor, 'admin')->put('/admin/extensions/donations/providers/fixture_alpha', ['enabled' => '1', 'mode' => 'live'])->assertForbidden();
        $this->actingAs($editor, 'admin')->get('/admin/extensions/donations/providers')->assertForbidden();
        $this->actingAs($editor, 'admin')->put('/admin/extensions/donations/providers/fixture_alpha', ['enabled' => '1', 'mode' => 'live'])->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(DonationProviderSettings::class)->save($editor, 'fixture_alpha', true, 'live', ['RUB'], ['api_secret' => 'x']);
    }

    public function test_audit_failure_rolls_back_secret_rotation_and_mode(): void
    {
        $this->fakeDrivers();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $service = app(DonationProviderSettings::class);
        $service->save($owner, 'fixture_alpha', true, 'live', ['RUB'], ['api_secret' => 'initial']);
        $audit = $this->mock(AuditLogger::class);
        $audit->shouldReceive('success')->once()->andReturn(null);
        $this->app->forgetInstance(DonationProviderSettings::class);
        $service = app(DonationProviderSettings::class);
        try {
            $service->save($owner, 'fixture_alpha', false, 'test', ['USD'], ['api_secret' => 'replacement']);
            $this->fail('A failed audit must roll back the provider settings.');
        } catch (RuntimeException) {
            $this->assertSame(['api_secret' => 'initial'], $service->credentialsForDriver('fixture_alpha'));
            $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'fixture_alpha', 'mode' => 'live', 'enabled' => true]);
        }
    }

    public function test_broken_ciphertext_fails_closed_without_leaking_credentials(): void
    {
        $this->fakeDrivers();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $service = app(DonationProviderSettings::class);
        $service->save($owner, 'fixture_alpha', true, 'live', ['RUB'], ['api_secret' => 'secret']);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        DB::table('module_donation_provider_settings')->where('provider_code', 'fixture_alpha')->update(['credentials_ciphertext' => 'broken']);
        $this->assertFalse($service->isAvailableForLivePayment('fixture_alpha', 'RUB'));
        $this->assertSame([], $service->overview()[0]['configured_fields']);
        $this->assertSame('invalid', $service->localDiagnostic('fixture_alpha')['state']);
    }
}
