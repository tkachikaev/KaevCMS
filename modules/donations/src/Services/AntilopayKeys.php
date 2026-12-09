<?php

namespace KaevCMS\Modules\Donations\Services;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** RSA key parsing and signatures over the exact transmitted bytes. No keys are logged or returned to the browser. */
final class AntilopayKeys
{
    // The encrypted provider settings column is TEXT. Bound both PEM inputs.
    public const MAX_KEY_BYTES = 8192;

    public static function privateKey(string $value): OpenSSLAsymmetricKey
    {
        return self::parse($value, true);
    }

    public static function publicKey(string $value): OpenSSLAsymmetricKey
    {
        return self::parse($value, false);
    }

    private static function parse(string $value, bool $private): OpenSSLAsymmetricKey
    {
        if (! extension_loaded('openssl') || $value === '' || strlen($value) > self::MAX_KEY_BYTES
            || preg_match('/\A[\x09\x0a\x0d\x20-\x7e]+\z/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid Antilopay RSA key.');
        }
        $value = trim(str_replace("\r\n", "\n", $value));
        $labels = $private ? ['RSA PRIVATE KEY', 'PRIVATE KEY'] : ['PUBLIC KEY', 'RSA PUBLIC KEY'];
        $candidates = [];
        if (str_starts_with($value, '-----BEGIN ')) {
            foreach ($labels as $label) {
                if (preg_match('/\A-----BEGIN '.preg_quote($label, '/').'-----\s+([A-Za-z0-9+\/=\s]+)\s+-----END '.preg_quote($label, '/').'-----\z/D', $value, $parts) === 1) {
                    $candidates[] = self::pem($parts[1], $label);
                }
            }
        } else {
            // Antilopay may supply the Base64 body without PEM boundaries.
            foreach ($labels as $label) {
                $candidates[] = self::pem($value, $label);
            }
        }
        foreach ($candidates as $pem) {
            $key = $private ? @openssl_pkey_get_private($pem, '') : @openssl_pkey_get_public($pem);
            if ($key === false) {
                continue;
            }
            $details = openssl_pkey_get_details($key);
            if (is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA
                && ($details['bits'] ?? 0) >= 2048 && $details['bits'] <= 4096) {
                return $key;
            }
        }

        throw new InvalidArgumentException('Invalid Antilopay RSA key.');
    }

    private static function pem(string $body, string $label): string
    {
        $base64 = preg_replace('/[\x09\x0a\x0d\x20]+/', '', $body);
        if (! is_string($base64) || $base64 === '' || base64_decode($base64, true) === false
            || preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/D', $base64) !== 1) {
            throw new InvalidArgumentException('Invalid Antilopay RSA key encoding.');
        }

        return "-----BEGIN ".$label."-----\n".chunk_split($base64, 64, "\n")."-----END ".$label."-----\n";
    }

    public static function sign(string $body, string $privateKey): string
    {
        $signature = '';
        if (! openssl_sign($body, $signature, self::privateKey($privateKey), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Antilopay signing failed.');
        }

        return base64_encode($signature);
    }

    public static function verify(string $body, string $signature, string $publicKey): bool
    {
        if (strlen($signature) > 1024 || preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/D', $signature) !== 1) {
            return false;
        }
        $decoded = base64_decode($signature, true);

        return $decoded !== false && openssl_verify($body, $decoded, self::publicKey($publicKey), OPENSSL_ALGO_SHA256) === 1;
    }
}
