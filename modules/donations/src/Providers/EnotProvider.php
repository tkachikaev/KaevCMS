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

/** Connection settings only; no reviewed payment or notification flow yet. */
final class EnotProvider implements PaymentProvider
{
    public function code(): string
    {
        return 'enot';
    }

    public function name(): string
    {
        return 'ENOT';
    }

    public function supportedCurrencies(): array
    {
        return ['RUB', 'USD', 'EUR', 'UAH'];
    }

    public function supportsTestMode(): bool
    {
        return false;
    }

    public function credentialFields(): array
    {
        return [
            'shop_id' => ['label' => __('module-donations::messages.enot_shop_id'), 'secret' => false, 'required' => true],
            'api_key' => ['label' => __('module-donations::messages.enot_api_key'), 'secret' => true, 'required' => true],
            'webhook_key' => ['label' => __('module-donations::messages.enot_webhook_key'), 'secret' => true, 'required' => true],
        ];
    }

    public function assertConfiguration(array $credentials, string $mode): void
    {
        if ($mode !== 'live' || ! Str::isUuid($credentials['shop_id'] ?? '')) {
            throw new InvalidArgumentException('Invalid ENOT configuration.');
        }

        foreach (['api_key', 'webhook_key'] as $field) {
            $value = $credentials[$field] ?? '';
            if (preg_match('/\A[\x21-\x7e]{1,1024}\z/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid ENOT configuration.');
            }
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('ENOT payments are not available.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('ENOT notifications are not available.');
    }
}
