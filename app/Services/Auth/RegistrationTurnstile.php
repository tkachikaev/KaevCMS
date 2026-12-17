<?php

namespace App\Services\Auth;

use App\Services\CmsSettings;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class RegistrationTurnstile
{
    public const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public const ACTION_REGISTRATION = 'registration';

    public const ACTION_SOCIAL_EMAIL = 'social_email';

    public const ACTION_SOCIAL_REGISTRATION = 'social_registration';

    public const ACTION_TEST = 'captcha_test';

    private const KEY_ENABLED = 'registration.turnstile_enabled';

    private const KEY_SITE = 'registration.turnstile_site_key';

    private const KEY_SECRET = 'registration.turnstile_secret_encrypted';

    public function __construct(private readonly CmsSettings $settings) {}

    public function enabled(): bool
    {
        return $this->settings->get(self::KEY_ENABLED, '0') === '1';
    }

    /** @return array{enabled: bool, site_key: string, secret_saved: bool, configured: bool} */
    public function values(): array
    {
        $siteKey = (string) $this->settings->get(self::KEY_SITE, '');

        return [
            'enabled' => $this->enabled(),
            'site_key' => $siteKey,
            'secret_saved' => $this->settings->get(self::KEY_SECRET, '') !== '',
            'configured' => $this->validKey($siteKey) && $this->secret() !== null && $this->hostname() !== null,
        ];
    }

    /** Blank secret retains the previous encrypted value. */
    public function update(bool $enabled, string $siteKey, ?string $newSecret): void
    {
        $siteKey = trim($siteKey);
        $newSecret = trim((string) $newSecret);

        if (($siteKey !== '' && ! $this->validKey($siteKey))
            || ($newSecret !== '' && ! $this->validKey($newSecret))) {
            throw new DomainException('Invalid Turnstile key.');
        }

        if ($enabled && (! $this->validKey($siteKey)
            || ($newSecret === '' && $this->secret() === null)
            || $this->hostname() === null)) {
            throw new DomainException('Turnstile configuration is incomplete.');
        }

        $values = [
            self::KEY_ENABLED => $enabled ? '1' : '0',
            self::KEY_SITE => $siteKey,
        ];

        if ($newSecret !== '') {
            $values[self::KEY_SECRET] = Crypt::encryptString($newSecret);
        }

        $this->settings->setMany($values);
    }

    /**
     * Bind the challenge to a session and a server-selected action without storing tokens.
     * The caller must pass the session's own CSRF token, never a submitted token.
     */
    public function challengeData(string $sessionToken, string $action): string
    {
        if ($sessionToken === '' || ! $this->validAction($action)) {
            return '';
        }

        return hash_hmac('sha256', 'registration-turnstile:'.$action, $sessionToken);
    }

    /**
     * Verify a real challenge even when enforcement is disabled (administrator test).
     * Registration callers must skip this method only when enabled() is false.
     */
    public function verify(mixed $token, string $action, string $challenge): bool
    {
        if (! is_string($token) || trim($token) === '' || strlen($token) > 2048
            || ! $this->validAction($action) || preg_match('/\A[0-9a-f]{64}\z/', $challenge) !== 1) {
            return false;
        }

        $secret = $this->secret();
        $hostname = $this->hostname();
        if ($secret === null || $hostname === null
            || ! $this->validKey((string) $this->settings->get(self::KEY_SITE, ''))) {
            return false;
        }

        try {
            // Fixed destination, TLS verification, no redirects and no retry of single-use tokens.
            $response = Http::asForm()
                ->connectTimeout(3)
                ->timeout(5)
                ->withoutRedirecting()
                ->post(self::ENDPOINT, [
                    'secret' => $secret,
                    'response' => $token,
                ]);
        } catch (ConnectionException) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        $result = $response->json();

        return is_array($result)
            && ($result['success'] ?? null) === true
            && is_string($result['hostname'] ?? null)
            && strcasecmp($result['hostname'], $hostname) === 0
            && ($result['action'] ?? null) === $action
            && is_string($result['cdata'] ?? null)
            && hash_equals($challenge, $result['cdata']);
    }

    public function ensureVerified(Request $request, string $action): void
    {
        if (! $this->enabled()) {
            return;
        }

        if (! $this->verify(
            $request->input('cf-turnstile-response'),
            $action,
            $this->challengeData((string) $request->session()->token(), $action),
        )) {
            throw ValidationException::withMessages([
                'turnstile' => __('Could not verify the security challenge. Please try again.'),
            ]);
        }
    }

    private function validAction(string $action): bool
    {
        return in_array($action, [self::ACTION_REGISTRATION, self::ACTION_SOCIAL_EMAIL, self::ACTION_SOCIAL_REGISTRATION, self::ACTION_TEST], true);
    }

    private function validKey(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{1,256}\z/', $key) === 1;
    }

    private function secret(): ?string
    {
        $ciphertext = (string) $this->settings->get(self::KEY_SECRET, '');
        if ($ciphertext === '') {
            return null;
        }

        try {
            $secret = Crypt::decryptString($ciphertext);

            return $this->validKey($secret) ? $secret : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private function hostname(): ?string
    {
        // Use the canonical configured domain, never a client-controlled Host header.
        $url = parse_url((string) config('app.url'));
        if (! is_array($url) || ! in_array($url['scheme'] ?? null, ['http', 'https'], true)
            || ! isset($url['host']) || $url['host'] === ''
            || isset($url['user']) || isset($url['pass'])) {
            return null;
        }

        return strtolower($url['host']);
    }
}
