<?php

namespace KaevCMS\Modules\Donations\Providers;

use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\PaymentProvider;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Services\AntilopayKeys;
use LogicException;

/** Credential setup and signed read-only diagnostics. Payment routing follows the invoice integration. */
final class AntilopayProvider implements PaymentProvider
{
    public function code(): string
    {
        return 'antilopay';
    }

    public function name(): string
    {
        return 'Antilopay';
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
            'project_id' => ['label' => __('module-donations::messages.antilopay_project_id'), 'secret' => false, 'required' => true],
            'secret_id' => ['label' => __('module-donations::messages.antilopay_secret_id'), 'secret' => true, 'required' => true],
            'secret_key' => ['label' => __('module-donations::messages.antilopay_secret_key'), 'secret' => true, 'required' => true],
            'callback_key' => ['label' => __('module-donations::messages.antilopay_callback_key'), 'secret' => true, 'required' => true],
        ];
    }

    public function assertConfiguration(array $credentials, string $mode): void
    {
        if ($mode !== 'live'
            || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $credentials['project_id'] ?? '') !== 1
            || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $credentials['secret_id'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid Antilopay project or secret identifier.');
        }
        AntilopayKeys::privateKey($credentials['secret_key'] ?? '');
        AntilopayKeys::publicKey($credentials['callback_key'] ?? '');
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('Antilopay checkout is not implemented.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('Antilopay settlement is not implemented.');
    }
}
