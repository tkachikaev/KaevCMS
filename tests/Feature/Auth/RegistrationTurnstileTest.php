<?php

namespace Tests\Feature\Auth;

use App\Models\CmsSetting;
use App\Services\Auth\RegistrationTurnstile;
use App\Services\RegistrationSettings;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RegistrationTurnstileTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_are_disabled_by_default_and_incomplete_credentials_cannot_enable_them(): void
    {
        $turnstile = app(RegistrationTurnstile::class);
        $this->assertFalse($turnstile->enabled());
        $this->assertFalse($turnstile->values()['configured']);

        $this->expectException(DomainException::class);
        $turnstile->update(true, 'site-key', null);
    }

    public function test_secret_is_encrypted_and_retained_when_the_field_is_blank(): void
    {
        config(['app.url' => 'https://example.com']);
        $turnstile = app(RegistrationTurnstile::class);
        $turnstile->update(true, 'site-key', 'secret-key');

        $encrypted = (string) CmsSetting::query()->where('key', 'registration.turnstile_secret_encrypted')->value('value');
        $this->assertNotSame('secret-key', $encrypted);
        $this->assertSame('secret-key', Crypt::decryptString($encrypted));
        $this->assertSame([
            'enabled' => true,
            'site_key' => 'site-key',
            'secret_saved' => true,
            'configured' => true,
        ], $turnstile->values());

        $turnstile->update(false, 'site-key', '');
        $this->assertFalse($turnstile->enabled());
        $this->assertSame($encrypted, CmsSetting::query()->where('key', 'registration.turnstile_secret_encrypted')->value('value'));
    }

    public function test_verification_requires_success_and_matching_domain_action_and_session_challenge(): void
    {
        config(['app.url' => 'https://example.com']);
        $turnstile = app(RegistrationTurnstile::class);
        $turnstile->update(true, 'site-key', 'secret-key');
        $action = RegistrationTurnstile::ACTION_REGISTRATION;
        $challenge = $turnstile->challengeData('session-one', $action);

        $this->assertNotSame($challenge, $turnstile->challengeData('session-two', $action));
        $this->assertNotSame($challenge, $turnstile->challengeData('session-one', RegistrationTurnstile::ACTION_TEST));

        $valid = ['success' => true, 'hostname' => 'example.com', 'action' => $action, 'cdata' => $challenge];
        Http::preventStrayRequests();
        Http::fake([
            RegistrationTurnstile::ENDPOINT => Http::sequence()
                ->push($valid)
                ->push(array_replace($valid, ['success' => false]))
                ->push(array_replace($valid, ['success' => 'true']))
                ->push(array_replace($valid, ['hostname' => 'other.example.com']))
                ->push(array_replace($valid, ['action' => RegistrationTurnstile::ACTION_TEST]))
                ->push(array_replace($valid, ['cdata' => str_repeat('0', 64)]))
                ->push(['success' => true])
                ->push('invalid JSON')
                ->push([], 503),
        ]);

        $this->assertTrue($turnstile->verify('valid-token', $action, $challenge));
        for ($i = 0; $i < 8; $i++) {
            $this->assertFalse($turnstile->verify('token', $action, $challenge));
        }

        Http::assertSent(fn (Request $request): bool => $request->url() === RegistrationTurnstile::ENDPOINT
            && $request->data() === ['secret' => 'secret-key', 'response' => 'valid-token']);
        Http::assertSentCount(9);
    }

    public function test_missing_invalid_or_oversized_tokens_never_contact_cloudflare(): void
    {
        config(['app.url' => 'https://example.com']);
        $turnstile = app(RegistrationTurnstile::class);
        $action = RegistrationTurnstile::ACTION_REGISTRATION;
        $challenge = $turnstile->challengeData('session-one', $action);
        Http::fake();

        $this->assertFalse($turnstile->verify('token', $action, $challenge));
        $turnstile->update(true, 'site-key', 'secret-key');
        foreach ([null, [], '', str_repeat('a', 2049)] as $token) {
            $this->assertFalse($turnstile->verify($token, $action, $challenge));
        }
        $this->assertFalse($turnstile->verify('token', 'unknown', $challenge));
        $this->assertFalse($turnstile->verify('token', $action, ''));

        Http::assertNothingSent();
    }

    public function test_disabled_protection_does_not_load_or_call_cloudflare(): void
    {
        app(RegistrationSettings::class)->update(true, false);
        Http::fake();

        $response = $this->get('/register')->assertOk()->assertDontSee('data-registration-turnstile', false);
        $this->assertStringNotContainsString('challenges.cloudflare.com', (string) $response->headers->get('Content-Security-Policy'));

        $this->post('/register', [
            'name' => 'newplayer',
            'email' => 'newplayer@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertRedirect();

        $this->assertDatabaseHas('users', ['name' => 'newplayer']);
        Http::assertNothingSent();
    }

    public function test_registration_requires_valid_proof_before_creating_an_account(): void
    {
        config(['app.url' => 'https://example.com']);
        app(RegistrationSettings::class)->update(true, false);
        $turnstile = app(RegistrationTurnstile::class);
        $turnstile->update(true, 'site-key', 'secret-key');
        $this->withSession(['_token' => 'registration-session-token']);
        $challenge = $turnstile->challengeData('registration-session-token', RegistrationTurnstile::ACTION_REGISTRATION);
        $response = $this->get('/register')->assertOk()
            ->assertSee('data-registration-turnstile', false)
            ->assertSee('site-key')
            ->assertSee($challenge)
            ->assertDontSee('secret-key');
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' https://challenges.cloudflare.com", $policy);
        $this->assertStringContainsString('frame-src https://challenges.cloudflare.com', $policy);
        $this->assertStringNotContainsString('challenges.cloudflare.com', (string) $this->get('/login')->headers->get('Content-Security-Policy'));

        Http::fake([RegistrationTurnstile::ENDPOINT => Http::sequence()
            ->push(['success' => false])
            ->push([
                'success' => true,
                'hostname' => 'example.com',
                'action' => RegistrationTurnstile::ACTION_REGISTRATION,
                'cdata' => $challenge,
            ])]);
        $form = [
            'name' => 'newplayer',
            'email' => 'newplayer@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ];

        $this->from('/register')->post('/register', $form)->assertSessionHasErrors('turnstile');
        Http::assertNothingSent();
        $this->post('/register', $form + ['cf-turnstile-response' => 'bad-token'])
            ->assertSessionHasErrors('turnstile')
            ->assertSessionMissing('_old_input.cf-turnstile-response');
        $this->assertDatabaseCount('users', 0);
        $this->post('/register', $form + ['cf-turnstile-response' => 'good-token'])->assertRedirect();
        $this->assertDatabaseHas('users', ['name' => 'newplayer']);
        Http::assertSentCount(2);
    }

    public function test_connection_failure_rejects_the_challenge(): void
    {
        config(['app.url' => 'https://example.com']);
        $turnstile = app(RegistrationTurnstile::class);
        $turnstile->update(true, 'site-key', 'secret-key');
        Http::fake([RegistrationTurnstile::ENDPOINT => Http::failedConnection()]);

        $this->assertFalse($turnstile->verify('token', RegistrationTurnstile::ACTION_REGISTRATION,
            $turnstile->challengeData('session-one', RegistrationTurnstile::ACTION_REGISTRATION)));
    }
}
