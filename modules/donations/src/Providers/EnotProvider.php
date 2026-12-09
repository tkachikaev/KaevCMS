<?php

namespace KaevCMS\Modules\Donations\Providers;

use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\DeferredCheckoutProvider;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\EnotInvoiceOperations;
use KaevCMS\Modules\Donations\Services\EnotPaymentVerification;
use LogicException;
use RuntimeException;

/** Server-created checkout and authenticated settlement. */
final class EnotProvider implements DeferredCheckoutProvider
{
    public function code(): string
    {
        return 'enot';
    }

    public function name(): string
    {
        return 'ENOT.io';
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
            if (preg_match('/\A[\x21-\x7e]{8,1024}\z/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid ENOT configuration.');
            }
        }
    }

    public function referenceForOrder(string $orderUuid): string
    {
        if (! Str::isUuid($orderUuid) || $orderUuid !== strtolower($orderUuid)) {
            throw new InvalidArgumentException('Invalid ENOT reference.');
        }

        return $orderUuid;
    }

    public function referenceFromCallback(ProviderCallback $callback): string
    {
        return $this->referenceForOrder((string) EnotPaymentVerification::payload($callback)['order_id']);
    }

    public function callbackRouteName(): string
    {
        return 'payments.enot.notify';
    }

    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $this->assertConfiguration($credentials, 'live');
        app(EnotInvoiceOperations::class)->assertCheckout($checkout, $intent, $credentials, $reference);
    }

    public function createServerCheckout(PaymentIntent $intent, array $credentials, DonationPaymentPreparation $preparation): PaymentCheckout
    {
        $this->assertConfiguration($credentials, 'live');
        try {
            return app(EnotInvoiceOperations::class)->create($preparation, $intent, $credentials);
        } catch (RuntimeException) {
            // No provider error body, credentials or transport exception reaches the player.
            throw new LogicException('ENOT checkout requires reconciliation.');
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('ENOT checkout requires a committed deferred invoice.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        return app(EnotPaymentVerification::class)->verifySuccess($callback, $credentials, $mode);
    }
}
