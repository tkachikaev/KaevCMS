<?php

namespace KaevCMS\Modules\Donations\Providers;

use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\PaymentProvider;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use LogicException;

/** Configuration and read-only diagnostics only; not a routable checkout driver. */
final class PrimePaymentsProvider implements PaymentProvider
{
    public function code(): string
    {
        return 'primepayments';
    }

    public function name(): string
    {
        return 'PrimePayments';
    }

    public function supportedCurrencies(): array
    {
        return ['RUB']; // Restrict initial scope until currency reconciliation is proven.
    }

    public function supportsTestMode(): bool
    {
        return false;
    }

    public function credentialFields(): array
    {
        return [
            'project_id' => ['label' => __('module-donations::messages.primepayments_project_id'), 'secret' => false, 'required' => true],
            'secret_1' => ['label' => __('module-donations::messages.primepayments_secret_1'), 'secret' => true, 'required' => true],
            'secret_2' => ['label' => __('module-donations::messages.primepayments_secret_2'), 'secret' => true, 'required' => true],
        ];
    }

    public function assertConfiguration(array $credentials, string $mode): void
    {
        if ($mode !== 'live' || preg_match('/\A[1-9][0-9]{0,19}\z/D', $credentials['project_id'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid PrimePayments project configuration.');
        }
        foreach (['secret_1', 'secret_2'] as $field) {
            $value = $credentials[$field] ?? '';
            if (preg_match('/\A[\x21-\x7e]{8,1024}\z/D', $value) !== 1 || $value === 'test_API') {
                throw new InvalidArgumentException('Invalid PrimePayments merchant credential.');
            }
        }
        if ($credentials['secret_1'] === $credentials['secret_2']) {
            throw new InvalidArgumentException('PrimePayments requires independent signing secrets.');
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('PrimePayments checkout is not implemented.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('PrimePayments settlement is not implemented.');
    }
}
