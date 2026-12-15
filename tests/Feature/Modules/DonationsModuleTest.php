<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Modules\ModuleAdminAccessRegistry;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleMigrationManager;
use App\Support\Modules\ModuleNavigationRegistry;
use App\Support\Modules\ModuleRuntime;
use App\Support\Themes\AccountThemeManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use RuntimeException;
use Tests\TestCase;

class DonationsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $modules = app(ModuleManager::class);
        $module = $modules->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
    }

    public function test_bundled_donations_is_valid_migrates_and_starts_hidden(): void
    {
        $module = app(ModuleManager::class)->inspect('donations');
        $this->assertTrue($module['valid'], implode(PHP_EOL, $module['errors']));
        $this->assertTrue($module['compatible']);
        $this->assertDatabaseHas('cms_modules', ['id' => 'donations', 'version' => $module['version'], 'enabled' => true]);
        $this->assertTrue($module['enabled']);
        $this->assertSame([], $module['pending_migrations']);
        $this->assertTrue(Schema::hasTable('module_donation_settings'));
        $this->assertDatabaseHas('module_donation_settings', ['id' => 1, 'show_in_account' => false]);
        $this->assertContains('admin.module-pages.donations.index', array_column(app(ModuleNavigationRegistry::class)->adminLinks(), 'route'));
        $this->assertNotContains('modules.donations.index', array_column(app(ModuleNavigationRegistry::class)->accountLinks(), 'route'));
        $this->assertTrue(app(ModuleAdminAccessRegistry::class)->isRegistered('admin.module-pages.donations.index'));
        $this->assertTrue(app(ModuleAdminAccessRegistry::class)->isRegistered('admin.module-pages.donations.settings.update'));
    }

    public function test_primepayments_test_order_index_has_a_mysql_compatible_name_and_remains_unique(): void
    {
        $indexes = collect(Schema::getIndexes('module_donation_primepayments_admin_tests'));
        $index = $indexes->firstWhere('name', 'donation_primepayments_test_order_unique');

        $this->assertIsArray($index);
        $this->assertTrue($index['unique']);
        $this->assertSame(['provider_order_id'], $index['columns']);
        foreach ($indexes as $definition) {
            $this->assertLessThanOrEqual(64, strlen($definition['name']));
        }
    }

    public function test_primepayments_index_name_fix_accepts_only_reviewed_applied_checksums(): void
    {
        $name = '2026_12_09_140000_create_primepayments_admin_tests.php';
        $module = [
            'id' => 'donations',
            'migrations_path' => base_path('modules/donations/database/migrations'),
            'migration_files' => [$name => base_path('modules/donations/database/migrations/'.$name)],
        ];
        $manager = app(ModuleMigrationManager::class);
        foreach ([
            'c645d64b6ef081f609d7d626c9e1ed3bc7123f74c9995d8c46030f415eb510f3',
            '4ace522269d353ec786414a271e136e898267015e93a0f5585109cc2d384e794',
            str_repeat('0', 64),
        ] as $checksum) {
            DB::table('cms_module_migrations')->where('module_id', 'donations')->where('migration', $name)->update(['checksum' => $checksum]);
            $manager->forgetApplied();
            $this->assertSame($checksum === str_repeat('0', 64) ? [$name] : [], $manager->inspect($module)['modified_migrations']);
        }
    }

    public function test_top_up_is_reached_from_the_wallet_not_from_the_account_sidebar(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        $navigation = app(ModuleNavigationRegistry::class);
        $navigation->registerAccountLink(
            moduleId: 'donations',
            routeName: 'modules.donations.index',
            labelKey: 'module-donations::messages.navigation_label',
            descriptionKey: 'module-donations::messages.navigation_description',
            sortOrder: 70,
            inSidebar: false,
        );

        $this->assertContains('modules.donations.index', array_column($navigation->accountLinks(), 'route'));
        $this->assertNotContains('modules.donations.index', array_column($navigation->sidebarAccountLinks(), 'route'));

        $user = User::factory()->create();
        $this->actingAs($user)->get('/account/wallet')
            ->assertOk()
            ->assertSee('account-wallet-topup', false)
            ->assertSee('data-wallet-topup', false)
            ->assertDontSee(__('module-donations::messages.navigation_description'));
    }

    public function test_player_does_not_see_page_until_opted_in_and_never_gets_checkout(): void
    {
        $user = User::factory()->create();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        foreach (['luxury', 'kaev-aurelia', 'kaev-classic'] as $theme) {
            app(AccountThemeManager::class)->activate($theme);
            app(DonationSettings::class)->updateVisibility(false, $owner);
            $this->actingAs($user)->get('/modules/donations')->assertNotFound();
            app(DonationSettings::class)->updateVisibility(true, $owner);
            $response = $this->actingAs($user)->get('/modules/donations')->assertOk()
                ->assertSee(__('module-donations::messages.account_title'))
                ->assertSee('data-testid="donations-no-currencies"', false)
                ->assertDontSee('name="payment_amount"', false)
                ->assertDontSee('https://yoomoney.ru/quickpay/confirm');
            if ($theme !== 'kaev-classic') {
                // Classic deliberately omits page subtitles; other themes render them.
                $response->assertSee(__('module-donations::messages.account_description'));
            }
            $this->assertDatabaseCount('wallet_entries', 0);
            $this->actingAs($user)->post('/modules/donations')->assertStatus(405);
        }
    }

    public function test_admin_permissions_and_visibility_update(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $admin = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);

        $this->actingAs($editor, 'admin')->get('/admin/extensions/donations')->assertForbidden();
        $this->actingAs($editor, 'admin')->put('/admin/extensions/donations/settings', ['show_in_account' => '1'])->assertForbidden();
        $this->actingAs($auditor, 'admin')->get('/admin/extensions/donations')->assertOk();
        $this->actingAs($auditor, 'admin')->put('/admin/extensions/donations/settings', ['show_in_account' => '1'])->assertForbidden();
        $this->actingAs($owner, 'admin')->get('/admin/extensions/donations')->assertOk();
        $this->actingAs($owner, 'admin')->put('/admin/extensions/donations/settings', ['show_in_account' => '1'])->assertRedirect();
        $this->assertTrue(app(DonationSettings::class)->isVisibleToPlayers());
        $this->actingAs($admin, 'admin')->put('/admin/extensions/donations/settings', ['show_in_account' => '0'])->assertRedirect();
        $this->assertFalse(app(DonationSettings::class)->isVisibleToPlayers());
        $this->assertSame(2, AuditLog::query()->where('action', 'donations.visibility_updated')->count());
    }

    public function test_invalid_settings_do_not_change_player_visibility(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin')
            ->put('/admin/extensions/donations/settings', ['show_in_account' => 'invalid'])
            ->assertSessionHasErrors('show_in_account');
        $this->assertDatabaseHas('module_donation_settings', ['id' => 1, 'show_in_account' => false]);
    }

    public function test_service_rejects_editor_even_when_called_directly(): void
    {
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);
        $this->expectException(AuthorizationException::class);
        app(DonationSettings::class)->updateVisibility(true, $editor);
    }

    public function test_missing_or_corrupt_settings_fail_closed(): void
    {
        DonationSetting::query()->whereKey(1)->delete();
        $this->assertFalse(app(DonationSettings::class)->isVisibleToPlayers());
        $user = User::factory()->create();
        $this->actingAs($user)->get('/modules/donations')->assertNotFound();
    }

    public function test_failed_audit_rolls_back_settings_change(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $audit = $this->mock(AuditLogger::class);
        $audit->shouldReceive('success')->once()->andReturn(null);
        try {
            app(DonationSettings::class)->updateVisibility(true, $owner);
            $this->fail('Expected failed audit to abort settings update.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('module_donation_settings', ['id' => 1, 'show_in_account' => false]);
        }
    }

    public function test_module_disable_does_not_modify_core_wallet_data(): void
    {
        $user = User::factory()->create();
        $walletId = $user->wallet()->value('id');
        app(ModuleManager::class)->disable('donations');
        $this->actingAs($user)->get('/modules/donations')->assertNotFound();
        $this->assertSame($walletId, $user->wallet()->value('id'));
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertTrue(Schema::hasTable('wallets'));
    }
}
