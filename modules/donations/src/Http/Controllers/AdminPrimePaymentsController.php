<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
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
                'count' => $info['rub_methods'],
            ]));
        } catch (Throwable) {
            return $redirect->withErrors(['primepayments_check' => __('module-donations::messages.primepayments_check_failed')]);
        }
    }
}
