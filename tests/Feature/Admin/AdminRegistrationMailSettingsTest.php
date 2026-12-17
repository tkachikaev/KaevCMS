<?php

namespace Tests\Feature\Admin;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\CmsSetting;
use App\Services\Auth\RegistrationTurnstile;
use App\Services\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminRegistrationMailSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_registration_and_mail_tabs(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->get('/admin/settings/registration')
            ->assertOk()
            ->assertSee('Регистрация пользователей')
            ->assertSee('Требовать подтверждение регистрации по email')
            ->assertSee('Политика логина сайта')
            ->assertSee('Разрешить дефис')
            ->assertSee('Политика пароля сайта')
            ->assertSee('Требовать специальный символ');

        $this->actingAs($admin, 'admin')
            ->get('/admin/settings/mail')
            ->assertOk()
            ->assertSee('Подключение SMTP')
            ->assertSee('Отправить тестовое письмо');
    }

    public function test_email_verification_cannot_be_enabled_with_registration_until_mail_is_tested(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->put('/admin/settings/registration', [
                'registration_enabled' => '1',
                'email_verification_required' => '1',
            ])
            ->assertSessionHasErrors('email_verification_required');

        $this->assertDatabaseMissing('cms_settings', [
            'key' => 'registration.enabled',
            'value' => '1',
        ]);
    }

    public function test_admin_can_save_encrypted_smtp_settings_and_send_test_mail(): void
    {
        Mail::fake();
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->put('/admin/settings/mail', [
                'smtp_host' => 'smtp.example.com',
                'smtp_port' => '587',
                'encryption' => 'tls',
                'smtp_username' => 'no-reply@example.com',
                'smtp_password' => 'SecretPassword123',
                'from_address' => 'no-reply@example.com',
                'from_name' => 'L2 Test',
                'notification_email' => 'admin@example.com',
            ])
            ->assertRedirect(route('admin.settings.mail'))
            ->assertSessionHas('status');

        $encrypted = (string) CmsSetting::query()->where('key', MailSettings::KEY_PASSWORD)->value('value');
        $this->assertNotSame('SecretPassword123', $encrypted);
        $this->assertSame('SecretPassword123', Crypt::decryptString($encrypted));
        $this->assertDatabaseHas('cms_settings', ['key' => MailSettings::KEY_TESTED_AT, 'value' => null]);

        $this->actingAs($admin, 'admin')
            ->post('/admin/settings/mail/test', [
                'test_email' => 'recipient@example.com',
            ])
            ->assertRedirect(route('admin.settings.mail'))
            ->assertSessionHas('status');

        $this->assertNotNull(CmsSetting::query()->where('key', MailSettings::KEY_TESTED_AT)->value('value'));

        $this->actingAs($admin, 'admin')
            ->put('/admin/settings/registration', [
                'registration_enabled' => '1',
                'email_verification_required' => '1',
            ])
            ->assertRedirect(route('admin.settings.registration'));

        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.enabled', 'value' => '1']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.email_verification_required', 'value' => '1']);
    }

    public function test_admin_can_save_public_account_registration_policy(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->put('/admin/settings/registration', [
                'registration_enabled' => '1',
                'email_verification_required' => '0',
                'username_min' => '5',
                'username_max' => '20',
                'username_allow_hyphen' => '0',
                'username_allow_underscore' => '1',
                'password_min' => '12',
                'password_letters' => '1',
                'password_mixed_case' => '1',
                'password_numbers' => '1',
                'password_symbols' => '1',
            ])
            ->assertRedirect(route('admin.settings.registration'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.username_min', 'value' => '5']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.username_max', 'value' => '20']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.username_allow_hyphen', 'value' => '0']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.username_allow_underscore', 'value' => '1']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.password_min', 'value' => '12']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.password_mixed_case', 'value' => '1']);
        $this->assertDatabaseHas('cms_settings', ['key' => 'registration.password_symbols', 'value' => '1']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settings.registration_updated',
            'result' => 'success',
        ]);
    }

    public function test_registration_policy_ranges_are_validated(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->from('/admin/settings/registration')
            ->put('/admin/settings/registration', [
                'registration_enabled' => '1',
                'email_verification_required' => '0',
                'username_min' => '20',
                'username_max' => '10',
                'password_min' => '4',
            ])
            ->assertRedirect('/admin/settings/registration')
            ->assertSessionHasErrors(['username_max', 'password_min']);
    }

    public function test_empty_password_field_keeps_existing_encrypted_password(): void
    {
        $admin = $this->createAdmin();
        $mailSettings = app(MailSettings::class);
        $mailSettings->update([
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailer',
            'password' => 'OriginalSecret123',
            'from_address' => 'no-reply@example.com',
            'from_name' => 'L2 Test',
            'admin_email' => '',
        ]);
        $before = CmsSetting::query()->where('key', MailSettings::KEY_PASSWORD)->value('value');

        $this->actingAs($admin, 'admin')->put('/admin/settings/mail', [
            'smtp_host' => 'smtp2.example.com',
            'smtp_port' => '465',
            'encryption' => 'ssl',
            'smtp_username' => 'mailer',
            'smtp_password' => '',
            'from_address' => 'no-reply@example.com',
            'from_name' => 'L2 Test',
            'notification_email' => '',
        ])->assertRedirect(route('admin.settings.mail'));

        $after = CmsSetting::query()->where('key', MailSettings::KEY_PASSWORD)->value('value');
        $this->assertSame($before, $after);
    }

    public function test_turnstile_settings_require_keys_and_do_not_return_the_secret(): void
    {
        config(['app.url' => 'https://example.com']);
        $this->actingAs($this->createAdmin(), 'admin');
        $this->putJson('/admin/settings/registration', [
            'turnstile_enabled' => '1',
            'turnstile_site_key' => 'site-key',
        ])->assertUnprocessable()->assertJsonValidationErrors('turnstile_enabled');

        $this->putJson('/admin/settings/registration', [
            'turnstile_enabled' => '1',
            'turnstile_site_key' => 'site-key',
            'turnstile_secret' => 'private-turnstile-secret',
        ])->assertOk()->assertJsonPath('turnstile.enabled', true)
            ->assertJsonPath('turnstile.secret_saved', true)
            ->assertDontSee('private-turnstile-secret');

        $this->get('/admin/settings/registration')->assertOk()
            ->assertSee('site-key')->assertDontSee('private-turnstile-secret');

        $this->putJson('/admin/settings/registration', [
            'turnstile_enabled' => '0',
            'turnstile_site_key' => 'site-key',
            'turnstile_secret' => '',
        ])->assertOk()->assertJsonPath('turnstile.enabled', false)
            ->assertJsonPath('turnstile.secret_saved', true);
        $this->assertFalse(app(RegistrationTurnstile::class)->enabled());
        $this->assertSame('private-turnstile-secret', Crypt::decryptString((string) CmsSetting::query()
            ->where('key', 'registration.turnstile_secret_encrypted')->value('value')));
    }

    public function test_turnstile_can_be_tested_while_registration_protection_is_disabled(): void
    {
        config(['app.url' => 'https://example.com']);
        $turnstile = app(RegistrationTurnstile::class);
        $turnstile->update(false, 'site-key', 'secret-key');
        $this->actingAs($this->createAdmin(), 'admin')->withSession(['_token' => 'admin-test-session']);
        $url = '/admin/settings/registration/turnstile-test';
        $response = $this->get($url)->assertOk()
            ->assertSee('data-action="captcha_test"', false)
            ->assertDontSee('secret-key');
        $this->assertStringContainsString('frame-src https://challenges.cloudflare.com', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('challenges.cloudflare.com', (string) $this->get('/admin/settings/registration')->headers->get('Content-Security-Policy'));

        Http::fake([RegistrationTurnstile::ENDPOINT => Http::sequence()
            ->push([
                'success' => true,
                'hostname' => 'example.com',
                'action' => RegistrationTurnstile::ACTION_TEST,
                'cdata' => $turnstile->challengeData('admin-test-session', RegistrationTurnstile::ACTION_TEST),
            ])
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])]);

        $this->post($url, [])->assertRedirect($url)->assertSessionHasErrors('turnstile');
        Http::assertNothingSent();
        $this->post($url, ['cf-turnstile-response' => 'test-token'])
            ->assertRedirect($url)->assertSessionHas('status');
        $this->post($url, ['cf-turnstile-response' => 'test-token'])
            ->assertRedirect($url)->assertSessionHasErrors('turnstile');
        Http::assertSentCount(2);
        $this->assertFalse($turnstile->enabled());
        $this->assertDatabaseCount('users', 0);
    }

    public function test_guest_and_read_only_admin_cannot_test_turnstile(): void
    {
        $url = '/admin/settings/registration/turnstile-test';
        $this->get($url)->assertRedirect(route('admin.login'));
        $this->post($url, [])->assertRedirect(route('admin.login'));

        $admin = $this->createAdmin();
        $admin->forceFill(['role' => AdminRole::Auditor])->save();
        $this->actingAs($admin, 'admin');
        $this->get($url)->assertForbidden();
        $this->post($url, [])->assertForbidden();
    }

    private function createAdmin(): Admin
    {
        return Admin::query()->create([
            'name' => 'Main Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('CorrectPassword123'),
            'is_active' => true,
        ]);
    }
}
