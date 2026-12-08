<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Services\AuditLogger;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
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
     * @param list<array{currency:string,threshold:string,percent:string}> $rules
     * @return array{enabled:string,snapshot:string,rule_count:int,rules:list<array{currency:string,threshold:string,percent:string}>}
     */
    private function payload(array $rules): array
    {
        return ['enabled' => '1', 'snapshot' => app(DonationBonusSettings::class)->read()['snapshot'], 'rule_count' => count($rules), 'rules' => $rules];
    }
}
