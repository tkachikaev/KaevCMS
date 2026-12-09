<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\AntilopayAdminTests;
use KaevCMS\Modules\Donations\Services\AntilopayProjectApi;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use RuntimeException;
use Throwable;

final class AdminAntilopayController extends Controller
{
    public function check(Request $request, ModuleAdminAuthorizer $access,
        DonationProviderSettings $settings, AntilopayProjectApi $api): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.antilopay.check', 'POST', $admin);

        $redirect = redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'antilopay',
        ], 303);

        try {
            $api->checkConnection($settings->credentialsForDriver('antilopay'));

            return $redirect->with('antilopay_check', __('module-donations::messages.antilopay_check_ok'));
        } catch (RuntimeException $error) {
            $reason = in_array($error->getMessage(), ['antilopay_check_unavailable', 'antilopay_check_access', 'antilopay_check_response'], true)
                ? $error->getMessage() : 'antilopay_check_failed';

            return $redirect->withErrors(['antilopay_check' => __('module-donations::messages.'.$reason)]);
        } catch (Throwable) {
            return $redirect->withErrors(['antilopay_check' => __('module-donations::messages.antilopay_check_failed')]);
        }
    }

    public function start(Request $request, ModuleAdminAuthorizer $access, AntilopayAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'start');
        $amount = $request->input('amount');
        $key = $request->input('request_key');
        if (! is_string($amount) || ! is_string($key)) {
            return $this->testRedirect()->withErrors(['antilopay_test' => __('module-donations::messages.antilopay_test_failed')]);
        }
        try {
            $tests->start($admin, $key, $amount);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['antilopay_test' => __('module-donations::messages.antilopay_test_failed')]);
        }

        return $this->testRedirect();
    }

    public function refresh(string $reference, Request $request, ModuleAdminAuthorizer $access, AntilopayAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'refresh');
        $page = max(1, min(10000, $request->integer('test_page', 1)));
        try {
            $tests->refresh($admin, $reference);
        } catch (Throwable) {
            return $this->testRedirect($page)->withErrors(['antilopay_test' => __('module-donations::messages.antilopay_test_failed')]);
        }

        return $this->testRedirect($page);
    }

    private function authorizeTest(Request $request, ModuleAdminAuthorizer $access, string $action): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.antilopay.test.'.$action, 'POST', $admin);

        return $admin;
    }

    private function testRedirect(int $page = 1): RedirectResponse
    {
        $parameters = ['adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'antilopay'];
        if ($page > 1) {
            $parameters['test_page'] = $page;
        }

        return redirect()->route('admin.module-pages.donations.providers.show', $parameters, 303);
    }
}
