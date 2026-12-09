<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KaevCMS\Modules\Donations\Services\BetaTransferAccountApi;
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
            $api->checkConnection($settings->credentialsForDriver('betatransfer'));

            return $redirect->with('betatransfer_check', __('module-donations::messages.betatransfer_check_ok'));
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
}
