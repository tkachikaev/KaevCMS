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
use KaevCMS\Modules\Donations\Services\LavaInvoiceOperations;
use KaevCMS\Modules\Donations\Services\LavaPaymentVerification;
use LogicException;
use RuntimeException;

/** Server-created checkout and authenticated settlement. */
final class LavaProvider implements DeferredCheckoutProvider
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
            $value = $credentials[$field] ?? '';
            if (preg_match('/\A[\x21-\x7e]{8,1024}\z/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid LAVA configuration.');
            }
        }
    }

    public function referenceForOrder(string $orderUuid): string
    {
        if (! Str::isUuid($orderUuid) || $orderUuid !== strtolower($orderUuid)) {
            throw new InvalidArgumentException('Invalid LAVA reference.');
        }

        return $orderUuid;
    }

    public function referenceFromCallback(ProviderCallback $callback): string
    {
        return $this->referenceForOrder((string) LavaPaymentVerification::payload($callback)['order_id']);
    }

    public function callbackRouteName(): string
    {
        return 'payments.lava.notify';
    }

    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $this->assertConfiguration($credentials, 'live');
        app(LavaInvoiceOperations::class)->assertCheckout($checkout, $intent, $credentials, $reference);
    }

    public function createServerCheckout(PaymentIntent $intent, array $credentials, DonationPaymentPreparation $preparation): PaymentCheckout
    {
        $this->assertConfiguration($credentials, 'live');
        try {
            return app(LavaInvoiceOperations::class)->create($preparation, $intent, $credentials);
        } catch (RuntimeException) {
            // No provider error body, credentials or transport exception reaches the player.
            throw new LogicException('LAVA checkout requires reconciliation.');
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('LAVA checkout requires a committed deferred invoice.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        return app(LavaPaymentVerification::class)->verifySuccess($callback, $credentials, $mode);
    }
}
