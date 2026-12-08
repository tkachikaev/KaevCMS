<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use Tests\Concerns\RefreshDonationDatabase;
use Tests\TestCase;

/** Live merchant API is always mocked. No real charge or external network. */
final class DonationFreeKassaLivePaymentTest extends TestCase
{
    use RefreshDonationDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        config()->set('donation-payments.checkout_enabled', true);
        config()->set('donation-payments.callbacks_enabled', true);
        config()->set('donation-payments.credits_enabled', true);
        config()->set('wallet.enabled_sources.donations', true);
    }

    private function prepared(bool $bonus = false): array
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'freekassa', true, 'live', ['RUB'], [
            'merchant_id' => '7012', 'secret_1' => 'checkout-provider-secret',
            'secret_2' => 'signed-callback-secret', 'api_key' => 'merchant-orders-api-key',
        ], ['198.51.100.19'], []);
        if ($bonus) {
            $settings = app(DonationBonusSettings::class);
            $settings->save(true, [['currency' => 'RUB', 'threshold' => '120', 'percent' => '50']], $settings->read()['snapshot'], $owner);
        }
        $player = User::factory()->create();
        DB::table('module_donation_live_settings')->where('id', 1)->update(['mode' => 'live', 'pilot_user_id' => null]);
        $order = app(DonationOrders::class)->createDraft($player, 'RUB', 12, (string) Str::uuid());
        $preparation = app(DonationPaymentPreparations::class)->prepare($player, $order->order_uuid, 'freekassa');
        $this->assertSame('live', $preparation->mode);

        return [$owner, $player, $order];
    }

    private function signedCallback(string $uuid, string $amount = '120.00', string $operation = '888999'): array
    {
        $raw = http_build_query([
            'MERCHANT_ID' => '7012', 'AMOUNT' => $amount, 'intid' => $operation,
            'MERCHANT_ORDER_ID' => $uuid, 'CUR_ID' => '4',
            'SIGN' => md5('7012:'.$amount.':signed-callback-secret:'.$uuid),
        ]);

        return [$raw, ['REMOTE_ADDR' => '198.51.100.19', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTPS' => 'on']];
    }

    private function fakePaid(string $uuid, string $operation = '888999', string $status = 'paid'): void
    {
        $api = ['type' => 'success', 'orders' => [[
            'merchant_order_id' => $uuid, 'fk_order_id' => (int) $operation,
            'amount' => 120.00, 'currency' => 'RUB', 'status' => $status === 'paid' ? 1 : 0,
        ]]];
        Http::fake(['https://api.fk.life/v1/orders' => Http::response($api, 200)]);
    }

    public function test_free_kassa_in_test_mode_is_never_offered_to_players(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'freekassa', true, 'test', ['RUB'], [
            'merchant_id' => '7012', 'secret_1' => 'checkout-provider-secret',
            'secret_2' => 'signed-callback-secret', 'api_key' => 'merchant-orders-api-key',
        ], ['198.51.100.19'], []);
        DB::table('module_donation_live_settings')->where('id', 1)->update(['mode' => 'live', 'pilot_user_id' => null]);

        $offered = array_column(app(DonationPaymentPreparations::class)->available('RUB'), 'code');

        $this->assertNotContains('freekassa', $offered);
    }

    public function test_live_checkout_is_get_and_never_exposes_api_secret(): void
    {
        [, $player, $order] = $this->prepared();
        $response = $this->actingAs($player)->get('/modules/donations/orders/'.$order->order_uuid.'/checkout')->assertOk();
        $response->assertDontSee('merchant-orders-api-key');
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $links = (new \DOMXPath($dom))->query('//a[@data-testid="donations-checkout-submit"]');
        $this->assertCount(1, $links);
        $url = $links->item(0)->getAttribute('href');
        $this->assertStringStartsWith('https://pay.fk.money/?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $fields);
        $this->assertSame('7012', $fields['m']);
        $this->assertSame('120.00', $fields['oa']);
        $this->assertSame('RUB', $fields['currency']);
        $this->assertSame($order->order_uuid, $fields['o']);
        $this->assertSame(md5('7012:120.00:checkout-provider-secret:RUB:'.$order->order_uuid), $fields['s']);
        $this->assertMatchesRegularExpression("/(?:^|;)\\s*form-action\\s+(?:[^;]*\\s)?https:\/\/pay\\.fk\\.money(?=\\s|;|$)/",
            $response->headers->get('Content-Security-Policy'));
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_paid_api_proof_credits_once_and_duplicate_callback_is_safe_after_disabling_provider(): void
    {
        [$owner, , $order] = $this->prepared();
        $this->fakePaid($order->order_uuid);
        [$body, $server] = $this->signedCallback($order->order_uuid);
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)->assertOk()->assertSeeText('YES');
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)->assertOk()->assertSeeText('YES');
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
        app(DonationProviderSettings::class)->save($owner, 'freekassa', false, 'live', ['RUB']);
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)->assertOk()->assertSeeText('YES');
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_unpaid_api_response_is_never_credited_or_acknowledged(): void
    {
        [, , $order] = $this->prepared();
        $this->fakePaid($order->order_uuid, status: 'unpaid');
        [$body, $server] = $this->signedCallback($order->order_uuid);
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
    }

    public function test_api_order_id_can_differ_from_callback_intid_and_still_credits_once(): void
    {
        [, , $order] = $this->prepared();
        $this->fakePaid($order->order_uuid, operation: '555777');
        [$body, $server] = $this->signedCallback($order->order_uuid, operation: '888999');
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)
            ->assertOk()->assertSeeText('YES');
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_code' => 'freekassa', 'provider_payment_id' => '555777', 'status' => 'credited',
        ]);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_admin_can_reconcile_lost_callback_using_merchant_api_and_cannot_credit_twice(): void
    {
        [$owner, $player, $order] = $this->prepared(bonus: true);
        $settings = app(DonationBonusSettings::class);
        $settings->save(false, [], $settings->read()['snapshot'], $owner);
        $this->fakePaid($order->order_uuid, operation: '555777');
        $url = '/admin/extensions/donations/orders/'.$order->order_uuid.'/freekassa-recovery';
        $this->actingAs($owner, 'admin')->post($url)->assertRedirect();
        $this->assertDatabaseHas('module_donation_payment_receipts', [
            'provider_code' => 'freekassa', 'provider_payment_id' => '555777', 'status' => 'credited',
        ]);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallets', ['user_id' => $player->id, 'balance' => 18]);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$order->order_uuid, 'amount' => 18]);
        // Late signed notifications use the same API canonical ID; the previous
        // reconciliation cannot be exploited for a second coin credit.
        [$body, $server] = $this->signedCallback($order->order_uuid, operation: '888999');
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)
            ->assertOk()->assertSeeText('YES');
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
    }

    public function test_api_recovery_after_disabling_new_free_kassa_payments_still_works(): void
    {
        [$owner, , $order] = $this->prepared();
        app(DonationProviderSettings::class)->save($owner, 'freekassa', false, 'live', ['RUB']);
        $this->fakePaid($order->order_uuid, operation: '555777');
        $url = '/admin/extensions/donations/orders/'.$order->order_uuid.'/freekassa-recovery';
        $this->actingAs($owner, 'admin')->post($url)->assertRedirect();
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
    }

    public function test_api_recovery_is_not_available_to_editor_or_auditor(): void
    {
        [, , $order] = $this->prepared();
        $url = '/admin/extensions/donations/orders/'.$order->order_uuid.'/freekassa-recovery';
        foreach ([AdminRole::Editor, AdminRole::Auditor] as $role) {
            $admin = Admin::factory()->create(['role' => $role]);
            $this->actingAs($admin, 'admin')->post($url)->assertForbidden();
        }
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_recovery_of_an_unpaid_order_fails_closed_without_wallet_credit(): void
    {
        [$owner, , $order] = $this->prepared();
        $this->fakePaid($order->order_uuid, status: 'unpaid');
        $url = '/admin/extensions/donations/orders/'.$order->order_uuid.'/freekassa-recovery';
        $this->actingAs($owner, 'admin')->post($url)->assertSessionHasErrors('freekassa_recovery');
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
    }

    public function test_old_free_kassa_secret_only_verifies_pre_rotation_preparations(): void
    {
        [$owner, , $order] = $this->prepared();
        app(DonationProviderSettings::class)->save($owner, 'freekassa', true, 'live', ['RUB'], [
            'secret_2' => 'rotated-callback-secret',
        ]);
        $this->fakePaid($order->order_uuid);
        [$body, $server] = $this->signedCallback($order->order_uuid);
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, $body)
            ->assertOk()->assertSeeText('YES');
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_invalid_or_missing_api_key_prevents_live_mode(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->expectException(\InvalidArgumentException::class);
        app(DonationProviderSettings::class)->save($owner, 'freekassa', true, 'live', ['RUB'], [
            'merchant_id' => '7012', 'secret_1' => 'checkout-provider-secret',
            'secret_2' => 'signed-callback-secret',
        ]);
    }

    public function test_zero_operation_id_cannot_confirm_a_real_player_order(): void
    {
        [, , $order] = $this->prepared();
        Http::preventStrayRequests();
        [$body, $server] = $this->signedCallback($order->order_uuid);
        parse_str($body, $fields);
        $fields['intid'] = '0';
        $this->call('POST', '/payments/freekassa/notify', [], [], [], $server, http_build_query($fields))->assertStatus(400);
        Http::assertNothingSent();
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_payment_receipts', 0);
        $this->assertDatabaseCount('module_donation_payment_settlements', 0);
    }
}
