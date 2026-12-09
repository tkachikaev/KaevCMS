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
use KaevCMS\Modules\Donations\Services\AntilopayInvoiceOperations;
use KaevCMS\Modules\Donations\Services\AntilopayKeys;
use KaevCMS\Modules\Donations\Services\AntilopayVerification;
use LogicException;
use RuntimeException;

/** Server-created checkout and independently verified payment settlement. */
final class AntilopayProvider implements DeferredCheckoutProvider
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

    public function referenceForOrder(string $orderUuid): string
    {
        if (! Str::isUuid($orderUuid) || $orderUuid !== strtolower($orderUuid)) {
            throw new InvalidArgumentException('Invalid Antilopay reference.');
        }

        return $orderUuid;
    }

    public function referenceFromCallback(ProviderCallback $callback): string
    {
        return $this->referenceForOrder(AntilopayVerification::payload($callback)['order_id']);
    }

    public function callbackRouteName(): string
    {
        return 'payments.antilopay.notify';
    }

    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $this->assertConfiguration($credentials, 'live');
        app(AntilopayInvoiceOperations::class)->assertCheckout($checkout, $intent, $credentials, $reference);
    }

    public function createServerCheckout(PaymentIntent $intent, array $credentials, DonationPaymentPreparation $preparation): PaymentCheckout
    {
        $this->assertConfiguration($credentials, 'live');
        try {
            return app(AntilopayInvoiceOperations::class)->create($preparation, $intent, $credentials);
        } catch (RuntimeException) {
            throw new LogicException('Antilopay checkout requires reconciliation.');
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('Antilopay checkout requires a committed deferred invoice.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('Antilopay requires its dedicated verification endpoint.');
    }
}
