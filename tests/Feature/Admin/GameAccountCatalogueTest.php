<?php

namespace Tests\Feature\Admin;

use App\Auth\AdminRole;
use App\Contracts\GameAccountGateway;
use App\Models\Admin;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\Servers\ExternalServerCooldown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\InteractsWithServerFixtures;
use Tests\Fakes\FakeGameAccountGateway;
use Tests\TestCase;

final class GameAccountCatalogueTest extends TestCase
{
    use InteractsWithServerFixtures, RefreshDatabase;

    public function test_catalogue_and_details_show_external_accounts_without_cross_server_ownership(): void
    {
        [$loginServer, $world] = $this->freshMobiusServerPair();
        $other = LoginServer::factory()->create(['name' => 'Other LoginServer']);
        $owner = User::factory()->create(['name' => 'CatalogueOwner']);
        $otherOwner = User::factory()->create(['name' => 'OtherOwner']);
        UserGameAccount::factory()->for($owner)->registeredOn($world)->create(['game_login' => 'Linked123']);
        UserGameAccount::factory()->for($otherOwner)->orphaned($other)->create(['game_login' => 'Unlinked123']);
        $gateway = new FakeGameAccountGateway;
        foreach (['Linked123', 'Unlinked123'] as $login) {
            $gateway->summaries[$loginServer->id.':'.strtolower($login)] = [
                'login' => $login, 'created_at' => null, 'last_active' => 0, 'status' => 'active',
            ];
        }
        $gateway->characterCountsByServer[$world->id] = ['Linked123' => 2, 'Unlinked123' => 1];
        $gateway->charactersByServer[$world->id] = [
            ['name' => 'ExternalCharacter', 'level' => 80, 'online' => false],
        ];
        $this->app->instance(GameAccountGateway::class, $gateway);
        $admin = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $this->actingAs($admin, 'admin')->get('/admin/game-accounts?login_server_id='.$loginServer->id)
            ->assertOk()
            ->assertSee(route('admin.game-accounts.show', ['login_server_id' => $loginServer->id, 'login' => 'Linked123']))
            ->assertSee(route('admin.game-accounts.show', ['login_server_id' => $loginServer->id, 'login' => 'Unlinked123']))
            ->assertDontSee('data-ud-menu', false)
            ->assertDontSee(route('admin.game-accounts.ownership', ['login_server_id' => $loginServer->id, 'login' => 'Linked123', 'operation' => 'unlink']))
            ->assertViewHas('accounts', function (array $accounts) use ($owner): bool {
                return count($accounts) === 2
                    && $accounts[0]['owner']?->id === $owner->id
                    && $accounts[0]['character_count'] === 2
                    && $accounts[1]['binding'] === 'unlinked'
                    && $accounts[1]['owner'] === null
                    && $accounts[1]['character_count'] === 1;
            });
        $this->assertSame(1, $gateway->characterCountCalls);
        $this->assertSame(0, $gateway->characterCalls);
        $this->get(route('admin.game-accounts.index', ['login_server_id' => $loginServer->id, 'binding' => 'linked']))
            ->assertOk()->assertViewHas('accounts', fn (array $accounts): bool => array_column($accounts, 'login') === ['Linked123']);
        $this->get(route('admin.game-accounts.index', ['login_server_id' => $loginServer->id, 'binding' => 'unlinked']))
            ->assertOk()->assertViewHas('accounts', fn (array $accounts): bool => array_column($accounts, 'login') === ['Unlinked123']);
        $this->get(route('admin.game-accounts.index', ['login_server_id' => $loginServer->id, 'binding' => 'linked', 'q' => 'Unlinked']))
            ->assertOk()->assertViewHas('accounts', []);
        $this->actingAs($admin, 'admin')->get('/admin/game-accounts/details?login_server_id='.$loginServer->id.'&login=Unlinked123')
            ->assertOk()->assertSee('ExternalCharacter');
        $this->get(route('admin.game-accounts.show', ['login_server_id' => $loginServer->id, 'login' => 'Unlinked123', 'target_user_id' => $owner->id]))
            ->assertOk()
            ->assertSee(route('admin.game-accounts.ownership', ['login_server_id' => $loginServer->id, 'login' => 'Unlinked123', 'operation' => 'link', 'target_user_id' => $owner->id]));
        $this->assertDatabaseCount('user_game_accounts', 2);
    }

    public function test_missing_or_unavailable_account_keeps_local_unlink_action_without_allowing_link(): void
    {
        [$loginServer, $world] = $this->freshMobiusServerPair();
        $owner = User::factory()->create(['name' => 'MissingAccountOwner']);
        $account = UserGameAccount::factory()->for($owner)->registeredOn($world)->create(['game_login' => 'Missing123']);
        $gateway = new class extends FakeGameAccountGateway
        {
            public bool $unavailable = false;

            public function accountSummary(LoginServer $loginServer, string $login): ?array
            {
                if ($this->unavailable) {
                    throw new RuntimeException('external_unavailable');
                }

                return null;
            }
        };
        $this->app->instance(GameAccountGateway::class, $gateway);
        $admin = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $params = ['login_server_id' => $loginServer->id, 'login' => 'Missing123'];
        $url = route('admin.game-accounts.show', $params);
        $unlink = route('admin.game-accounts.ownership', $params + ['operation' => 'unlink']);
        $link = route('admin.game-accounts.ownership', $params + ['operation' => 'link']);

        $this->actingAs($admin, 'admin')->get($url)->assertOk()
            ->assertSee(__('The game account is no longer present on this LoginServer.'))
            ->assertSee('MissingAccountOwner')->assertSee($unlink)->assertDontSee($link);
        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Auditor]), 'admin')
            ->get($url)->assertOk()->assertSee('MissingAccountOwner')->assertDontSee($unlink);

        $gateway->unavailable = true;
        $this->actingAs($admin, 'admin')->get($url)->assertOk()
            ->assertSee(__('The LoginServer account data is unavailable. Try again later.'))
            ->assertSee($unlink)->assertDontSee($link);
        $this->get(route('admin.game-accounts.show', ['login_server_id' => $loginServer->id, 'login' => 'missing123']))
            ->assertOk()->assertDontSee('MissingAccountOwner');
        $account->forceFill(['user_id' => null])->save();
        $this->get($url)->assertOk()->assertDontSee($link)->assertDontSee($unlink);
        $this->assertSame(0, $gateway->characterCalls);
    }

    public function test_user_details_count_characters_in_batches_by_login_server(): void
    {
        [$loginServer, $world] = $this->freshMobiusServerPair();
        $secondWorld = GameServer::factory()->for($loginServer)->create();
        $otherLogin = LoginServer::factory()->create();
        $otherWorld = GameServer::factory()->for($otherLogin)->create();
        $user = User::factory()->create();
        $first = UserGameAccount::factory()->for($user)->registeredOn($world)->create(['game_login' => 'First123']);
        $second = UserGameAccount::factory()->for($user)->registeredOn($world)->create(['game_login' => 'Second123']);
        $other = UserGameAccount::factory()->for($user)->registeredOn($otherWorld)->create(['game_login' => 'First123']);
        $gateway = new FakeGameAccountGateway;
        $gateway->characterCountsByServer = [
            $world->id => ['First123' => 3],
            $secondWorld->id => ['First123' => 2],
            $otherWorld->id => ['First123' => 7],
        ];
        $this->app->instance(GameAccountGateway::class, $gateway);
        $url = route('admin.users.show', $user);

        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Administrator]), 'admin')
            ->get($url)
            ->assertOk()
            ->assertViewHas('characterCounts', fn (array $counts): bool => $counts[$first->id] === 5 && $counts[$second->id] === 0 && $counts[$other->id] === 7)
            ->assertSee(__('Characters'))
            ->assertSee(route('admin.game-accounts.show', ['login_server_id' => $loginServer->id, 'login' => 'First123']));
        $this->assertSame(3, $gateway->characterCountCalls);
        $this->assertSame(0, $gateway->characterCalls);

        app(ExternalServerCooldown::class)->trip(ExternalServerCooldown::GAME_SERVER, $secondWorld->id);
        $this->get($url)->assertOk()
            ->assertViewHas('characterCounts', fn (array $counts): bool => $counts[$first->id] === null && $counts[$other->id] === 7);
        $this->assertSame(4, $gateway->characterCountCalls);

        $gateway->failCharacters = true;
        $this->get($url)
            ->assertOk()
            ->assertViewHas('characterCounts', fn (array $counts): bool => array_key_exists($first->id, $counts) && $counts[$first->id] === null);
    }

    public function test_binding_filter_continues_across_bounded_source_pages(): void
    {
        [$loginServer, $world] = $this->freshMobiusServerPair();
        $owner = User::factory()->create();
        UserGameAccount::factory()->for($owner)->registeredOn($world)->create(['game_login' => 'Scan201']);
        $gateway = new FakeGameAccountGateway;
        for ($index = 1; $index <= 201; $index++) {
            $login = sprintf('Scan%03d', $index);
            $gateway->summaries[$loginServer->id.':'.strtolower($login)] = [
                'login' => $login, 'created_at' => null, 'last_active' => 0, 'status' => 'active',
            ];
        }
        $this->app->instance(GameAccountGateway::class, $gateway);
        $params = ['login_server_id' => $loginServer->id, 'binding' => 'linked', 'q' => 'Scan'];

        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Auditor]), 'admin')
            ->get(route('admin.game-accounts.index', $params))
            ->assertOk()
            ->assertViewHas('accounts', [])
            ->assertViewHas('next', 'Scan200')
            ->assertSee('after=Scan200')
            ->assertSee('binding=linked');
        $this->assertSame(0, $gateway->characterCountCalls);

        $this->get(route('admin.game-accounts.index', $params + ['after' => 'Scan200']))
            ->assertOk()
            ->assertViewHas('accounts', fn (array $accounts): bool => array_column($accounts, 'login') === ['Scan201'])
            ->assertViewHas('next', null);
        $this->assertSame(1, $gateway->characterCountCalls);
        $this->assertSame(0, $gateway->characterCalls);
    }

    public function test_details_use_shared_character_avatars_and_levels_for_unlinked_accounts(): void
    {
        [$loginServer, $world] = $this->freshMobiusServerPair();
        $root = storage_path('framework/testing/character-assets-'.Str::uuid());
        config()->set('cms.game_assets.uploads_path', $root);

        try {
            File::ensureDirectoryExists($root.'/characters/common/human/female');
            File::put($root.'/characters/common/human/female/mage.webp', 'avatar');

            $gateway = new FakeGameAccountGateway;
            $gateway->summaries[$loginServer->id.':external123'] = [
                'login' => 'external123', 'created_at' => null, 'last_active' => 0, 'status' => 'active',
            ];
            $gateway->charactersByServer[$world->id] = [
                ['name' => 'MageCharacter', 'level' => 80, 'race' => 0, 'gender' => 1, 'class_id' => 10, 'online' => true],
                ['name' => 'FallbackCharacter', 'level' => 5, 'race' => -1, 'gender' => -1, 'class_id' => -1, 'online' => false],
            ];
            $gateway->characterCountsByServer[$world->id] = ['external123' => 2];
            $this->app->instance(GameAccountGateway::class, $gateway);

            $this->actingAs(Admin::factory()->create(['role' => AdminRole::Auditor]), 'admin')
                ->get('/admin/game-accounts/details?login_server_id='.$loginServer->id.'&login=external123')
                ->assertOk()
                ->assertSee('MageCharacter')
                ->assertSee('FallbackCharacter')
                ->assertSee('data-character-race="human"', false)
                ->assertSee('data-character-gender="female"', false)
                ->assertSee('data-character-archetype="mage"', false)
                ->assertSee('/uploads/game-assets/characters/common/human/female/mage.webp', false)
                ->assertViewHas('worlds', function (array $worlds): bool {
                    $characters = $worlds[0]['data']['characters'];

                    return $characters[0]['level'] === 80
                        && $characters[0]['class_name'] !== ''
                        && $characters[1]['level'] === 5
                        && $characters[1]['avatar_url'] === null;
                });

            $this->assertSame(1, $gateway->characterCalls);
            $this->assertDatabaseCount('user_game_accounts', 0);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_catalogue_is_restricted_and_unavailable_world_does_not_report_zero(): void
    {
        [$loginServer, $world] = $this->freshMobiusServerPair();
        $gateway = new FakeGameAccountGateway;
        $gateway->summaries[$loginServer->id.':external123'] = [
            'login' => 'external123', 'created_at' => null, 'last_active' => 0, 'status' => 'unknown',
        ];
        $gateway->failCharacters = true;
        $this->app->instance(GameAccountGateway::class, $gateway);
        $path = '/admin/game-accounts?login_server_id='.$loginServer->id;
        $this->get($path)->assertRedirect(route('admin.login'));
        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Editor]), 'admin')->get($path)->assertForbidden();
        $this->actingAs(Admin::factory()->create(['role' => AdminRole::Auditor]), 'admin')->get($path)
            ->assertOk()->assertViewHas('accounts', fn (array $accounts): bool => count($accounts) === 1 && $accounts[0]['character_count'] === null);
    }
}
