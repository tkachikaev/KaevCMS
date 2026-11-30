<?php

namespace App\Http\Controllers\Admin;

use App\Auth\AdminPermission;
use App\Contracts\GameAccountGateway;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\GameAccounts\GameAccountOwnershipManager;
use App\Services\GameAssets\CharacterAppearanceResolver;
use App\Services\GameWorld\MobiusCharacterLabels;
use App\Services\Servers\ExternalServerCooldown;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

final class GameAccountController extends Controller
{
    private const LOGIN_CATALOGUE = 'admin-login-catalogue';

    private const GAME_CATALOGUE = 'admin-game-catalogue';

    private const CATALOGUE_PAGE_SIZE = 50;

    private const FILTER_SCAN_PAGES = 4;

    public function __construct(
        private readonly GameAccountGateway $gateway,
        private readonly CharacterAppearanceResolver $appearances,
        private readonly MobiusCharacterLabels $labels,
        private readonly ExternalServerCooldown $cooldown,
    ) {}

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'login_server_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:255'],
            'binding' => ['nullable', 'in:all,linked,unlinked'],
            'after' => ['nullable', 'string', 'max:255'],
            'target_user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $targetUser = isset($validated['target_user_id']) && auth('admin')->user()?->hasPermission(AdminPermission::UsersManage)
            ? User::query()->where('is_active', true)->findOrFail($validated['target_user_id'], ['id', 'name', 'email']) : null;
        $servers = LoginServer::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $selectedId = $validated['login_server_id'] ?? $servers->first()?->id;
        $server = $selectedId === null ? null : LoginServer::query()->findOrFail($selectedId);
        $search = (string) ($validated['q'] ?? '');
        $binding = (string) ($validated['binding'] ?? 'all');
        $after = $validated['after'] ?? null;
        $accounts = [];
        $next = null;
        $unavailable = false;
        $countsComplete = true;
        if ($server !== null) {
            $cursor = $after;
            $maxPages = $binding === 'all' ? 1 : self::FILTER_SCAN_PAGES;
            // Bindings live in the CMS, not the LoginServer database.
            // Scan bounded source pages and advance only past examined logins.
            for ($batch = 0; $batch < $maxPages; $batch++) {
                $limit = self::CATALOGUE_PAGE_SIZE - count($accounts);
                $page = $this->readLogin($server, fn (): array => $this->gateway->accountPage($server, $search, $cursor, $limit));
                if ($page === null) {
                    $unavailable = true;
                    $accounts = [];
                    $next = null;

                    break;
                }

                $next = $page['next_cursor'];
                $links = $this->links($server, array_column($page['accounts'], 'login'));
                foreach ($page['accounts'] as $account) {
                    $row = $this->row($account, $links);
                    if ($binding === 'all' || $row['binding'] === $binding) {
                        $accounts[] = $row;
                    }
                }
                if ($next === null || count($accounts) >= self::CATALOGUE_PAGE_SIZE) {
                    break;
                }
                $cursor = $next;
            }

            if ($accounts !== []) {
                $counts = $this->counts($server, array_column($accounts, 'login'));
                $countsComplete = $counts !== null;
                foreach ($accounts as $index => $account) {
                    $accounts[$index] = $account + ['character_count' => $counts[$index] ?? null];
                }
            }
        }

        return view('admin.game-accounts.index', compact('servers', 'server', 'search', 'binding', 'after', 'accounts', 'next', 'unavailable', 'countsComplete', 'targetUser'));
    }

    public function show(Request $request): View
    {
        $validated = $request->validate([
            'login_server_id' => ['required', 'integer', 'min:1'],
            'login' => ['required', 'string', 'max:255'],
            'history_page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'target_user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $targetUser = isset($validated['target_user_id']) && auth('admin')->user()?->hasPermission(AdminPermission::UsersManage)
            ? User::query()->where('is_active', true)->findOrFail($validated['target_user_id'], ['id', 'name', 'email']) : null;
        $server = LoginServer::query()->findOrFail($validated['login_server_id']);
        $login = (string) $validated['login'];
        // Wrap the nullable result so a missing account differs from a failed connection.
        $result = $this->readLogin($server, fn (): array => ['account' => $this->gateway->accountSummary($server, $login)]);
        $unavailable = $result === null;
        $account = null;
        $worlds = [];
        $links = $this->links($server, [$login]);
        $link = $links['login:'.$login] ?? null;
        $history = $link !== null && $link->game_login === $login
            ? $link->ownershipEvents()->orderByDesc('revision')->paginate(25, ['*'], 'history_page')->appends(['login_server_id' => $server->id, 'login' => $login, 'target_user_id' => $targetUser?->id])
            : null;
        $missing = false;
        if ($result !== null) {
            $summary = $result['account'];
            abort_unless($summary !== null ? $summary['login'] === $login : $history !== null, 404);
            $missing = $summary === null;
            if ($summary !== null) {
                $account = $this->row($summary, $links);
            }
            foreach ($missing ? [] : $server->gameServers()->with('translations')->get() as $world) {
                $data = $this->readWorld($world, fn (): array => [
                    'characters' => array_map(
                        fn (array $character): array => array_merge($character, $this->appearances->resolve(
                            $world,
                            $character['race'],
                            $character['gender'],
                            $character['class_id'],
                        ), [
                            'class_name' => $this->labels->className($character['class_id']),
                        ]),
                        $this->gateway->characters($world, $login),
                    ),
                    'count' => $this->gateway->characterCounts($world, [$login])[0],
                ]);
                $worlds[] = ['server' => $world, 'data' => $data];
            }
        }

        return view('admin.game-accounts.show', compact('server', 'login', 'account', 'worlds', 'unavailable', 'missing', 'history', 'targetUser'));
    }

    public function ownership(Request $request): View
    {
        $this->managerAdmin();
        $validated = $request->validate([
            'login_server_id' => ['required', 'integer', 'min:1'],
            'login' => ['required', 'string', 'max:45'],
            'operation' => ['required', 'in:link,unlink,transfer'],
            'owner_q' => ['nullable', 'string', 'max:255'],
            'target_user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $server = LoginServer::query()->findOrFail($validated['login_server_id']);
        $login = (string) $validated['login'];
        $operation = (string) $validated['operation'];
        $link = $this->links($server, [$login])['login:'.$login] ?? null;
        abort_if($link !== null && ($link->game_login !== $login || $link->isActive() === false), 409);
        $validOperation = match ($operation) {
            'link' => $link?->user_id === null,
            'unlink', 'transfer' => $link?->user_id !== null,
            default => false,
        };
        abort_unless($validOperation, 409);

        $verified = true;
        if ($operation !== 'unlink') {
            $result = $this->readLogin($server, fn (): array => ['account' => $this->gateway->accountSummary($server, $login)]);
            $verified = $result !== null && ($result['account']['login'] ?? null) === $login;
        }
        $worlds = $server->gameServers()->with('translations')->orderBy('id')->get()->filter(
            static fn (GameServer $world): bool => $world->connectionConfigured(),
        );
        $search = trim((string) ($validated['owner_q'] ?? ''));
        $targets = new Collection;
        $selectedTarget = null;
        $targetUnavailable = false;
        if ($operation !== 'unlink') {
            $query = User::query()->where('is_active', true);
            if ($link?->user_id !== null) {
                $query->where('id', '<>', $link->user_id);
            }
            if (isset($validated['target_user_id'])) {
                $selectedTarget = $query->whereKey($validated['target_user_id'])->first(['id', 'name', 'email']);
                $targetUnavailable = $selectedTarget === null;
            } elseif ($search !== '') {
                $pattern = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $targets = $query->where(function ($query) use ($search, $pattern): void {
                    $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern]);
                    if (ctype_digit($search) && strlen($search) <= 18) {
                        $query->orWhere('id', (int) $search);
                    }
                })->orderBy('id')->limit(25)->get(['id', 'name', 'email']);
            } else {
                $targets = $query->orderByDesc('id')->limit(25)->get(['id', 'name', 'email']);
            }
        }

        return view('admin.game-accounts.ownership', compact('server', 'login', 'operation', 'link', 'verified', 'worlds', 'search', 'targets', 'selectedTarget', 'targetUnavailable'));
    }

    public function updateOwnership(Request $request, GameAccountOwnershipManager $manager): RedirectResponse
    {
        $admin = $this->managerAdmin();
        $validated = $request->validate([
            'login_server_id' => ['required', 'integer', 'min:1'],
            'login' => ['required', 'string', 'max:45'],
            'operation' => ['required', 'in:link,unlink,transfer'],
            'account_id' => ['nullable', 'integer', 'min:1'],
            'ownership_revision' => ['required', 'integer', 'min:0'],
            'new_user_id' => ['nullable', 'required_unless:operation,unlink', 'prohibited_if:operation,unlink', 'integer', 'min:1'],
            'registration_game_server_id' => ['nullable', 'required_unless:operation,unlink', 'prohibited_if:operation,unlink', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
            'confirm_ownership' => ['accepted'],
        ]);
        $accountId = isset($validated['account_id']) ? (int) $validated['account_id'] : null;
        $serverId = (int) $validated['login_server_id'];
        $login = (string) $validated['login'];
        $link = $this->links(LoginServer::query()->findOrFail($serverId), [$login])['login:'.$login] ?? null;
        $validOperation = match ($validated['operation']) {
            'link' => $link?->user_id === null,
            'unlink', 'transfer' => $link?->user_id !== null,
            default => false,
        };
        abort_unless($link?->id === $accountId && $validOperation, 409);

        $account = $manager->change(
            $admin,
            $serverId,
            $login,
            $accountId,
            (int) $validated['ownership_revision'],
            isset($validated['new_user_id']) ? (int) $validated['new_user_id'] : null,
            isset($validated['registration_game_server_id']) ? (int) $validated['registration_game_server_id'] : null,
            (string) $validated['reason'],
        );

        return redirect()->route('admin.game-accounts.show', ['login_server_id' => $account->login_server_id, 'login' => $account->game_login])
            ->with('status', __('Game account ownership updated.'));
    }

    private function managerAdmin(): Admin
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof Admin && $admin->is_active && $admin->hasPermission(AdminPermission::UsersManage), 403);

        return $admin;
    }

    /**
     * @param  list<string>  $logins
     * @return array<string,UserGameAccount>
     */
    private function links(LoginServer $server, array $logins): array
    {
        if ($logins === []) {
            return [];
        }
        $normalized = array_map(static fn (string $login): string => Str::lower(trim($login)), $logins);
        $query = UserGameAccount::query()
            ->select(['id', 'user_id', 'login_server_id', 'game_login', 'normalized_login', 'creation_status', 'ownership_revision', 'registration_game_server_id', 'password_write_token'])
            ->where('login_server_id', $server->id)
            ->whereIn('normalized_login', $normalized)
            ->with('user:id,name,email');
        // Match using the same collation as the unique CMS binding index.
        // A matched but nonidentical external login is flagged, not assigned.
        foreach ($normalized as $index => $login) {
            $query->selectRaw('CASE WHEN normalized_login = ? THEN 1 ELSE 0 END AS catalogue_match_'.$index, [$login]);
        }
        $links = [];
        foreach ($query->get() as $link) {
            foreach ($logins as $index => $login) {
                if ((int) $link->getAttribute('catalogue_match_'.$index) === 1) {
                    $links['login:'.$login] = $link;
                }
            }
        }

        return $links;
    }

    /**
     * @param  array{login:string,created_at:string|null,last_active:int,status:string}  $summary
     * @param  array<string,UserGameAccount>  $links
     * @return array{login:string,created_at:string|null,last_active:string|null,status:string,binding:string,owner:User|null}
     */
    private function row(array $summary, array $links): array
    {
        $login = $summary['login'];
        $link = $links['login:'.$login] ?? null;
        $binding = 'unlinked';
        $owner = null;
        if ($link !== null) {
            // Do not attribute a case-variant external identity to an existing
            // CMS user without independently proving the collation contract.
            if ($link->game_login !== $login) {
                $binding = 'conflict';
            } else {
                $binding = match ($link->creation_status) {
                    UserGameAccount::STATUS_ACTIVE => $link->user_id === null ? 'unlinked' : 'linked',
                    UserGameAccount::STATUS_PENDING => 'pending',
                    UserGameAccount::STATUS_FAILED => 'failed',
                    default => 'conflict',
                };
                $owner = $link->user;
            }
        }

        return [
            'login' => $login,
            'created_at' => $this->dateLabel($summary['created_at']),
            'last_active' => $this->dateLabel($summary['last_active']),
            'status' => $summary['status'],
            'binding' => $binding,
            'owner' => $owner,
        ];
    }

    /**
     * @param  list<string>  $logins
     * @return list<int>|null
     */
    private function counts(LoginServer $server, array $logins): ?array
    {
        if ($logins === []) {
            return [];
        }
        $worlds = $server->gameServers()->get();
        if ($worlds->isEmpty()) {
            return null;
        }
        $totals = array_fill(0, count($logins), 0);
        foreach ($worlds as $world) {
            $counts = $this->readWorld($world, fn (): array => $this->gateway->characterCounts($world, $logins));
            if ($counts === null || count($counts) !== count($totals)) {
                return null;
            }
            foreach ($counts as $index => $count) {
                $totals[$index] += $count;
            }
        }

        return $totals;
    }

    /**
     * @template T of array
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private function readLogin(LoginServer $server, callable $read): ?array
    {
        if ($this->cooldown->isCoolingDown(ExternalServerCooldown::LOGIN_SERVER, $server->id) || $this->cooldown->isCoolingDown(self::LOGIN_CATALOGUE, $server->id)) {
            return null;
        }
        try {
            return $read();
        } catch (Throwable $exception) {
            $this->cooldown->trip(self::LOGIN_CATALOGUE, $server->id);
            Log::warning('Admin game account read failed.', ['login_server_id' => $server->id, 'exception_class' => $exception::class]);

            return null;
        }
    }

    /**
     * @template T of array
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private function readWorld(GameServer $server, callable $read): ?array
    {
        if ($server->connectionConfigured() === false) {
            return null;
        }
        if ($this->cooldown->isCoolingDown(ExternalServerCooldown::GAME_SERVER, $server->id) || $this->cooldown->isCoolingDown(self::GAME_CATALOGUE, $server->id)) {
            return null;
        }
        try {
            if ($this->gateway->supportsGameServer($server) === false) {
                return null;
            }

            return $read();
        } catch (Throwable $exception) {
            $this->cooldown->trip(self::GAME_CATALOGUE, $server->id);
            Log::warning('Admin game character read failed.', ['game_server_id' => $server->id, 'exception_class' => $exception::class]);

            return null;
        }
    }

    private function dateLabel(string|int|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if (ctype_digit((string) $value)) {
                $timestamp = (int) $value;
                if ($timestamp <= 0 || $timestamp > 9999999999999) {
                    return null;
                }
                $seconds = $timestamp > 99999999999 ? intdiv($timestamp, 1000) : $timestamp;
                $date = CarbonImmutable::createFromTimestampUTC($seconds)->setTimezone((string) config('app.timezone'));
            } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?\z/', (string) $value) === 1 && str_starts_with((string) $value, '0000-') === false) {
                $date = CarbonImmutable::parse((string) $value);
            } else {
                return null;
            }

            return $date->format('d.m.Y H:i');
        } catch (Throwable) {
            return null;
        }
    }
}
