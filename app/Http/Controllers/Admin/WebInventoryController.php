<?php

namespace App\Http\Controllers\Admin;

use App\Auth\AdminPermission;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\GameServer;
use App\Models\RewardInventoryItem;
use App\Models\User;
use App\Services\GameAssets\GameItemCatalog;
use App\Services\Rewards\AdminRewardInventoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;

final class WebInventoryController extends Controller
{
    public function show(Request $request, User $user, GameItemCatalog $catalog): View
    {
        $validator = Validator::make($request->query(), [
            'server' => ['nullable', 'integer', 'min:1'],
            'add' => ['nullable', 'boolean'],
            'status' => ['nullable', 'in:available,reserved,transferred,revoked,all'],
            'q' => ['nullable', 'string', 'max:100'],
            'item' => ['nullable', 'integer', 'min:1', 'max:'.AdminRewardInventoryService::MAX_ITEM_ID],
            'revoke' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_if($validator->fails(), 422);
        $values = $validator->validated();
        $servers = GameServer::query()->with('translations')->orderBy('sort_order')->orderBy('id')->get();
        $server = isset($values['server']) ? $servers->firstWhere('id', (int) $values['server']) : $servers->first();
        abort_if(isset($values['server']) && $server === null, 404);
        $status = $values['status'] ?? RewardInventoryItem::STATUS_AVAILABLE;
        $canManage = (bool) $request->user('admin')?->hasPermission(AdminPermission::RewardsManage);
        $items = RewardInventoryItem::query()->with(['grant', 'gameServer.translations'])
            ->where('user_id', $user->id)->where('game_server_id', $server?->id ?? 0)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->latest('id')->paginate(30)->withQueryString();
        $icons = [];
        foreach ($items as $item) {
            $icons[$item->id] = $catalog->findForServer($server, $item->item_id)['icon'];
        }

        $search = trim($values['q'] ?? '');
        $showGrant = $canManage && ((bool) ($values['add'] ?? false) || $search !== '' || isset($values['item']));
        $matches = [];
        $selectedItem = null;
        $withdraw = null;
        if ($canManage && $server !== null) {
            if ($search !== '') {
                $ids = ctype_digit($search) && strlen($search) <= 10 && (int) $search > 0 && (int) $search <= AdminRewardInventoryService::MAX_ITEM_ID
                    ? [(int) $search]
                    : $catalog->search($server, $search, 20);
                foreach ($ids as $id) {
                    if ($id > 0 && $id <= AdminRewardInventoryService::MAX_ITEM_ID) {
                        $matches[] = $catalog->findForServer($server, $id);
                    }
                }
            }
            if (isset($values['item'])) {
                $selectedItem = $catalog->findForServer($server, (int) $values['item']);
            } elseif (count($matches) === 1) {
                $selectedItem = $matches[0];
            }
            if (isset($values['revoke'])) {
                $withdraw = RewardInventoryItem::query()->with(['grant', 'gameServer.translations'])
                    ->where('user_id', $user->id)->where('game_server_id', $server->id)
                    ->where('status', RewardInventoryItem::STATUS_AVAILABLE)->findOrFail((int) $values['revoke']);
            }
        }

        return view('admin.users.inventory', [
            'user' => $user,
            'servers' => $servers,
            'server' => $server,
            'status' => $status,
            'items' => $items,
            'icons' => $icons,
            'canManage' => $canManage,
            'showGrant' => $showGrant,
            'search' => $search,
            'matches' => $matches,
            'selectedItem' => $selectedItem,
            'withdraw' => $withdraw,
            'withdrawIcon' => $withdraw !== null ? $catalog->findForServer($server, $withdraw->item_id)['icon'] : null,
            'operationKey' => (string) Str::uuid(),
        ]);
    }

    public function grant(Request $request, User $user, AdminRewardInventoryService $inventory): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $values = $request->validate([
            'server' => ['required', 'integer', 'min:1'],
            'item_id' => ['required', 'integer', 'min:1', 'max:'.AdminRewardInventoryService::MAX_ITEM_ID],
            'amount' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, 'regex:/\A[1-9][0-9]{0,18}\z/D/'],
            'operation_key' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:190'],
            'confirm' => ['required', 'accepted'],
        ]);
        $server = GameServer::query()->findOrFail((int) $values['server']);
        try {
            $inventory->grant($admin, $user, $server, (int) $values['item_id'], (int) $values['amount'], $values['operation_key'], $values['reason']);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            report($exception);

            return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'item' => $values['item_id']])
                ->withInput()->withErrors(['inventory' => __('rewards.inventory.failed')]);
        }

        return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id])
            ->with('status', __('rewards.inventory.granted'));
    }

    public function revoke(Request $request, User $user, RewardInventoryItem $item, AdminRewardInventoryService $inventory): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 403);
        $values = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, 'regex:/\A[1-9][0-9]{0,18}\z/D/'],
            'expected_amount' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX, 'regex:/\A[1-9][0-9]{0,18}\z/D/'],
            'reason' => ['required', 'string', 'min:3', 'max:190'],
            'confirm' => ['required', 'accepted'],
        ]);
        abort_unless($item->user_id === $user->id, 404);
        try {
            $inventory->revoke($admin, $user, $item->id, (int) $values['amount'], (int) $values['expected_amount'], $values['reason']);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            report($exception);

            return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $item->game_server_id])
                ->withErrors(['inventory' => __('rewards.inventory.failed')]);
        }

        return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $item->game_server_id])
            ->with('status', __('rewards.inventory.revoked'));
    }
}
