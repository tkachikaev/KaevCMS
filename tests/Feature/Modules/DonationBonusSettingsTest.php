<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Support\Str;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use LogicException;
use RuntimeException;
use Tests\Concerns\RefreshDonationDatabase;
use Tests\TestCase;

class DonationBonusSettingsTest extends TestCase
{
    use RefreshDonationDatabase;

    private const URL = '/admin/extensions/donations/bonuses';

    private Admin $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleRuntime::class)->bootModule(app(ModuleManager::class)->enable('donations'));
        $this->owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($this->owner, 'admin');
    }

    public function test_highest_currency_threshold_rounding_limits_and_immutable_order(): void
    {
        $settings = app(DonationBonusSettings::class);
        $rates = app(DonationRates::class);
        $rates->saveRate('RUB', '2.50', true, $this->owner);
        $rates->saveRate('USD', '1', true, $this->owner);
        app(DonationSettings::class)->updateVisibility(true, $this->owner);
        $orders = app(DonationOrders::class);
        $user = User::factory()->create();
        $legacy = $orders->createDraft($user, 'RUB', 400, (string) Str::uuid());
        $rules = [
            ['currency' => 'RUB', 'threshold' => '500', 'percent' => '10'],
            ['currency' => 'RUB', 'threshold' => '1000', 'percent' => '15'],
            ['currency' => 'RUB', 'threshold' => '2000', 'percent' => '20'],
            ['currency' => 'USD', 'threshold' => '100', 'percent' => '100'],
        ];
        $settings->save(true, $rules, $settings->read()['snapshot'], $this->owner);
        config(['donation-payments.bonus_quotes_enabled' => false]);
        $this->assertSame(0, $rates->quote('RUB', 400)['bonus_coins']); // Emergency guard.
        config(['donation-payments.bonus_quotes_enabled' => true]);
        foreach ([[199, 0, 0], [200, 10, 20], [209, 10, 20], [399, 10, 39], [400, 15, 60], [799, 15, 119], [800, 20, 160]] as [$coins, $percent, $bonus]) {
            $quote = $rates->quote('RUB', $coins);
            $this->assertSame($coins * 250, $quote['total_minor']);
            $this->assertSame($percent, $quote['bonus_percent']);
            $this->assertSame($bonus, $quote['bonus_coins']);
            $this->assertSame($coins + $bonus, $quote['total_coins']);
        }
        $this->assertSame(2000000, $rates->quote('USD', 1000000)['total_coins']);
        $this->assertSame(0, $legacy->fresh()->bonusSnapshot()['bonus_coins']);
        $key = (string) Str::uuid();
        $order = $orders->createDraft($user, 'RUB', 400, $key);
        $this->assertSame(['bonus_percent' => 15, 'bonus_coins' => 60, 'total_coins' => 460], $order->fresh()->bonusSnapshot());
        $settings->save(false, $rules, $settings->read()['snapshot'], $this->owner);
        $this->assertSame(0, $rates->quote('RUB', 400)['bonus_coins']);
        $this->assertSame($order->bonusSnapshot(), $orders->createDraft($user, 'RUB', 400, $key)->bonusSnapshot());
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->expectException(LogicException::class);
        $order->forceFill(['bonus_percent' => 20, 'bonus_coins' => 80])->save();
    }

    public function test_legacy_and_invalid_snapshot_are_distinguished(): void
    {
        $legacy = new DonationOrder;
        $legacy->setRawAttributes(['coins' => '12']);
        $this->assertSame(['bonus_percent' => 0, 'bonus_coins' => 0, 'total_coins' => 12], $legacy->bonusSnapshot());
        $legacy->setRawAttributes(['coins' => '12', 'bonus_percent' => 50, 'bonus_coins' => 7]);
        $this->expectException(RuntimeException::class);
        $legacy->bonusSnapshot();
    }

    public function test_defaults_exact_currency_thresholds_and_no_credit(): void
    {
        $settings = app(DonationBonusSettings::class);
        $this->assertFalse($settings->read()['enabled']);
        $this->assertSame([], $settings->read()['rules']);
        $this->get(self::URL)->assertOk();
        $this->put(self::URL, $this->payload([
            ['currency' => 'RUB', 'threshold' => '1000,50', 'percent' => '15'],
            ['currency' => 'JPY', 'threshold' => '500', 'percent' => '10'],
            ['currency' => 'RUB', 'threshold' => '500', 'percent' => '10'],
        ]))->assertRedirect(self::URL)->assertSessionHasNoErrors();

        $state = $settings->read();
        $this->assertTrue($state['enabled']);
        $this->assertSame([
            ['currency' => 'JPY', 'threshold_minor' => 500, 'percent' => 10],
            ['currency' => 'RUB', 'threshold_minor' => 50000, 'percent' => 10],
            ['currency' => 'RUB', 'threshold_minor' => 100050, 'percent' => 15],
        ], $state['rules']);
        $this->assertSame(1, AuditLog::query()->where('action', 'donations.bonuses_updated')->count());
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_invalid_duplicate_and_stale_settings_never_overwrite_rules(): void
    {
        $settings = app(DonationBonusSettings::class);
        $original = $settings->read();
        $valid = ['currency' => 'RUB', 'threshold' => '500', 'percent' => '10'];
        foreach ([
            [$valid, [...$valid, 'threshold' => '500.00']],
            [[...$valid, 'threshold' => '500.001']],
            [[...$valid, 'threshold' => '0']],
            [[...$valid, 'percent' => '101']],
            [[...$valid, 'currency' => 'ZZZ']],
        ] as $rules) {
            $this->from(self::URL)->put(self::URL, $this->payload($rules))->assertSessionHasErrors();
            $this->assertSame($original, $settings->read());
        }
        $payload = $this->payload([$valid]);
        $this->put(self::URL, $payload)->assertSessionHasNoErrors();
        $saved = $settings->read();
        $this->from(self::URL)->put(self::URL, [...$payload, 'enabled' => '0'])->assertSessionHasErrors('snapshot');
        $this->assertSame($saved, $settings->read());
    }

    public function test_audit_failure_rolls_back_and_auditor_cannot_write(): void
    {
        $settings = app(DonationBonusSettings::class);
        $before = $settings->read();
        $payload = $this->payload([['currency' => 'RUB', 'threshold' => '500', 'percent' => '10']]);
        $editor = Admin::factory()->create(['role' => AdminRole::Editor]);
        $this->actingAs($editor, 'admin')->get(self::URL)->assertForbidden();
        $this->put(self::URL, $payload)->assertForbidden();
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->get(self::URL)->assertOk();
        $this->put(self::URL, $payload)->assertForbidden();
        $this->actingAs($this->owner, 'admin');
        $this->mock(AuditLogger::class)->shouldReceive('success')->once()->andReturn(null);
        try {
            app(DonationBonusSettings::class)->save(true, $payload['rules'], $payload['snapshot'], $this->owner);
            $this->fail('Audit failure must roll back bonus settings.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to audit Donations bonus settings.', $exception->getMessage());
        }
        $this->assertSame($before, $settings->read());
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    /**
     * @param  list<array{currency:string,threshold:string,percent:string}>  $rules
     * @return array{enabled:string,snapshot:string,rule_count:int,rules:list<array{currency:string,threshold:string,percent:string}>}
     */
    private function payload(array $rules): array
    {
        return ['enabled' => '1', 'snapshot' => app(DonationBonusSettings::class)->read()['snapshot'], 'rule_count' => count($rules), 'rules' => $rules];
    }
}
