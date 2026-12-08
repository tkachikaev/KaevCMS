<?php

namespace KaevCMS\Modules\Donations\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Admin\AdminPathSettings;
use App\Support\Modules\ModuleAdminAuthorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use KaevCMS\Modules\Donations\Http\Requests\SaveDonationBonusSettingsRequest;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationCurrencyRegistry;
use KaevCMS\Modules\Donations\Services\DonationMoney;

final class AdminDonationBonusController extends Controller
{
    public function index(DonationBonusSettings $bonuses, DonationCurrencyRegistry $registry, DonationMoney $money, AdminPathSettings $paths): View
    {
        $state = $bonuses->read();
        $rows = [];
        foreach ($state['rules'] as $rule) {
            $currency = $registry->find($rule['currency']);
            if ($currency !== null) {
                $rows[] = ['currency' => $rule['currency'], 'threshold' => $money->format($rule['threshold_minor'], $currency['exponent']), 'percent' => (string) $rule['percent']];
            }
        }

        /** @var view-string $view */
        $view = 'module-donations::admin.bonuses';

        return view($view, [
            'state' => $state, 'rows' => $rows, 'currencies' => $registry->all(app()->getLocale()),
            'maxRules' => DonationBonusSettings::MAX_RULES, 'maxPercent' => DonationBonusSettings::MAX_PERCENT,
            'adminPath' => $paths->path(),
        ]);
    }

    public function save(SaveDonationBonusSettingsRequest $request, DonationBonusSettings $bonuses, ModuleAdminAuthorizer $access, AdminPathSettings $paths): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $access->authorize('admin.module-pages.donations.bonuses.save', 'PUT', $admin);
        $data = $request->validated();
        $bonuses->save((bool) $data['enabled'], $data['rules'] ?? [], (string) $data['snapshot'], $admin);

        return redirect()->route('admin.module-pages.donations.bonuses.index', ['adminPath' => $paths->path()])
            ->with('status', __('module-donations::messages.bonus_saved'));
    }
}
