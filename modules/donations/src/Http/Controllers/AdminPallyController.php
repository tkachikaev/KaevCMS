<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Exceptions\PallyCreateRejected;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\PallyAdminTests;
use KaevCMS\Modules\Donations\Services\PallyProjectApi;
use RuntimeException;
use Throwable;

final class AdminPallyController extends Controller
{
    public function check(Request $request, ModuleAdminAuthorizer $access,
        DonationProviderSettings $settings, PallyProjectApi $api): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.pally.check', 'POST', $admin);

        $redirect = redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'pally',
        ], 303);

        try {
            $api->checkConnection($settings->credentialsForDriver('pally'));

            return $redirect->with('pally_check', __('module-donations::messages.pally_check_ok'));
        } catch (RuntimeException $error) {
            $reason = in_array($error->getMessage(), ['pally_check_unavailable', 'pally_check_access', 'pally_check_response'], true)
                ? $error->getMessage() : 'pally_check_failed';

            return $redirect->withErrors(['pally_check' => __('module-donations::messages.'.$reason)]);
        } catch (Throwable) {
            return $redirect->withErrors(['pally_check' => __('module-donations::messages.pally_check_failed')]);
        }
    }

    public function start(Request $request, ModuleAdminAuthorizer $access, PallyAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'start');
        $amount = $request->input('amount');
        $key = $request->input('request_key');
        $currency = $request->input('currency', 'RUB');
        if (! is_string($amount) || ! is_string($key) || ! is_string($currency)) {
            return $this->testRedirect()->withErrors(['pally_test' => __('module-donations::messages.pally_test_failed')]);
        }
        try {
            $tests->start($admin, $key, $amount, $currency);
        } catch (PallyCreateRejected $error) {
            $reason = $error->reason === 'amount' ? 'pally_create_amount' : 'pally_create_access';

            return $this->testRedirect()->withErrors(['pally_test' => __('module-donations::messages.'.$reason)]);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['pally_test' => __('module-donations::messages.pally_test_failed')]);
        }

        return $this->testRedirect();
    }

    public function refresh(string $reference, Request $request, ModuleAdminAuthorizer $access, PallyAdminTests $tests): RedirectResponse
    {
        $admin = $this->authorizeTest($request, $access, 'refresh');
        try {
            $id = $request->input('invoice_id');
            if ($id !== null && ! is_string($id)) {
                throw new \InvalidArgumentException('Invalid Pally provider ID.');
            }
            $tests->refresh($admin, $reference, $id);
        } catch (Throwable) {
            return $this->testRedirect()->withErrors(['pally_test' => __('module-donations::messages.pally_test_failed')]);
        }

        return $this->testRedirect();
    }

    private function authorizeTest(Request $request, ModuleAdminAuthorizer $access, string $action): Admin
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.providers.pally.test.'.$action, 'POST', $admin);

        return $admin;
    }

    private function testRedirect(): RedirectResponse
    {
        return redirect()->route('admin.module-pages.donations.providers.show', [
            'adminPath' => app(AdminPathSettings::class)->path(), 'providerCode' => 'pally',
        ], 303);
    }
}
