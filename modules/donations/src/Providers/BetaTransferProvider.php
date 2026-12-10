<?php

namespace KaevCMS\Modules\Donations\Providers;

use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\DeferredCheckoutProvider;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Data\VerifiedPayment;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\BetaTransferInvoiceApi;
use KaevCMS\Modules\Donations\Services\BetaTransferInvoiceOperations;
use KaevCMS\Modules\Donations\Services\BetaTransferVerification;
use KaevCMS\Modules\Donations\Services\DonationCurrencyRegistry;
use LogicException;

/** Deferred hosted checkout; activation remains closed until acceptance. */
final class BetaTransferProvider implements DeferredCheckoutProvider
{
    public function code(): string
    {
        return 'betatransfer';
    }

    public function name(): string
    {
        return 'BetaTransfer';
    }

    public function supportedCurrencies(): array
    {
        // BetaTransfer order currencies are merchant-specific, not the
        // currencies held in the merchant's balance. This is the CMS candidate
        // set; the account API reports which candidates the merchant can use.
        return array_column(app(DonationCurrencyRegistry::class)->all(), 'code');
    }

    public function supportsTestMode(): bool
    {
        return false;
    }

    public function credentialFields(): array
    {
        return [
            'api_key' => ['label' => __('module-donations::messages.betatransfer_api_key'), 'secret' => true, 'required' => true],
            'api_secret' => ['label' => __('module-donations::messages.betatransfer_api_secret'), 'secret' => true, 'required' => true],
        ];
    }

    public function assertConfiguration(array $credentials, string $mode): void
    {
        if ($mode !== 'live') {
            throw new InvalidArgumentException('Unsupported BetaTransfer mode.');
        }
        foreach (['api_key', 'api_secret'] as $field) {
            $value = $credentials[$field] ?? null;
            // Do not assume a fixed provider key encoding. Reject whitespace,
            // control characters and oversized input before signing a request.
            if (! is_string($value) || preg_match('/\A[\x21-\x7e]{1,512}\z/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid BetaTransfer credentials.');
            }
        }
    }

    public function referenceForOrder(string $orderUuid): string
    {
        return BetaTransferInvoiceApi::reference($orderUuid);
    }

    public function referenceFromCallback(ProviderCallback $callback): string
    {
        return BetaTransferVerification::payload($callback)['orderId'];
    }

    public function callbackRouteName(): string
    {
        return 'payments.betatransfer.notify';
    }

    public function createServerCheckout(PaymentIntent $intent, array $credentials, DonationPaymentPreparation $preparation): PaymentCheckout
    {
        $this->assertConfiguration($credentials, 'live');

        return app(BetaTransferInvoiceOperations::class)->create($preparation, $intent, $credentials);
    }

    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $this->assertConfiguration($credentials, 'live');
        app(BetaTransferInvoiceOperations::class)->assertCheckout($checkout, $intent, $credentials, $reference);
    }

    public function beginPayment(PaymentIntent $intent, array $credentials, string $mode): PaymentCheckout
    {
        throw new LogicException('BetaTransfer requires a committed deferred invoice.');
    }

    public function verifyCallback(ProviderCallback $callback, array $credentials, string $mode): VerifiedPayment
    {
        throw new LogicException('BetaTransfer requires its dedicated verification endpoint.');
    }
}
