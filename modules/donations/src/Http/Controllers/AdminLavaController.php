<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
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
}
