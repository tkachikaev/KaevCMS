<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Exceptions\PrimePaymentsApiException;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\PrimePaymentsAdminTests;
use KaevCMS\Modules\Donations\Services\PrimePaymentsProjectApi;
use Throwable;

final class AdminPrimePaymentsController extends Controller
{
    public function check(Request $request, ModuleAdminAuthorizer $access,
        DonationProviderSettings $settings, PrimePaymentsProjectApi $api): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.primepayments.check', 'POST', $admin);

        $redirect = redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'primepayments',
        ], 303);

        try {
            $info = $api->checkConnection($settings->credentialsForDriver('primepayments'));

            return $redirect->with('primepayments_check', __('module-donations::messages.primepayments_check_ok', [
                'status' => __('module-donations::messages.primepayments_status_'.$info['status']),
                'count' => implode(' · ', array_map(static fn (string $code, int $count): string => $code.': '.$count,
                    array_keys($info['currency_methods']), array_values($info['currency_methods']))),
            ]));
        } catch (PrimePaymentsApiException $error) {
            return $redirect->withErrors(['primepayments_check' => __('module-donations::messages.primepayments_api_'.$error->reason)]);
        } catch (Throwable) {
            return $redirect->withErrors(['primepayments_check' => __('module-donations::messages.primepayments_check_failed')]);
        }
    }

    public function start(Request $request, ModuleAdminAuthorizer $access, PrimePaymentsAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'start');
        $amount = $request->input('amount');
        $key = $request->input('request_key');
        $currency = $request->input('currency', 'RUB');
        if (! is_string($amount) || ! is_string($key) || ! is_string($currency)) {
            return $this->testRedirect()->withErrors(['primepayments_test' => __('module-donations::messages.primepayments_test_failed')]);
        }
        try {
            $tests->start($admin, $key, $amount, $currency);
        } catch (PrimePaymentsApiException $error) {
            return $this->testRedirect()->withErrors(['primepayments_test' => __('module-donations::messages.primepayments_api_'.$error->reason)]);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['primepayments_test' => __('module-donations::messages.primepayments_test_failed')]);
        }

        return $this->testRedirect();
    }

    public function refresh(string $reference, Request $request, ModuleAdminAuthorizer $access, PrimePaymentsAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'refresh');
        try {
            $id = $request->input('provider_order_id');
            if ($id !== null && ! is_string($id)) {
                throw new \InvalidArgumentException('Invalid PrimePayments provider ID.');
            }
            $tests->refresh($admin, $reference, $id);
        } catch (PrimePaymentsApiException $error) {
            return $this->testRedirect()->withErrors(['primepayments_test' => __('module-donations::messages.primepayments_api_'.$error->reason)]);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['primepayments_test' => __('module-donations::messages.primepayments_test_failed')]);
        }

        return $this->testRedirect();
    }

    private function authorizeTest(Request $request, ModuleAdminAuthorizer $access, string $action): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.primepayments.test.'.$action, 'POST', $admin);

        return $admin;
    }

    private function testRedirect(): RedirectResponse
    {
        return redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'primepayments',
        ], 303);
    }
}
