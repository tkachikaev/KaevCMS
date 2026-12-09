<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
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
}
