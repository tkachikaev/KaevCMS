<?php

namespace App\Http\Controllers\Admin;

use App\Auth\AdminPermission;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\GameServer;
use App\Models\RewardInventoryItem;
use App\Models\User;
use App\Services\GameAssets\GameItemCatalog;
use App\Services\Rewards\AdminRewardInventoryService;
use Illuminate\Http\JsonResponse;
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
            'history' => ['nullable', 'boolean'],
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
                $matches = $this->catalogueMatches($catalog, $server, $search);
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

        $history = (bool) ($values['history'] ?? false) && $request->user('admin')?->hasPermission(AdminPermission::AuditView)
            ? AuditLog::query()->where('category', 'reward')->where('target_type', 'user')
                ->where('target_id', (string) $user->id)
                ->whereIn('action', ['reward.inventory_admin_granted', 'reward.inventory_admin_revoked'])
                ->latest('id')->paginate(15, ['*'], 'history_page')->withQueryString()
            : null;

        return view('admin.users.inventory', [
            'user' => $user,
            'servers' => $servers,
            'server' => $server,
            'status' => $status,
            'items' => $items,
            'history' => $history,
            'icons' => $icons,
            'canManage' => $canManage,
            'showGrant' => $showGrant,
            'search' => $search,
            'selectedItem' => $selectedItem,
            'withdraw' => $withdraw,
            'withdrawIcon' => $withdraw !== null ? $catalog->findForServer($server, $withdraw->item_id)['icon'] : null,
            'operationKey' => (string) Str::uuid(),
        ]);
    }

    public function catalogue(Request $request, User $user, GameServer $server, GameItemCatalog $catalog): JsonResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin && $admin->hasPermission(AdminPermission::RewardsManage), 403);
        $values = $request->validate(['q' => ['required', 'string', 'max:100']]);

        return response()->json(['items' => $this->catalogueMatches($catalog, $server, trim($values['q']))])
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return list<array{id:int,name:string,icon:?string}> */
    private function catalogueMatches(GameItemCatalog $catalog, GameServer $server, string $search): array
    {
        if (ctype_digit($search)) {
            if (strlen($search) > 10 || (int) $search < 1 || (int) $search > AdminRewardInventoryService::MAX_ITEM_ID) {
                return [];
            }

            return [$catalog->findForServer($server, (int) $search)];
        }

        if (mb_strlen($search) < 2) {
            return [];
        }

        $matches = [];
        foreach ($catalog->search($server, $search, 12) as $id) {
            if ($id > 0 && $id <= AdminRewardInventoryService::MAX_ITEM_ID) {
                $matches[] = $catalog->findForServer($server, $id);
            }
        }

        return $matches;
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
            'reason' => ['nullable', 'string', 'max:190'],
        ]);
        $server = GameServer::query()->findOrFail((int) $values['server']);
        try {
            $inventory->grant($admin, $user, $server, (int) $values['item_id'], (int) $values['amount'], $values['operation_key'], $values['reason'] ?? '');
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
            'reason' => ['nullable', 'string', 'max:190'],
            'confirm' => ['required', 'accepted'],
        ]);
        abort_unless($item->user_id === $user->id, 404);
        try {
            $inventory->revoke($admin, $user, $item->id, (int) $values['amount'], (int) $values['expected_amount'], $values['reason'] ?? '');
        } catch (InvalidArgumentException) {
            return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $item->game_server_id])
                ->withErrors(['inventory' => __('rewards.inventory.revoke_conflict')]);
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $item->game_server_id])
                ->withErrors(['inventory' => __('rewards.inventory.failed')]);
        }

        return redirect()->route('admin.rewards.inventory.show', ['user' => $user, 'server' => $item->game_server_id])
            ->with('status', __('rewards.inventory.revoked'));
    }
}
