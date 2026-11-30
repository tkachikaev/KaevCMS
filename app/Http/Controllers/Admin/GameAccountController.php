<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\GameAccountGateway;
use App\Http\Controllers\Controller;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\UserGameAccount;
use App\Services\Servers\ExternalServerCooldown;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

final class GameAccountController extends Controller
{
    private const LOGIN_CATALOGUE = 'admin-login-catalogue';

    private const GAME_CATALOGUE = 'admin-game-catalogue';

    public function __construct(
        private readonly GameAccountGateway $gateway,
        private readonly ExternalServerCooldown $cooldown,
    ) {}

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'login_server_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:255'],
            'after' => ['nullable', 'string', 'max:255'],
        ]);
        $servers = LoginServer::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $selectedId = $validated['login_server_id'] ?? $servers->first()?->id;
        $server = $selectedId === null ? null : LoginServer::query()->findOrFail($selectedId);
        $search = (string) ($validated['q'] ?? '');
        $after = $validated['after'] ?? null;
        $accounts = [];
        $next = null;
        $unavailable = false;
        $countsComplete = true;
        if ($server !== null) {
            $page = $this->readLogin($server, fn (): array => $this->gateway->accountPage($server, $search, $after));
            $unavailable = $page === null;
            if ($page !== null) {
                $next = $page['next_cursor'];
                $logins = array_column($page['accounts'], 'login');
                $links = $this->links($server, $logins);
                $counts = $this->counts($server, $logins);
                $countsComplete = $counts !== null;
                foreach ($page['accounts'] as $index => $account) {
                    $accounts[] = $this->row($account, $links) + ['character_count' => $counts[$index] ?? null];
                }
            }
        }

        return view('admin.game-accounts.index', compact('servers', 'server', 'search', 'after', 'accounts', 'next', 'unavailable', 'countsComplete'));
    }

    public function show(Request $request): View
    {
        $validated = $request->validate([
            'login_server_id' => ['required', 'integer', 'min:1'],
            'login' => ['required', 'string', 'max:255'],
            'history_page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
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
            ? $link->ownershipEvents()->orderByDesc('revision')->paginate(25, ['*'], 'history_page')->appends(['login_server_id' => $server->id, 'login' => $login])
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
                    'characters' => $this->gateway->characters($world, $login),
                    'count' => $this->gateway->characterCounts($world, [$login])[0],
                ]);
                $worlds[] = ['server' => $world, 'data' => $data];
            }
        }

        return view('admin.game-accounts.show', compact('server', 'login', 'account', 'worlds', 'unavailable', 'missing', 'history'));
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
            ->select(['id', 'user_id', 'login_server_id', 'game_login', 'normalized_login', 'creation_status'])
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
     * @return array{login:string,created_at:string|null,last_active:string|null,status:string,binding:string,owner:\App\Models\User|null}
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

    /** @param list<string> $logins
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
     * @param  callable(): T  $read
     * @return T|null
     */
    private function readLogin(LoginServer $server, callable $read): ?array
    {
        if ($this->cooldown->isCoolingDown(ExternalServerCooldown::LOGIN_SERVER, $server->id)
            || $this->cooldown->isCoolingDown(self::LOGIN_CATALOGUE, $server->id)) {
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
     * @param  callable(): T  $read
     * @return T|null
     */
    private function readWorld(GameServer $server, callable $read): ?array
    {
        if (! $server->connectionConfigured()
            || $this->cooldown->isCoolingDown(ExternalServerCooldown::GAME_SERVER, $server->id)
            || $this->cooldown->isCoolingDown(self::GAME_CATALOGUE, $server->id)) {
            return null;
        }
        try {
            if (! $this->gateway->supportsGameServer($server)) {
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
            } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?\z/', (string) $value) === 1 && ! str_starts_with((string) $value, '0000-')) {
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
