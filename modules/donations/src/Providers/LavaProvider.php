<?php

namespace KaevCMS\Modules\Donations\Providers;

use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\PaymentProvider;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use LogicException;

/** Configuration only; deliberately not a routable checkout driver. */
final class LavaProvider implements PaymentProvider
{
    public function code(): string
    {
        return 'lava';
    }

    public function name(): string
    {
        return 'LAVA';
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
            'shop_id' => ['label' => __('module-donations::messages.lava_shop_id'), 'secret' => false, 'required' => true],
            'api_key' => ['label' => __('module-donations::messages.lava_api_key'), 'secret' => true, 'required' => true],
            'webhook_key' => ['label' => __('module-donations::messages.lava_webhook_key'), 'secret' => true, 'required' => true],
        ];
    }

    public function assertConfiguration(array $credentials, string $mode): void
    {
        if ($mode !== 'live' || ! Str::isUuid($credentials['shop_id'] ?? '')) {
            throw new InvalidArgumentException('Invalid LAVA configuration.');
        }

        foreach (['api_key', 'webhook_key'] as $field) {
            if (preg_match('/\A[\x21-\x7e]{8,1024}\z/D', $credentials[$field] ?? '') !== 1) {
                throw new InvalidArgumentException('Invalid LAVA configuration.');
            }
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('LAVA checkout is not available.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('LAVA settlement is not available.');
    }
}
