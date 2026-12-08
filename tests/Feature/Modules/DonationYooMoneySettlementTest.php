<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Contracts\WalletGateway;
use App\Models\Admin;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Wallet\CoreWalletGateway;
use App\Services\Wallet\WalletSource;
use App\Services\Wallet\WalletStatusService;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use KaevCMS\Modules\Donations\Models\DonationOrder;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use KaevCMS\Modules\Donations\Services\DonationYooMoneyReconciliation;
use RuntimeException;
use Tests\Concerns\RefreshDonationDatabase;
use Tests\TestCase;

final class DonationYooMoneySettlementTest extends TestCase
{
    use RefreshDonationDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        // Simulate the legacy emergency guards in isolated settlement tests.
        config()->set('donation-payments.callbacks_enabled', false);
        config()->set('donation-payments.credits_enabled', false);
        config()->set('wallet.enabled_sources.donations', false);
    }

    /** @return array{0:User,1:DonationOrder} */
    private function prepared(string $mode = 'live', int $bonusPercent = 0): array
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'yoomoney', true, $mode, ['RUB'], [
            'receiver' => '410012345678901', 'notification_secret' => 'private-secret',
            'history_token' => str_repeat('s', 36),
        ]);
        if ($bonusPercent > 0) {
            config(['donation-payments.bonus_quotes_enabled' => true]);
            $bonuses = app(DonationBonusSettings::class);
            // Gross 120 RUB qualifies; net after commission 117.60 RUB does not.
            $bonuses->save(true, [['currency' => 'RUB', 'threshold' => '120', 'percent' => (string) $bonusPercent]],
                $bonuses->read()['snapshot'], $owner);
        }
        $player = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($player, 'RUB', 12, (string) Str::uuid());
        app(DonationPaymentPreparations::class)->prepare($player, $order->order_uuid, 'yoomoney');

        return [$player, $order];
    }

    /** RFC3986 signed notification, gross payer 120 RUB, net receiver 117.60 RUB. */
    private function signed(DonationOrder $order, string $operation = '44012345', array $overrides = [], string $secret = 'private-secret'): string
    {
        $fields = array_merge([
            'notification_type' => 'p2p-incoming', 'operation_id' => $operation,
            'amount' => '117.60', 'withdraw_amount' => '120.00',
            'currency' => '643', 'datetime' => '2026-10-17T13:00:00Z',
            'sender' => '410012345000000', 'codepro' => 'false',
            'label' => 'kaevcms-'.$order->order_uuid, 'unaccepted' => 'false',
            'test_notification' => 'false',
        ], $overrides);
        ksort($fields, SORT_STRING);
        $signature = hash_hmac('sha256', http_build_query($fields, '', '&', PHP_QUERY_RFC3986), $secret);
        $fields['sign'] = $signature;

        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    private function notify(string $body)
    {
        return $this->call('POST', '/payments/yoomoney/notify', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], $body);
    }

    private function openCredits(): void
    {
        config()->set('donation-payments.callbacks_enabled', true);
        config()->set('donation-payments.credits_enabled', true);
        config()->set('wallet.enabled_sources.donations', true);
    }

    public function test_release_defaults_reject_callbacks_and_never_change_wallet(): void
    {
        [$player, $order] = $this->prepared();
        $this->notify($this->signed($order))->assertStatus(503);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertSame('draft', $order->fresh()->status);
    }

    public function test_authenticated_notifications_are_durable_but_cannot_credit_without_both_gates(): void
    {
        [, $order] = $this->prepared();
        config()->set('donation-payments.callbacks_enabled', true);
        $body = $this->signed($order);
        $this->notify($body)->assertOk();
        $this->notify($body)->assertOk();
        $this->assertDatabaseCount('module_donation_payment_receipts', 1);
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'status' => 'pending', 'payer_amount_minor' => 12000, 'received_amount_minor' => 11760,
        ]);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertSame('draft', $order->fresh()->status);
        $raw = DB::table('module_donation_payment_receipts')->value('encrypted_notification');
        $this->assertStringNotContainsString('private-secret', (string) $raw);
        $this->assertStringNotContainsString('44012345', (string) $raw);
    }

    public function test_signed_gross_amount_mismatch_and_test_notifications_are_never_credited(): void
    {
        [, $order] = $this->prepared();
        $this->openCredits();
        $this->notify($this->signed($order, '44012346', ['withdraw_amount' => '119.99']))->assertOk();
        $this->notify($this->signed($order, '44012347', ['test_notification' => 'true']))->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_payment_id' => '44012346', 'status' => 'review', 'review_reason' => 'amount_or_currency_mismatch',
        ]);
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_payment_id' => '44012347', 'status' => 'test', 'review_reason' => 'test_notification',
        ]);
        $this->assertSame('draft', $order->fresh()->status);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_test_preparation_cannot_credit_even_when_all_gates_are_enabled(): void
    {
        [, $order] = $this->prepared('test');
        $this->openCredits();
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'test']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_exactly_once_same_signature_and_two_distinct_valid_operations(): void
    {
        [, $order] = $this->prepared();
        $this->openCredits();
        $body = $this->signed($order);
        $this->notify($body)->assertOk();
        $this->notify($body)->assertOk();
        $this->notify($this->signed($order, '44099999'))->assertOk();
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source' => 'donations', 'source_key' => 'donation:'.$order->order_uuid, 'amount' => 12]);
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_payment_id' => '44099999', 'status' => 'review', 'review_reason' => 'order_not_payable',
        ]);
        $this->assertSame('credited', $order->fresh()->status);
    }

    public function test_promised_bonus_is_settled_once_even_after_settings_and_new_quote_gate_close(): void
    {
        [$player, $order] = $this->prepared(bonusPercent: 50);
        $this->assertSame(['bonus_percent' => 50, 'bonus_coins' => 6, 'total_coins' => 18], $order->bonusSnapshot());
        config(['donation-payments.callbacks_enabled' => true]);
        $this->notify($this->signed($order))->assertOk(); // Persist verified evidence while credits are closed.
        $this->assertDatabaseCount('wallet_entries', 0);
        $settings = app(DonationBonusSettings::class);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $settings->save(false, [], $settings->read()['snapshot'], $owner);
        config(['donation-payments.bonus_quotes_enabled' => false]);
        $this->openCredits();
        $this->assertSame(1, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->notify($this->signed($order))->assertOk();
        $this->notify($this->signed($order, '44099999'))->assertOk();
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source' => 'donations', 'source_key' => 'donation:'.$order->order_uuid, 'amount' => 18]);
        $this->assertDatabaseHas('wallets', ['user_id' => $player->id, 'balance' => 18]);
        $this->assertSame('credited', $order->fresh()->status);
    }

    public function test_bonus_payment_to_blocked_wallet_is_credited_but_does_not_unblock_it(): void
    {
        [$player, $order] = $this->prepared(bonusPercent: 50);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(WalletStatusService::class)->change($owner, $player, true, (string) Str::uuid(), 'Payment review');
        $this->openCredits();
        $this->notify($this->signed($order))->assertOk();
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseHas('wallets', ['user_id' => $player->id, 'balance' => 18, 'is_blocked' => true]);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_pre_bonus_schema_callback_remains_payable_before_module_migration(): void
    {
        // SQLite DDL is transactional; do not drop columns inside MySQL's test transaction.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Legacy schema is covered by the isolated MySQL concurrency script.');
        }
        [$player, $order] = $this->prepared();
        Schema::table('module_donation_orders', function ($table): void {
            $table->dropColumn(['bonus_percent', 'bonus_coins']);
        });
        $this->openCredits();
        $this->notify($this->signed($order))->assertOk();
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseHas('wallets', ['user_id' => $player->id, 'balance' => 12]);
        $this->assertDatabaseCount('wallet_entries', 1);

        Schema::table('module_donation_orders', function ($table): void {
            $table->unsignedTinyInteger('bonus_percent')->default(0);
        });
        $snapshot = require base_path('modules/donations/database/migrations/2026_12_08_160000_add_donation_order_bonus_snapshot.php');
        $snapshot->up();

        $this->assertDatabaseHas('module_donation_orders', ['id' => $order->id, 'bonus_percent' => 0, 'bonus_coins' => 0]);
    }

    public function test_qa_trigger_cleanup_preserves_promised_bonuses(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger cleanup fixture.');
        }
        [, $order] = $this->prepared(bonusPercent: 50);
        $trigger = DB::table('sqlite_master')->where('type', 'trigger')
            ->where('name', 'donation_bonus_settlement_amount');
        $this->assertFalse($trigger->exists());
        DB::unprepared("CREATE TRIGGER donation_bonus_settlement_amount BEFORE INSERT ON module_donation_payment_settlements BEGIN SELECT RAISE(ABORT, 'QA fixture'); END");
        $this->assertTrue($trigger->exists());
        $cleanup = require base_path('modules/donations/database/migrations/2026_12_08_180000_remove_donation_bonus_settlement_trigger.php');
        $cleanup->up();
        $cleanup->up();
        $cleanup->down();
        $this->assertFalse($trigger->exists());
        $this->assertSame(6, $order->fresh()->bonusSnapshot()['bonus_coins']);
    }

    public function test_bonus_settlement_rejects_an_incomplete_wallet_credit(): void
    {
        [$player, $order] = $this->prepared(bonusPercent: 50);
        $this->openCredits();
        $wallet = app(CoreWalletGateway::class);
        $this->mock(WalletGateway::class)->shouldReceive('creditFromModule')->once()
            ->andReturnUsing(fn (WalletSource $source, User $user, int $amount, string $key, string $reference) => $wallet
                ->creditFromModule($source, $user, $order->coins, $key, $reference));

        $this->notify($this->signed($order))->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertSame('draft', $order->fresh()->status);

        $this->app->instance(WalletGateway::class, $wallet);
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseHas('wallets', ['user_id' => $player->id, 'balance' => 18]);
    }

    public function test_invalid_snapshot_cannot_be_paid_or_credited(): void
    {
        [$player, $order] = $this->prepared(bonusPercent: 50);
        DB::table('module_donation_orders')->where('id', $order->id)->update(['bonus_coins' => 999]);
        try {
            app(DonationPaymentPreparations::class)->prepare($player, $order->order_uuid, 'yoomoney');
            $this->fail('Invalid promised bonus must prevent a payable preparation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Invalid donation order bonus snapshot.', $exception->getMessage());
        }
        $this->openCredits();
        $this->notify($this->signed($order))->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertSame('draft', $order->fresh()->status);
    }

    public function test_fake_signature_duplicate_keys_query_string_and_browser_checkout_are_rejected(): void
    {
        [, $order] = $this->prepared();
        $this->openCredits();
        $body = $this->signed($order);
        $this->notify(str_replace('120.00', '1.00', $body))->assertStatus(400);
        $this->notify($body.'&amount=120.00')->assertStatus(400);
        $this->post('/payments/yoomoney/notify?amount=120.00', ['sign' => 'invalid'])->assertStatus(400);
        $this->get('/payments/yoomoney/notify')->assertStatus(405);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_verified_pending_transfer_prevents_cancellation_after_webhook(): void
    {
        [$player, $order] = $this->prepared();
        config()->set('donation-payments.callbacks_enabled', true);
        $this->notify($this->signed($order))->assertOk();
        $this->expectException(\LogicException::class);
        app(DonationOrders::class)->cancelDraft($player, $order->order_uuid);
    }

    public function test_cancelled_prepared_order_with_late_genuine_payment_is_credited_once(): void
    {
        [$player, $order] = $this->prepared();
        app(DonationOrders::class)->cancelDraft($player, $order->order_uuid);
        $this->openCredits();
        $body = $this->signed($order);
        $this->notify($body)->assertOk();
        $this->notify($body)->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_payment_id' => '44012345', 'status' => 'credited',
            'payer_amount_minor' => 12000, 'received_amount_minor' => 11760,
        ]);
        $this->assertDatabaseHas('module_donation_order_events', [
            'order_id' => $order->id, 'from_status' => 'cancelled', 'to_status' => 'credited',
        ]);
        $this->assertSame('credited', $order->fresh()->status);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
    }

    public function test_expired_prepared_order_with_delayed_signed_payment_is_credited(): void
    {
        [$player, $order] = $this->prepared();
        $this->travel(61)->minutes();
        $this->assertSame('expired', app(DonationOrders::class)->cancelDraft($player, $order->order_uuid)->status);
        $this->openCredits();
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseHas('module_donation_order_events', [
            'order_id' => $order->id, 'from_status' => 'expired', 'to_status' => 'credited',
        ]);
        $this->assertSame('credited', $order->fresh()->status);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_switching_provider_mode_and_disabling_new_sales_does_not_lose_signed_old_payment(): void
    {
        [, $order] = $this->prepared();
        $owner = Admin::query()->where('role', AdminRole::Owner->value)->firstOrFail();
        app(DonationProviderSettings::class)->save($owner, 'yoomoney', false, 'test', ['RUB']);
        app(DonationSettings::class)->updateVisibility(false, $owner);
        $this->openCredits();
        $this->notify($this->signed($order))->assertOk();
        $this->assertSame('credited', $order->fresh()->status);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_review_receipt_is_shown_as_problem_not_processing(): void
    {
        [, $order] = $this->prepared();
        $this->openCredits();
        $this->notify($this->signed($order, '55111', ['withdraw_amount' => '119.99']))->assertOk();
        $this->assertSame('payment_review', $order->fresh()->displayStatus());
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_db_and_wallet_failures_must_not_acknowledge_a_payment(): void
    {
        [, $order] = $this->prepared(bonusPercent: 50);
        $this->openCredits();
        $gateway = $this->mock(WalletGateway::class);
        $gateway->shouldReceive('creditFromModule')->once()->andThrow(new RuntimeException('wallet refused'));
        $this->notify($this->signed($order))->assertStatus(503);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
        $this->assertSame('draft', $order->fresh()->status);
    }

    public function test_reused_provider_id_with_changed_signed_amount_is_not_reassigned(): void
    {
        [, $order] = $this->prepared();
        $this->openCredits();
        $this->notify($this->signed($order, '99888', ['withdraw_amount' => '119.99']))->assertOk();
        $this->notify($this->signed($order, '99888'))->assertStatus(400);
        $this->assertDatabaseCount('module_donation_payment_receipts', 1);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_audit_failure_rolls_back_signed_receipt_without_acknowledging(): void
    {
        [, $order] = $this->prepared();
        $this->openCredits();
        $audit = $this->mock(AuditLogger::class);
        $audit->shouldReceive('system')->once()->andReturn(null);
        $this->notify($this->signed($order))->assertStatus(503);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertSame('draft', $order->fresh()->status);
    }

    public function test_verified_pending_receipt_can_be_reverified_and_settled_later(): void
    {
        [, $order] = $this->prepared();
        config()->set('donation-payments.callbacks_enabled', true);
        $this->notify($this->signed($order))->assertOk();
        $this->openCredits();
        $this->assertSame(1, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertSame('credited', $order->fresh()->status);
    }

    public function test_previously_verified_pending_receipt_survives_expired_hmac_rotation_grace(): void
    {
        [, $order] = $this->prepared();
        config()->set('donation-payments.callbacks_enabled', true);
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'pending']);
        $owner = Admin::query()->where('role', AdminRole::Owner->value)->firstOrFail();
        app(DonationProviderSettings::class)->save($owner, 'yoomoney', true, 'live', ['RUB'], [
            'notification_secret' => 'rotated-private-secret',
        ]);
        $this->travel(25)->hours();
        $this->openCredits();
        // Provider no longer accepts the old HMAC, but the initial accepted
        // callback is bound to a receipt by authenticated encrypted evidence.
        $this->notify($this->signed($order))->assertStatus(400);
        $this->assertSame(1, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertSame('credited', $order->fresh()->status);
    }

    public function test_tampered_or_swapped_stored_pending_evidence_never_credits(): void
    {
        [$player, $first] = $this->prepared();
        $second = app(DonationOrders::class)->createDraft($player, 'RUB', 12, (string) Str::uuid());
        app(DonationPaymentPreparations::class)->prepare($player, $second->order_uuid, 'yoomoney');
        config()->set('donation-payments.callbacks_enabled', true);
        $this->notify($this->signed($first, '11111'))->assertOk();
        $this->notify($this->signed($second, '22222'))->assertOk();
        $rows = DB::table('module_donation_payment_receipts')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        DB::table('module_donation_payment_receipts')->where('id', $rows[0]->id)
            ->update(['encrypted_notification' => $rows[1]->encrypted_notification]);
        DB::table('module_donation_payment_receipts')->where('id', $rows[1]->id)
            ->update(['encrypted_notification' => 'modified ciphertext']);
        $this->openCredits();
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertSame('draft', $first->fresh()->status);
        $this->assertSame('draft', $second->fresh()->status);
    }

    public function test_legacy_encrypted_raw_callback_receipt_can_still_be_retried(): void
    {
        [, $order] = $this->prepared();
        config()->set('donation-payments.callbacks_enabled', true);
        $signed = $this->signed($order);
        $this->notify($signed)->assertOk();
        // Pre-0.50.6 receipts contain a raw signed form body, not an envelope.
        DB::table('module_donation_payment_receipts')->update([
            'encrypted_notification' => Crypt::encryptString($signed),
        ]);
        $this->openCredits();
        $this->assertSame(1, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertSame('credited', $order->fresh()->status);
    }

    public function test_read_only_recovery_only_records_review_candidates_and_never_changes_wallet(): void
    {
        [, $order] = $this->prepared();
        Http::fake(['https://yoomoney.ru/api/operation-history' => Http::response([
            'operations' => [[
                'operation_id' => '900111', 'status' => 'success', 'direction' => 'in',
                'label' => 'kaevcms-'.$order->order_uuid,
            ]],
        ], 200)]);
        $probe = app(DonationYooMoneyReconciliation::class);
        $this->assertSame(['scanned' => 1, 'candidates' => 1, 'errors' => 0], $probe->scan());
        $this->assertSame(['scanned' => 1, 'candidates' => 0, 'errors' => 0], $probe->scan());
        $this->assertDatabaseCount('module_donation_recovery_candidates', 1);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_rotated_yoomoney_signing_key_accepts_old_live_preparation_but_not_new_one(): void
    {
        [$player, $oldOrder] = $this->prepared();
        $oldBody = $this->signed($oldOrder);
        $owner = Admin::query()->where('role', AdminRole::Owner->value)->firstOrFail();
        $settings = app(DonationProviderSettings::class);
        $settings->save($owner, 'yoomoney', true, 'live', ['RUB'], [
            'notification_secret' => 'rotated-private-secret',
        ]);
        $this->assertSame('rotated-private-secret', $settings->credentialsForDriver('yoomoney')['notification_secret']);
        $this->assertArrayNotHasKey('_yoomoney_retired_hmac_keys', $settings->credentialsForDriver('yoomoney'));
        $raw = (string) DB::table('module_donation_provider_settings')->where('provider_code', 'yoomoney')
            ->value('credentials_ciphertext');
        $this->assertStringNotContainsString('private-secret', $raw);
        $this->assertStringNotContainsString('rotated-private-secret', $raw);

        $newOrder = app(DonationOrders::class)->createDraft($player, 'RUB', 12, (string) Str::uuid());
        app(DonationPaymentPreparations::class)->prepare($player, $newOrder->order_uuid, 'yoomoney');
        $this->openCredits();
        $this->notify($oldBody)->assertOk();
        $this->assertSame('credited', $oldOrder->fresh()->status);
        $this->notify($this->signed($newOrder, '44012346'))->assertStatus(400);
        $this->assertSame('draft', $newOrder->fresh()->status);
        $this->notify($this->signed($newOrder, '44012346', [], 'rotated-private-secret'))->assertOk();
        $this->assertSame('credited', $newOrder->fresh()->status);
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    public function test_expired_key_rotation_grace_rejects_old_signatures_without_credit(): void
    {
        [, $order] = $this->prepared();
        $owner = Admin::query()->where('role', AdminRole::Owner->value)->firstOrFail();
        app(DonationProviderSettings::class)->save($owner, 'yoomoney', true, 'live', ['RUB'], [
            'notification_secret' => 'rotated-private-secret',
        ]);
        $this->travel(25)->hours();
        $this->openCredits();
        $this->notify($this->signed($order))->assertStatus(400);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_key_rotation_remains_safe_when_provider_is_disabled_after_preparation(): void
    {
        [, $order] = $this->prepared();
        $owner = Admin::query()->where('role', AdminRole::Owner->value)->firstOrFail();
        app(DonationProviderSettings::class)->save($owner, 'yoomoney', false, 'test', ['RUB'], [
            'notification_secret' => 'rotated-private-secret',
        ]);
        $this->openCredits();
        $this->notify($this->signed($order))->assertOk();
        $this->assertSame('credited', $order->fresh()->status);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_recovery_scan_prioritizes_recent_uncredited_preparations(): void
    {
        [$player, $older] = $this->prepared();
        $newer = app(DonationOrders::class)->createDraft($player, 'RUB', 12, (string) Str::uuid());
        app(DonationPaymentPreparations::class)->prepare($player, $newer->order_uuid, 'yoomoney');
        Http::fake(['https://yoomoney.ru/api/operation-history' => Http::response([
            'operations' => [[
                'operation_id' => '900112', 'status' => 'success', 'direction' => 'in',
                'label' => 'kaevcms-'.$newer->order_uuid,
            ]],
        ], 200)]);
        $this->assertSame(['scanned' => 1, 'candidates' => 1, 'errors' => 0],
            app(DonationYooMoneyReconciliation::class)->scan(1));
        $this->assertDatabaseHas('module_donation_recovery_candidates', [
            'provider_operation_id' => '900112',
        ]);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_core_callback_remains_registered_when_module_is_disabled(): void
    {
        [, $order] = $this->prepared();
        config()->set('donation-payments.callbacks_enabled', true);
        app(ModuleManager::class)->disable('donations');
        $this->notify($this->signed($order))->assertOk();
        $this->assertDatabaseCount('module_donation_payment_receipts', 1);
        $this->assertDatabaseCount('wallet_entries', 0);
    }
}
