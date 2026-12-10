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
use KaevCMS\Modules\Donations\Services\PallyInvoiceOperations;
use KaevCMS\Modules\Donations\Services\PallyVerification;
use LogicException;
use RuntimeException;

/** Server-created checkout and independently verified payment settlement. */
final class PallyProvider implements DeferredCheckoutProvider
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
        return ['RUB', 'USD', 'EUR'];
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

    public function referenceForOrder(string $orderUuid): string
    {
        if (! Str::isUuid($orderUuid) || $orderUuid !== strtolower($orderUuid)) {
            throw new InvalidArgumentException('Invalid Pally reference.');
        }

        return $orderUuid;
    }

    public function referenceFromCallback(ProviderCallback $callback): string
    {
        return $this->referenceForOrder(PallyVerification::payload($callback)['InvId']);
    }

    public function callbackRouteName(): string
    {
        return 'payments.pally.notify';
    }

    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $this->assertConfiguration($credentials, 'live');
        app(PallyInvoiceOperations::class)->assertCheckout($checkout, $intent, $credentials, $reference);
    }

    public function createServerCheckout(PaymentIntent $intent, array $credentials, DonationPaymentPreparation $preparation): PaymentCheckout
    {
        $this->assertConfiguration($credentials, 'live');
        try {
            return app(PallyInvoiceOperations::class)->create($preparation, $intent, $credentials);
        } catch (RuntimeException) {
            throw new LogicException('Pally checkout requires reconciliation.');
        }
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('Pally checkout requires a committed deferred invoice.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('Pally requires its dedicated verification endpoint.');
    }
}
