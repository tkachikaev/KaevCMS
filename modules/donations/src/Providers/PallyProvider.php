<?php

namespace KaevCMS\Modules\Donations\Providers;

use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\PaymentProvider;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use LogicException;

/** Merchant configuration and read-only diagnostics. Checkout contract follows separately. */
final class PallyProvider implements PaymentProvider
{
    public function code(): string
    {
        return 'pally';
    }

    public function name(): string
    {
        return 'Pally';
    }

    public function supportedCurrencies(): array
    {
        return ['RUB'];
    }

    public function supportsTestMode(): bool
    {
        return false;
    }

    public function credentialFields(): array
    {
        return [
            'shop_id' => ['label' => __('module-donations::messages.pally_shop_id'), 'secret' => false, 'required' => true],
            'api_token' => ['label' => __('module-donations::messages.pally_api_token'), 'secret' => true, 'required' => true],
            'signature_token' => ['label' => __('module-donations::messages.pally_signature_token'), 'secret' => true, 'required' => false],
        ];
    }

    public function assertConfiguration(array $credentials, string $mode): void
    {
        if ($mode !== 'live' || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $credentials['shop_id'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid Pally shop configuration.');
        }
        // Bearer tokens may include the numeric prefix and pipe used by Pally.
        // Control characters and whitespace cannot enter HTTP headers.
        if (preg_match('/\A[\x21-\x7e]{1,1024}\z/D', $credentials['api_token'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid Pally API token.');
        }
        $signature = $credentials['signature_token'] ?? '';
        if ($signature !== '' && preg_match('/\A[\x21-\x7e]{1,1024}\z/D', $signature) !== 1) {
            throw new InvalidArgumentException('Invalid Pally signature token.');
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('Pally checkout is not implemented yet.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('Pally notification verification is not implemented yet.');
    }
}
