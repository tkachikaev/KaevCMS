<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Exceptions\PrimePaymentsApiException;
use KaevCMS\Modules\Donations\Http\Requests\SaveDonationCurrencyRateRequest;
use KaevCMS\Modules\Donations\Http\Requests\SaveDonationWorkspaceRequest;
use KaevCMS\Modules\Donations\Http\Requests\UpdateDonationLimitsRequest;
use KaevCMS\Modules\Donations\Http\Requests\UpdateDonationSettingsRequest;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Models\PayPalAttempt;
use KaevCMS\Modules\Donations\Services\AntilopayVerification;
use KaevCMS\Modules\Donations\Services\BetaTransferInvoiceOperations;
use KaevCMS\Modules\Donations\Services\BetaTransferVerification;
use KaevCMS\Modules\Donations\Services\DonationCurrencyRegistry;
use KaevCMS\Modules\Donations\Services\DonationMoney;
use KaevCMS\Modules\Donations\Services\DonationPaymentReviews;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\DonationWorkspace;
use KaevCMS\Modules\Donations\Services\EnotPaymentVerification;
use KaevCMS\Modules\Donations\Services\LavaPaymentVerification;
use KaevCMS\Modules\Donations\Services\PallyVerification;
use KaevCMS\Modules\Donations\Services\PayPalManualReconciliation;
use KaevCMS\Modules\Donations\Services\PrimePaymentsVerification;
use LogicException;

final class AdminDonationController extends Controller
{
    public function index(DonationWorkspace $workspace, AdminPathSettings $paths, DonationCurrencyRegistry $registry, DonationMoney $money): View
    {
        /** @var view-string $view */
        $view = 'module-donations::admin.index';

        $state = $workspace->read();
        $limits = ['min_coins' => $state['min_coins'], 'max_coins' => $state['max_coins']];

        return view($view, ['limits' => $limits,
            'showInAccount' => $state['show_in_account'],
            'snapshot' => $state['snapshot'],
            'adminPath' => $paths->path(),
            'rates' => $state['rates'],
            'currencies' => $registry->all(app()->getLocale()),
            'money' => $money,
            'registry' => $registry,
        ]);
    }

    public function saveWorkspace(SaveDonationWorkspaceRequest $request, DonationWorkspace $workspace, ModuleAdminAuthorizer $access, AdminPathSettings $paths): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.workspace.update', 'PUT', $admin);
        $workspace->save($request->validated(), $admin);

        return redirect()->route('admin.module-pages.donations.index', ['adminPath' => $paths->path()])
            ->with('status', __('module-donations::messages.workspace_saved'));
    }

    public function limits(
        UpdateDonationLimitsRequest $request,
        DonationRates $rates,
        ModuleAdminAuthorizer $access,
        AdminPathSettings $paths,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.limits.update', 'PUT', $admin);
        $validated = $request->validated();
        $rates->saveLimits((int) $validated['min_coins'], (int) $validated['max_coins'], $admin);

        return redirect()->route('admin.module-pages.donations.index', ['adminPath' => $paths->path()])
            ->with('status', __('module-donations::messages.limits_saved'));
    }

    public function rate(
        SaveDonationCurrencyRateRequest $request,
        DonationRates $rates,
        ModuleAdminAuthorizer $access,
        AdminPathSettings $paths,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.rates.store', 'POST', $admin);
        $validated = $request->validated();
        $rates->saveRate((string) $validated['currency_code'], (string) $validated['unit_price'],
            (bool) $validated['enabled'], $admin);

        return redirect()->route('admin.module-pages.donations.index', ['adminPath' => $paths->path()])
            ->with('status', __('module-donations::messages.rate_saved'));
    }

    public function update(
        UpdateDonationSettingsRequest $request,
        DonationSettings $settings,
        ModuleAdminAuthorizer $access,
        AdminPathSettings $paths,
    ): RedirectResponse {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.settings.update', 'PUT', $admin);

        $settings->updateVisibility((bool) $request->validated('show_in_account'), $admin);

        return redirect()->route('admin.module-pages.donations.index', ['adminPath' => $paths->path()])
            ->with('status', __('module-donations::messages.settings_saved'));
    }

    public function orders(Request $request, AdminPathSettings $paths, DonationMoney $money): View
    {
        $filters = validator($request->query(), [
            'status' => ['nullable', Rule::in(['draft', 'cancelled', 'expired', 'credited'])],
            'currency' => ['nullable', 'string', 'regex:/\A[A-Z]{3}\z/D'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'reported' => ['nullable', Rule::in(['1'])],
        ])->validate();
        $query = DonationOrder::query()->with('user:id,name,email');
        if (($filters['status'] ?? '') === 'expired') {
            $query->where(function ($query): void {
                $query->where('status', 'expired')
                    ->orWhere(function ($query): void {
                        $query->where('status', 'draft')->where('expires_at', '<=', now());
                    });
            });
        } elseif (($filters['status'] ?? '') === 'draft') {
            $query->where('status', 'draft')->where('expires_at', '>', now());
        } elseif (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (($filters['reported'] ?? '') === '1') {
            $query->whereIn('id', DB::table('module_donation_payment_review_events')->select('order_id'));
        }
        if (! empty($filters['currency'])) {
            $query->where('currency_code', $filters['currency']);
        }
        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        /** @var view-string $view */
        $view = 'module-donations::admin.orders';

        return view($view, [
            'orders' => $query->orderByDesc('id')->paginate(30)->withQueryString(),
            'filters' => $filters, 'money' => $money, 'adminPath' => $paths->path(),
        ]);
    }

    public function showOrder(string $orderUuid, AdminPathSettings $paths, DonationMoney $money): View
    {
        $order = DonationOrder::query()->with('user:id,name,email')->where('order_uuid', $orderUuid)->firstOrFail();
        $receipts = DB::table('module_donation_payment_receipts')->where('order_id', $order->id)
            ->orderByDesc('id')->limit(30)->get();
        $candidateIds = DB::table('module_donation_payment_preparations')->where('order_id', $order->id)->pluck('id');
        $recovery = DB::table('module_donation_recovery_candidates')->whereIn('preparation_id', $candidateIds)
            ->orderByDesc('id')->limit(30)->get();
        $reviews = DB::table('module_donation_payment_review_events as r')
            ->join('admins as a', 'a.id', '=', 'r.admin_id')
            ->where('r.order_id', $order->id)
            ->select(['r.id', 'r.receipt_id', 'r.kind', 'r.source', 'r.reason', 'r.created_at', 'a.name as admin_name'])
            ->orderByDesc('r.id')->limit(100)->get();
        $admin = auth('admin')->user();
        $enotAttempt = DB::table('module_donation_payment_preparations')->where('order_id', $order->id)
            ->where('provider_code', 'enot')->exists()
            ? DB::table('module_donation_enot_attempts')->where('order_uuid', $orderUuid)->first() : null;
        $lavaAttempt = Schema::hasTable('module_donation_lava_attempts')
            && DB::table('module_donation_payment_preparations')->where('order_id', $order->id)
                ->where('provider_code', 'lava')->exists()
            ? DB::table('module_donation_lava_attempts')->where('order_uuid', $orderUuid)->first() : null;
        $primepaymentsAttempt = Schema::hasTable('module_donation_primepayments_attempts')
            && DB::table('module_donation_payment_preparations')->where('order_id', $order->id)
                ->where('provider_code', 'primepayments')->exists()
            ? DB::table('module_donation_primepayments_attempts')->where('order_uuid', $orderUuid)->first() : null;
        $pallyAttempt = Schema::hasTable('module_donation_pally_attempts')
            && DB::table('module_donation_payment_preparations')->where('order_id', $order->id)
                ->where('provider_code', 'pally')->exists()
            ? DB::table('module_donation_pally_attempts')->where('order_uuid', $orderUuid)->first() : null;
        $antilopayAttempt = Schema::hasTable('module_donation_antilopay_attempts')
            && DB::table('module_donation_payment_preparations')->where('order_id', $order->id)
                ->where('provider_code', 'antilopay')->exists()
            ? DB::table('module_donation_antilopay_attempts')->where('order_uuid', $orderUuid)->first() : null;
        $betaTransferAttempt = Schema::hasTable('module_donation_betatransfer_attempts')
            && DB::table('module_donation_payment_preparations')->where('order_id', $order->id)
                ->where('provider_code', 'betatransfer')->exists()
            ? DB::table('module_donation_betatransfer_attempts')->where('order_uuid', $orderUuid)->first() : null;
        $paypalAttempts = PayPalAttempt::query()->where('order_id', $order->id)->orderByDesc('id')->get();
        $paypalNotices = DB::table('module_donation_paypal_webhook_events as e')
            ->join('module_donation_paypal_attempts as p', 'p.id', '=', 'e.attempt_id')
            ->where('p.order_id', $order->id)->where('p.purpose', 'player')->where('p.environment', 'live')
            ->where('e.status', 'processed')
            ->whereIn('e.event_type', ['PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED', 'CUSTOMER.DISPUTE.CREATED'])
            ->select(['e.event_id', 'e.event_type', 'e.resource_id', 'e.event_occurred_at', 'e.created_at', 'p.paypal_capture_id'])
            ->orderByDesc('e.id')->limit(30)->get();
        $events = DB::table('module_donation_order_events')
            ->where('order_id', $order->id)->orderByDesc('id')->paginate(30);

        /** @var view-string $view */
        $view = 'module-donations::admin.order';

        return view($view, [
            'order' => $order, 'paypalAttempts' => $paypalAttempts, 'paypalNotices' => $paypalNotices,
            'enotAttempt' => $enotAttempt,
            'canRecoverEnot' => $enotAttempt !== null && $order->status !== 'credited' && $admin instanceof Admin
                && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.enot.recovery', 'POST', $admin),
            'lavaAttempt' => $lavaAttempt,
            'primepaymentsAttempt' => $primepaymentsAttempt,
            'pallyAttempt' => $pallyAttempt,
            'antilopayAttempt' => $antilopayAttempt,
            'betaTransferAttempt' => $betaTransferAttempt,
            'canNoteBetaTransfer' => $betaTransferAttempt !== null && $betaTransferAttempt->status === 'review'
                && $admin instanceof Admin && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.betatransfer.review', 'POST', $admin),
            'canRecoverBetaTransfer' => $betaTransferAttempt !== null
                && ($betaTransferAttempt->status !== 'creating' || CarbonImmutable::parse($betaTransferAttempt->created_at)->lessThanOrEqualTo(now()->subMinutes(2)))
                && $admin instanceof Admin && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.betatransfer.recovery', 'POST', $admin),
            'canRecoverAntilopay' => $antilopayAttempt !== null
                && ($antilopayAttempt->status !== 'creating' || CarbonImmutable::parse($antilopayAttempt->created_at)->lessThanOrEqualTo(now()->subMinutes(2)))
                && $admin instanceof Admin && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.antilopay.recovery', 'POST', $admin),
            'canRecoverPally' => $pallyAttempt !== null
                && ($pallyAttempt->invoice_id !== null || $pallyAttempt->status === 'create_unknown'
                    || ($pallyAttempt->status === 'creating' && CarbonImmutable::parse($pallyAttempt->created_at)->lessThanOrEqualTo(now()->subMinutes(2))))
                && $admin instanceof Admin && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.pally.recovery', 'POST', $admin),
            'canRecoverPrimePayments' => $primepaymentsAttempt !== null
                && ($primepaymentsAttempt->provider_order_id !== null || in_array($primepaymentsAttempt->status, ['creating', 'create_unknown'], true))
                && $admin instanceof Admin && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.primepayments.recovery', 'POST', $admin),
            'canRecoverLava' => $lavaAttempt !== null && $admin instanceof Admin
                && app(ModuleAdminAuthorizer::class)->can('admin.module-pages.donations.orders.lava.recovery', 'POST', $admin),
            'canRecoverPayPal' => $admin instanceof Admin && app(ModuleAdminAuthorizer::class)
                ->can('admin.module-pages.donations.orders.paypal.recovery', 'POST', $admin),
            'events' => $events, 'receipts' => $receipts, 'recovery' => $recovery, 'reviews' => $reviews,
            'canReport' => $admin instanceof Admin && DonationPaymentReviews::canReport($admin),
            'canRecoverFreeKassa' => $admin instanceof Admin && app(ModuleAdminAuthorizer::class)
                ->can('admin.module-pages.donations.orders.freekassa.recovery', 'POST', $admin)
                && $order->status !== 'credited'
                && DB::table('module_donation_payment_preparations')
                    ->where('order_id', $order->getKey())->where('provider_code', 'freekassa')
                    ->where('mode', 'live')->exists(),
            'reportRequestUuid' => (string) Str::uuid(), 'money' => $money, 'adminPath' => $paths->path(),
        ]);
    }

    public function recoverEnot(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, EnotPaymentVerification $verification): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.enot.recovery', 'POST', $admin);
        try {
            $status = $verification->recover($orderUuid);
        } catch (\Throwable) {
            return back()->withErrors(['enot_recovery' => __('module-donations::messages.enot_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.enot_recovery_'.$status));
    }

    public function recoverLava(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, LavaPaymentVerification $verification): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.lava.recovery', 'POST', $admin);
        try {
            $status = $verification->recover($orderUuid);
        } catch (\Throwable) {
            return back()->withErrors(['lava_recovery' => __('module-donations::messages.lava_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.lava_recovery_'.$status));
    }

    public function noteBetaTransferReview(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, BetaTransferInvoiceOperations $operations): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.betatransfer.review', 'POST', $admin);
        $data = $request->validate(['note' => ['required', 'string', 'max:1000'], 'revision' => ['required', 'integer', 'min:0']]);
        try {
            $operations->noteReview($admin, $orderUuid, $data['note'], (int) $data['revision']);
        } catch (AuthorizationException) {
            abort(403);
        } catch (\Throwable) {
            return back()->withErrors(['betatransfer_review' => __('module-donations::messages.betatransfer_review_note_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.betatransfer_review_note_saved'));
    }

    public function recoverBetaTransfer(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, BetaTransferVerification $verification): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.betatransfer.recovery', 'POST', $admin);
        try {
            $status = $verification->recover($orderUuid);
        } catch (\Throwable) {
            return back()->withErrors(['betatransfer_recovery' => __('module-donations::messages.betatransfer_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.betatransfer_recovery_'.$status));
    }

    public function recoverAntilopay(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, AntilopayVerification $verification): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.antilopay.recovery', 'POST', $admin);
        try {
            $status = $verification->recover($orderUuid);
        } catch (\Throwable) {
            return back()->withErrors(['antilopay_recovery' => __('module-donations::messages.antilopay_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.antilopay_recovery_'.$status));
    }

    public function recoverPally(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, PallyVerification $verification): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.pally.recovery', 'POST', $admin);
        try {
            $id = $request->input('invoice_id');
            if ($id !== null && ! is_string($id)) {
                throw new InvalidArgumentException('Invalid Pally recovery ID.');
            }
            $status = $id === null ? $verification->recover($orderUuid) : $verification->recoverUnknown($admin, $orderUuid, $id);
        } catch (\Throwable) {
            return back()->withErrors(['pally_recovery' => __('module-donations::messages.pally_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.pally_recovery_'.$status));
    }

    public function recoverPrimePayments(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, PrimePaymentsVerification $verification): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.primepayments.recovery', 'POST', $admin);
        try {
            $id = $request->input('provider_order_id');
            if ($id !== null && ! is_string($id)) {
                throw new InvalidArgumentException('Invalid PrimePayments recovery ID.');
            }
            $status = $id === null ? $verification->recover($orderUuid) : $verification->recoverUnknown($admin, $orderUuid, $id);
        } catch (PrimePaymentsApiException $error) {
            return back()->withErrors(['primepayments_recovery' => __('module-donations::messages.primepayments_api_'.$error->reason)]);
        } catch (\Throwable) {
            return back()->withErrors(['primepayments_recovery' => __('module-donations::messages.primepayments_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.primepayments_recovery_'.$status));
    }

    public function recoverPayPal(string $orderUuid, int $attemptId, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, PayPalManualReconciliation $reconciliation): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.paypal.recovery', 'POST', $admin);
        $order = DonationOrder::query()->where('order_uuid', $orderUuid)->firstOrFail();
        $attempt = PayPalAttempt::query()->findOrFail($attemptId);
        abort_unless((int) $attempt->order_id === (int) $order->getKey()
            && $attempt->purpose === 'player' && $attempt->environment === 'live', 404);
        try {
            $result = $reconciliation->check($attemptId, (int) $order->getKey());
        } catch (\Throwable) {
            return back()->withErrors(['paypal_recovery' => __('module-donations::messages.paypal_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.paypal_recovery_'.$result));
    }

    public function recoverFreeKassa(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, DonationPaymentSettlements $settlements): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.freekassa.recovery', 'POST', $admin);
        try {
            $status = $settlements->recoverFreeKassaByApi($orderUuid);
        } catch (\Throwable) {
            // Never disclose remote API responses, credentials or payment metadata.
            return back()->withErrors(['freekassa_recovery' => __('module-donations::messages.freekassa_recovery_failed')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.freekassa_recovery_'.$status));
    }

    public function reportReview(string $orderUuid, Request $request, AdminPathSettings $paths,
        ModuleAdminAuthorizer $access, DonationPaymentReviews $reviews): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.orders.reviews.store', 'POST', $admin);
        $data = $request->validate([
            'receipt_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', Rule::in(DonationPaymentReviews::KINDS)],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'request_uuid' => ['required', 'uuid'],
        ]);
        try {
            $reviews->record($admin, $orderUuid, (int) $data['receipt_id'],
                (string) $data['kind'], (string) $data['reason'], (string) $data['request_uuid']);
        } catch (InvalidArgumentException|LogicException) {
            return back()->withErrors(['review' => __('module-donations::messages.review_invalid')]);
        }

        return redirect()->route('admin.module-pages.donations.orders.show', [
            'adminPath' => $paths->path(), 'orderUuid' => $orderUuid,
        ])->with('status', __('module-donations::messages.review_saved'));
    }
}
