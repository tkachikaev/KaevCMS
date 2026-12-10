<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KaevCMS\Modules\Donations\Data\PaymentCheckout;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use LogicException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Durable single-Create claim and independently checked payment evidence.
 */
final class BetaTransferInvoiceOperations
{
    private const TABLE = 'module_donation_betatransfer_attempts';

    public function __construct(
        private readonly BetaTransferInvoiceApi $api,
        private readonly DonationProviderSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string,string> $credentials */
    public function create(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials): PaymentCheckout
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('BetaTransfer checkout requires a committed order.');
        }
        $this->api->preflight($intent, $credentials);
        $candidate = DonationOrder::query()->findOrFail($preparation->order_id);
        $claim = DB::transaction(function () use ($candidate, $preparation, $intent, $credentials): stdClass {
            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $this->assertTerms($order, $prepared, $intent, $credentials);
            $this->assertNewCheckoutAllowed($user, $order, $credentials);
            $row = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->first();
            if ($row !== null) {
                $this->assertAttempt($row, $intent, $credentials);
                $this->assertReusable($row);

                return $row;
            }
            if ($order->expires_at->getTimestamp() - now()->getTimestamp() < 30) {
                throw new LogicException('BetaTransfer order is too close to expiry.');
            }
            $id = DB::table(self::TABLE)->insertGetId([
                'preparation_id' => $prepared->id, 'order_uuid' => $intent->orderUuid,
                'merchant_reference' => BetaTransferInvoiceApi::reference($intent->orderUuid),
                'merchant_key_hash' => $this->merchantHash($credentials),
                'amount_minor' => $intent->amountMinor, 'currency_code' => $intent->currencyCode,
                'currency_exponent' => $intent->currencyExponent, 'status' => 'creating',
                'checkout_until' => $order->expires_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->auditState($intent, 'creating', null);

            return DB::table(self::TABLE)->where('id', $id)->firstOrFail();
        }, 3);
        if ($claim->status === 'created') {
            return $this->checkout($preparation, $intent, $credentials, $claim);
        }
        try {
            $invoice = $this->api->createInvoice($intent, $credentials);
        } catch (Throwable $error) {
            DB::table(self::TABLE)->where('id', $claim->id)->where('status', 'creating')
                ->update(['status' => 'create_unknown', 'updated_at' => now()]);
            throw $error;
        }
        // Persist the provider ID before any second HTTP request. A crash or
        // failed lookup cannot cause a second Create.
        DB::transaction(function () use ($claim, $invoice, $credentials): void {
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($this->settings->credentialsForDriver('betatransfer') !== $credentials
                || (Schema::hasTable('module_donation_betatransfer_admin_tests')
                    && DB::table('module_donation_betatransfer_admin_tests')->where('payment_id', $invoice['id'])->exists())
                || DB::table(self::TABLE)->where('id', $claim->id)->where('status', 'creating')->update([
                    'payment_id' => $invoice['id'], 'checkout_url' => $invoice['url'],
                    'status' => 'created_unverified', 'updated_at' => now(),
                ]) !== 1) {
                throw new RuntimeException('BetaTransfer Create claim changed.');
            }
        }, 3);
        $remote = $this->reconcile($preparation, $intent, $credentials, $invoice['id']);
        if ($remote['localStatus'] !== 'created') {
            throw new RuntimeException('BetaTransfer payment requires reconciliation.');
        }
        $row = DB::table(self::TABLE)->where('id', $claim->id)->firstOrFail();

        return $this->checkout($preparation, $intent, $credentials, $row);
    }

    /**
     * Lookup by the original merchant reference when Create was uncertain;
     * otherwise by the saved provider ID. Never Create during recovery.
     *
     * @param  array<string,string>  $credentials
     * @return array{id:string,status:string,amountMinor:?int,paidMinor:?int,orderMinor:?int,referenceConfirmed:bool,reportedCurrency:string,rawAmount:string,rawPaid:?string,rawOrder:?string,localStatus:string}
     */
    public function reconcile(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials, ?string $expectedId = null, ?int $signedAmount = null): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('BetaTransfer recovery requires a committed order.');
        }
        $order = DonationOrder::query()->findOrFail($preparation->order_id);
        $this->assertTerms($order, $preparation, $intent, $credentials);
        $attempt = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->firstOrFail();
        $this->assertAttempt($attempt, $intent, $credentials);
        if (($expectedId !== null && (! BetaTransferInvoiceApi::validId($expectedId)
                    || ($attempt->payment_id !== null && $attempt->payment_id !== $expectedId)))
            || ($attempt->status === 'creating' && CarbonImmutable::parse((string) $attempt->created_at)->greaterThan(now()->subMinutes(2)))) {
            throw new RuntimeException('BetaTransfer payment evidence is not ready.');
        }
        $remote = $this->api->lookup($intent, $credentials, $attempt->payment_id ?? $expectedId, $attempt->payment_id !== null);
        $state = DB::transaction(function () use ($order, $preparation, $intent, $credentials, $attempt, $remote, $signedAmount): string {
            User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $lockedOrder = DonationOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->whereKey($preparation->id)->lockForUpdate()->firstOrFail();
            $this->assertTerms($lockedOrder, $prepared, $intent, $credentials);
            $row = DB::table(self::TABLE)->where('id', $attempt->id)->lockForUpdate()->firstOrFail();
            $this->assertAttempt($row, $intent, $credentials);
            if (Schema::hasTable('module_donation_betatransfer_admin_tests')
                && DB::table('module_donation_betatransfer_admin_tests')->where('payment_id', $remote['id'])->exists()) {
                throw new RuntimeException('BetaTransfer diagnostic payment cannot settle a player order.');
            }
            if ($row->status !== $attempt->status || $row->payment_id !== $attempt->payment_id
                || (int) $row->evidence_revision !== (int) $attempt->evidence_revision
                || ($row->payment_id !== null && $row->payment_id !== $remote['id'])) {
                throw new RuntimeException('BetaTransfer payment evidence changed.');
            }
            // A balance amount is not proof of the payer amount. Until the
            // modern contract is confirmed, only exact, same-currency amounts
            // can be eligible for automatic settlement, without guessing fees.
            $exact = $remote['referenceConfirmed'] && $remote['reportedCurrency'] === $intent->currencyCode
                && $remote['amountMinor'] === $intent->amountMinor
                && $remote['paidMinor'] === $intent->amountMinor
                && ($remote['orderMinor'] === null || $remote['orderMinor'] === $intent->amountMinor)
                && ($signedAmount === null || $signedAmount === $remote['amountMinor']);
            $next = match (true) {
                $remote['status'] === 'success' && $exact => 'payment_verified',
                $remote['status'] === 'success' => 'review',
                $remote['status'] === 'verification' => 'verification',
                ! $remote['referenceConfirmed'] || $remote['reportedCurrency'] !== $intent->currencyCode => 'review',
                in_array($remote['status'], ['partial_payment', 'checkPayment'], true) => 'review',
                in_array($remote['status'], ['new', 'pending', 'processing'], true)
                    && $remote['amountMinor'] === $intent->amountMinor
                    && BetaTransferInvoiceApi::validCheckoutUrl($row->checkout_url) => 'created',
                in_array($remote['status'], ['new', 'pending', 'processing'], true) => 'created_unverified',
                default => 'closed',
            };
            if (in_array($row->status, ['payment_reported', 'payment_verified', 'confirmed', 'review', 'verification', 'closed'], true)
                && in_array($next, ['created', 'created_unverified'], true)) {
                // A stale pending reply must not reopen an order or leave a
                // stale verified state eligible for a concurrent settlement.
                $next = $row->status === 'closed' ? 'closed' : 'review';
            }
            if (in_array($row->status, ['payment_reported', 'payment_verified', 'confirmed', 'review'], true) && in_array($next, ['closed', 'verification'], true)) {
                $next = 'review';
            }
            if ($row->status === 'confirmed' && $next === 'payment_verified') {
                $next = 'confirmed';
            }
            if ($row->status === 'review' && $next === 'payment_verified'
                && DB::table('module_donation_payment_receipts')->where('preparation_id', $prepared->id)
                    ->where('status', 'credited')->exists()) {
                // A dispute after credit remains visible for manual review.
                // No provider status automatically debits or hides that history.
                $next = 'review';
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'payment_id' => $remote['id'], 'status' => $next, 'remote_status' => $remote['status'],
                'reported_amount_minor' => $remote['amountMinor'], 'reported_paid_minor' => $remote['paidMinor'],
                'reported_order_minor' => $remote['orderMinor'],
                'reported_currency_code' => $remote['reportedCurrency'], 'reported_amount_raw' => $remote['rawAmount'],
                'reported_paid_raw' => $remote['rawPaid'], 'reported_order_raw' => $remote['rawOrder'],
                'reference_confirmed' => $remote['referenceConfirmed'],
                'evidence_revision' => (int) $row->evidence_revision + 1, 'updated_at' => now(),
            ]);
            if ($row->status !== $next || $row->payment_id === null) {
                $this->auditState($intent, $next, $remote['id']);
            }

            return $next;
        }, 3);

        return [...$remote, 'localStatus' => $state];
    }

    /** Operator notes do not alter payment, receipt or wallet state. */
    public function noteReview(Admin $admin, string $uuid, string $note, int $revision): void
    {
        $current = auth('admin')->user();
        if (! $current instanceof Admin || (int) $current->getKey() !== (int) $admin->getKey()
            || ! $admin->is_active || ! in_array($admin->role, [AdminRole::Owner, AdminRole::Administrator], true)) {
            throw new AuthorizationException;
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 1000 || $revision < 0) {
            throw new \InvalidArgumentException('Invalid BetaTransfer review note.');
        }
        $candidate = DonationOrder::query()->where('order_uuid', $uuid)->firstOrFail();
        DB::transaction(function () use ($admin, $candidate, $uuid, $note, $revision): void {
            User::query()->whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $order = DonationOrder::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $prepared = DonationPaymentPreparation::query()->where('order_id', $order->id)
                ->where('provider_code', 'betatransfer')->lockForUpdate()->firstOrFail();
            $row = DB::table(self::TABLE)->where('preparation_id', $prepared->id)->lockForUpdate()->firstOrFail();
            if ($row->order_uuid !== $uuid || $row->status !== 'review' || (int) $row->evidence_revision !== $revision) {
                throw new LogicException('BetaTransfer review evidence changed.');
            }
            if ($row->review_note === $note && (int) $row->review_admin_id === (int) $admin->getKey()) {
                return;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'review_note' => $note, 'review_admin_id' => $admin->getKey(), 'review_noted_at' => now(),
                'evidence_revision' => $revision + 1, 'updated_at' => now(),
            ]);
            if ($this->audit->success('module', 'donations.betatransfer_review_noted', $admin, 'donation-order', [
                'order_uuid' => $uuid, 'payment_id' => $row->payment_id, 'note' => $note,
            ]) === null) {
                throw new RuntimeException('Unable to audit BetaTransfer review note.');
            }
        }, 3);
    }

    /**
     * Read-only, no HTTP; called before exposing an existing checkout.
     *
     * @param  array<string,string>  $credentials
     */
    public function assertOpenable(DonationPaymentPreparation $preparation, array $credentials): void
    {
        $row = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->first();
        if ($row !== null) {
            if ($row->merchant_key_hash !== $this->merchantHash($credentials)
                || $row->merchant_reference !== $preparation->provider_label
                || $row->currency_code !== $preparation->currency_code
                || (int) $row->amount_minor !== $preparation->payer_amount_minor) {
                throw new LogicException('BetaTransfer checkout terms changed.');
            }
            $this->assertReusable($row);
        }
    }

    /** @param array<string,string> $credentials */
    public function assertCheckout(PaymentCheckout $checkout, PaymentIntent $intent, array $credentials, string $reference): void
    {
        $order = DonationOrder::query()->where('order_uuid', $intent->orderUuid)->firstOrFail();
        $preparation = DonationPaymentPreparation::query()->where('order_id', $order->id)->firstOrFail();
        $row = DB::table(self::TABLE)->where('preparation_id', $preparation->id)->firstOrFail();
        $current = $this->checkout($preparation, $intent, $credentials, $row);
        if ($reference !== $preparation->provider_label || $checkout->method !== 'GET' || $checkout->fields !== []
            || $checkout->providerPaymentId !== $current->providerPaymentId || $checkout->redirectUrl !== $current->redirectUrl) {
            throw new LogicException('Invalid BetaTransfer checkout.');
        }
    }

    /** @param array<string,string> $credentials */
    private function checkout(DonationPaymentPreparation $preparation, PaymentIntent $intent, array $credentials, stdClass $row): PaymentCheckout
    {
        $order = DonationOrder::query()->findOrFail($preparation->order_id);
        $user = User::query()->whereKey($order->user_id)->firstOrFail();
        $this->assertTerms($order, $preparation, $intent, $credentials);
        $this->assertNewCheckoutAllowed($user, $order, $credentials);
        // A recovery or callback may have changed the attempt since the claim.
        $current = DB::table(self::TABLE)->where('id', $row->id)->where('preparation_id', $preparation->id)->firstOrFail();
        $this->assertAttempt($current, $intent, $credentials);
        $this->assertReusable($current);

        return new PaymentCheckout((string) $current->payment_id, (string) $current->checkout_url);
    }

    /** @param array<string,string> $credentials */
    private function assertTerms(DonationOrder $order, DonationPaymentPreparation $prepared, PaymentIntent $intent, array $credentials): void
    {
        $order->bonusSnapshot();
        if ($prepared->order_id !== $order->id || $prepared->provider_code !== 'betatransfer'
            || $prepared->mode !== 'live' || $prepared->checkout_method !== 'GET'
            || $prepared->provider_label !== BetaTransferInvoiceApi::reference($intent->orderUuid)
            || $order->order_uuid !== $intent->orderUuid || $prepared->payer_amount_minor !== $order->total_minor
            || $prepared->currency_code !== $order->currency_code || $intent->currencyCode !== $order->currency_code
            || $intent->amountMinor !== $order->total_minor || $intent->currencyExponent !== $order->exponent
            || $intent->coins !== $order->coins || $this->settings->credentialsForDriver('betatransfer') !== $credentials) {
            throw new LogicException('BetaTransfer preparation does not match the immutable order.');
        }
    }

    /** @param array<string,string> $credentials */
    private function assertNewCheckoutAllowed(User $user, DonationOrder $order, array $credentials): void
    {
        if (! $user->is_active || ! DonationPaymentCheckout::enabled() || ! DonationPaymentCheckout::allowedForUser($user)
            || ! app(DonationSettings::class)->isVisibleToPlayers()
            || ! $this->settings->isAvailableForLivePayment('betatransfer', $order->currency_code)
            || $this->settings->credentialsForDriver('betatransfer') !== $credentials
            || $order->status !== DonationOrder::DRAFT || $order->expires_at === null || $order->expires_at->isPast()
            || DB::table('module_donation_payment_receipts')->where('order_id', $order->id)->exists()) {
            throw new LogicException('BetaTransfer checkout is closed.');
        }
    }

    /** @param array<string,string> $credentials */
    private function assertAttempt(stdClass $row, PaymentIntent $intent, array $credentials): void
    {
        if ($row->order_uuid !== $intent->orderUuid || $row->merchant_reference !== BetaTransferInvoiceApi::reference($intent->orderUuid)
            || $row->merchant_key_hash !== $this->merchantHash($credentials) || (int) $row->amount_minor !== $intent->amountMinor
            || $row->currency_code !== $intent->currencyCode || (int) $row->currency_exponent !== $intent->currencyExponent) {
            throw new LogicException('BetaTransfer attempt does not match the order or merchant key.');
        }
    }

    private function assertReusable(stdClass $row): void
    {
        if ($row->status !== 'created' || ! BetaTransferInvoiceApi::validId($row->payment_id)
            || ! BetaTransferInvoiceApi::validCheckoutUrl($row->checkout_url)
            || CarbonImmutable::parse((string) $row->checkout_until)->isPast()) {
            throw new LogicException('BetaTransfer invoice requires reconciliation; a new Create is forbidden.');
        }
    }

    /** @param array<string,string> $credentials */
    private function merchantHash(array $credentials): string
    {
        // The API key is the only stable merchant scope exposed by this API.
        // Store a digest rather than a credential; do not silently rebind.
        return hash('sha256', $credentials['api_key']);
    }

    private function auditState(PaymentIntent $intent, string $state, ?string $id): void
    {
        if ($this->audit->system('module', 'donations.betatransfer_'.$state, 'donation-order', [
            'order_uuid' => $intent->orderUuid, 'payment_id' => $id,
        ]) === null) {
            throw new RuntimeException('Unable to audit BetaTransfer evidence.');
        }
    }
}
