<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\LavaAdminTests;
use KaevCMS\Modules\Donations\Services\LavaInvoiceApi;
use Throwable;

final class AdminLavaController extends Controller
{
    public function check(Request $request, ModuleAdminAuthorizer $access,
        DonationProviderSettings $settings, LavaInvoiceApi $api): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.lava.check', 'POST', $admin);

        $redirect = redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'lava',
        ], 303);

        try {
            $count = $api->checkConnection($settings->credentialsForDriver('lava'));

            return $redirect->with('lava_check', __('module-donations::messages.lava_check_ok', ['count' => $count]));
        } catch (Throwable) {
            return $redirect->withErrors(['lava_check' => __('module-donations::messages.lava_check_failed')]);
        }
    }

    public function start(Request $request, ModuleAdminAuthorizer $access, LavaAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'start');
        $amount = $request->input('amount');
        $key = $request->input('request_key');
        if (! is_string($amount) || ! is_string($key)) {
            return $this->testRedirect()->withErrors(['lava_test' => __('module-donations::messages.lava_test_failed')]);
        }

        try {
            $tests->start($admin, $key, $amount);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['lava_test' => __('module-donations::messages.lava_test_failed')]);
        }

        return $this->testRedirect();
    }

    public function refresh(string $reference, Request $request, ModuleAdminAuthorizer $access, LavaAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'refresh');
        try {
            $tests->refresh($admin, $reference);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['lava_test' => __('module-donations::messages.lava_test_failed')]);
        }

        return $this->testRedirect();
    }

    private function authorizeTest(Request $request, ModuleAdminAuthorizer $access, string $action): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.lava.test.'.$action, 'POST', $admin);

        return $admin;
    }

    private function testRedirect(): RedirectResponse
    {
        return redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'lava',
        ], 303);
    }
}
