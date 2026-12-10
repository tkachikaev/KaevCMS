<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\BetaTransferAccountApi;
use KaevCMS\Modules\Donations\Services\BetaTransferAdminTests;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use RuntimeException;
use Throwable;

final class AdminBetaTransferController extends Controller
{
    public function check(Request $request, ModuleAdminAuthorizer $access,
        DonationProviderSettings $settings, BetaTransferAccountApi $api): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.betatransfer.check', 'POST', $admin);

        $redirect = redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'betatransfer',
        ], 303);

        try {
            $credentials = $settings->credentialsForDriver('betatransfer');
            $api->checkConnection($credentials);
            $redirect->with('betatransfer_check', __('module-donations::messages.betatransfer_check_ok'));
            try {
                $currencies = $api->availableOrderCurrencies($credentials);
                // Do not show a stale result after an overlapping credential update.
                if ($settings->credentialsForDriver('betatransfer') !== $credentials) {
                    throw new RuntimeException('BetaTransfer credentials changed.');
                }
                $redirect->with('betatransfer_order_currencies', $currencies);
            } catch (Throwable) {
                // A failed methods query is not proof that the account is
                // invalid, nor evidence that all currencies are supported.
                $redirect->with('betatransfer_currency_check_failed', true);
            }

            return $redirect;
        } catch (RuntimeException $error) {
            $reason = in_array($error->getMessage(), [
                'betatransfer_check_unavailable', 'betatransfer_check_access', 'betatransfer_check_response',
                'betatransfer_check_locked', 'betatransfer_check_withdrawal_locked',
            ], true) ? $error->getMessage() : 'betatransfer_check_failed';

            return $redirect->withErrors(['betatransfer_check' => __('module-donations::messages.'.$reason)]);
        } catch (Throwable) {
            return $redirect->withErrors(['betatransfer_check' => __('module-donations::messages.betatransfer_check_failed')]);
        }
    }

    public function start(Request $request, ModuleAdminAuthorizer $access, BetaTransferAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'start');
        $amount = $request->input('amount');
        $key = $request->input('request_key');
        $currency = $request->input('currency');
        try {
            if (! is_string($amount) || ! is_string($key) || ! is_string($currency)) {
                throw new \InvalidArgumentException('Invalid diagnostic request.');
            }
            $tests->start($admin, $key, $currency, $amount);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['betatransfer_test' => __('module-donations::messages.betatransfer_test_failed')]);
        }

        return $this->testRedirect();
    }

    public function refresh(string $reference, Request $request, ModuleAdminAuthorizer $access, BetaTransferAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'refresh');
        $page = max(1, min(10000, $request->integer('test_page', 1)));
        try {
            $tests->refresh($admin, $reference);
        } catch (AuthorizationException) {
            abort(403);
        } catch (Throwable) {
            return $this->testRedirect($page)->withErrors(['betatransfer_test' => __('module-donations::messages.betatransfer_test_failed')]);
        }

        return $this->testRedirect($page);
    }

    private function authorizeTest(Request $request, ModuleAdminAuthorizer $access, string $action): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.betatransfer.test.'.$action, 'POST', $admin);

        return $admin;
    }

    private function testRedirect(int $page = 1): RedirectResponse
    {
        $parameters = ['adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'betatransfer'];
        if ($page > 1) {
            $parameters['test_page'] = $page;
        }

        return redirect()->route('admin.module-pages.donations.providers.show', $parameters, 303);
    }
}
