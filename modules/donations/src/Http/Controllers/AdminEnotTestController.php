<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\EnotAdminTests;
use Throwable;

final class AdminEnotTestController extends Controller
{
    public function check(Request $request, ModuleAdminAuthorizer $access, EnotAdminTests $tests): RedirectResponse
    {
        $this->authorizeAction($request, $access, 'check');
        try {
            $currencies = $tests->check();

            return $this->backToSettings()->with('enot_check', $currencies === []
                ? __('module-donations::messages.enot_check_empty')
                : __('module-donations::messages.enot_check_ok', ['currencies' => implode(', ', $currencies)]));
        } catch (Throwable) {
            return $this->failure();
        }
    }

    public function start(Request $request, ModuleAdminAuthorizer $access, EnotAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeAction($request, $access, 'test.start');
        $amount = $request->input('amount');
        $key = $request->input('request_key');
        if (! is_string($amount) || ! is_string($key)) {
            return $this->failure();
        }
        try {
            $tests->start($admin, $key, $amount);
        } catch (Throwable) {
            return $this->failure();
        }

        return $this->backToSettings();
    }

    public function refresh(string $reference, Request $request, ModuleAdminAuthorizer $access, EnotAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeAction($request, $access, 'test.refresh');
        try {
            $tests->refresh($admin, $reference);
        } catch (Throwable) {
            return $this->failure();
        }

        return $this->backToSettings();
    }

    private function authorizeAction(Request $request, ModuleAdminAuthorizer $access, string $action): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.enot.'.$action, 'POST', $admin);

        return $admin;
    }

    private function backToSettings(): RedirectResponse
    {
        return redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'enot',
        ], 303);
    }

    private function failure(): RedirectResponse
    {
        return $this->backToSettings()->withErrors(['enot_test' => __('module-donations::messages.enot_test_failed')]);
    }
}
