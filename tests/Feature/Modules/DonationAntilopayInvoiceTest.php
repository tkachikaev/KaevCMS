<?php

namespace Tests\Feature\Modules;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\AntilopayInvoiceApi;
use KaevCMS\Modules\Donations\Services\AntilopayInvoiceOperations;
use KaevCMS\Modules\Donations\Services\AntilopayKeys;
use KaevCMS\Modules\Donations\Services\DonationBonusSettings;
use KaevCMS\Modules\Donations\Services\DonationLiveActivation;
use KaevCMS\Modules\Donations\Services\DonationOrders;
use KaevCMS\Modules\Donations\Services\DonationPaymentCheckout;
use KaevCMS\Modules\Donations\Services\DonationPaymentPreparations;
use KaevCMS\Modules\Donations\Services\DonationPaymentSettlements;
use KaevCMS\Modules\Donations\Services\DonationProviderSettings;
use KaevCMS\Modules\Donations\Services\DonationRates;
use KaevCMS\Modules\Donations\Services\DonationSettings;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDonationIntegrationDatabase;
use Tests\TestCase;

final class DonationAntilopayInvoiceTest extends TestCase
{
    use RefreshDonationIntegrationDatabase;

    private const API = 'https://lk.antilopay.com/api/v1/payment/';

    private const TABLE = 'module_donation_antilopay_attempts';

    private const ID = 'PaymentFixture123';

    private const URL = 'https://pay.antilopay.com/pay/PaymentFixture123';

    /** @var array<string,string> */
    private array $credentials;

    private PaymentIntent $intent;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertNotFalse($key);
        $private = '';
        $this->assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $this->publicKey = $details['key'];
        $this->credentials = ['project_id' => 'ProjectFixture', 'secret_id' => 'SecretFixture',
            'secret_key' => $private, 'callback_key' => $this->publicKey];
        $this->intent = new PaymentIntent((string) Str::uuid(), 1, 'RUB', 1028, 2,
            'https://cms.test/payments/antilopay/notify', 'https://cms.test/orders');
        Http::preventStrayRequests();
    }

    /** @return array<string,mixed> */
    private function paymentStatusData(string $status = 'PENDING'): array
    {
        return ['payment_id' => self::ID, 'order_id' => $this->intent->orderUuid,
            'payment_url' => self::URL, 'project_identificator' => 'ProjectFixture',
            'merchant_extra' => $this->intent->orderUuid, 'currency' => 'RUB',
            'original_amount' => 10.28, 'amount' => 10.50, 'fee' => 0.22, 'status' => $status];
    }

    public function test_create_and_lookup_sign_the_exact_bytes_without_float_price_conversion(): void
    {
        Http::fake(function (Request $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertTrue($request->hasHeader('X-Apay-Secret-Id', 'SecretFixture'));
            $this->assertTrue($request->hasHeader('X-Apay-Sign-Version', '1'));
            $this->assertTrue(AntilopayKeys::verify($request->body(), $request->header('X-Apay-Sign')[0], $this->publicKey));
            $data = json_decode($request->body(), true);
            $this->assertSame('ProjectFixture', $data['project_identificator']);
            $this->assertSame($this->intent->orderUuid, $data['order_id']);
            if ($request->url() === self::API.'create') {
                $this->assertStringContainsString('"amount":10.28,', $request->body());
                $this->assertSame(['email' => 'player@example.test'], $data['customer']);
                $this->assertSame('RUB', $data['currency']);
                $this->assertSame($this->intent->returnUrl, $data['success_url']);
                $this->assertSame($this->intent->returnUrl, $data['fail_url']);

                return Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]);
            }
            $this->assertSame(self::API.'check', $request->url());
            $this->assertSame(['project_identificator', 'order_id'], array_keys($data));

            return Http::response($this->paymentStatusData('SUCCESS'));
        });
        $api = app(AntilopayInvoiceApi::class);
        $this->assertSame(['id' => self::ID, 'url' => self::URL], $api->createInvoice($this->intent, $this->credentials, 'player@example.test'));
        $status = $api->lookup($this->intent, $this->credentials, self::ID);
        $this->assertSame(1028, $status['originalMinor']);
        $this->assertSame(1050, $status['amountMinor']);
        $this->assertSame(22, $status['feeMinor']);
        $this->assertSame('SUCCESS', $status['status']);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    /** @return array<string,array{string,mixed}> */
    public static function mismatches(): array
    {
        return [
            'wrong payment' => ['payment_id', 'WrongPayment'],
            'wrong order' => ['order_id', 'WrongOrder'],
            'wrong project' => ['project_identificator', 'WrongProject'],
            'wrong marker' => ['merchant_extra', 'WrongOrder'],
            'wrong currency' => ['currency', 'USD'],
            'wrong original amount' => ['original_amount', '10.29'],
            'fractional kopeck' => ['original_amount', '10.28000001'],
            'unknown status' => ['status', 'UNKNOWN'],
        ];
    }

    #[DataProvider('mismatches')]
    public function test_lookup_rejects_mismatched_evidence(string $field, mixed $value): void
    {
        Http::fake([self::API.'check' => Http::response(array_replace($this->paymentStatusData(), [$field => $value]))]);
        $this->expectException(RuntimeException::class);
        app(AntilopayInvoiceApi::class)->lookup($this->intent, $this->credentials, self::ID);
    }

    public function test_unsafe_payment_link_does_not_discard_original_id(): void
    {
        Http::fake([self::API.'create' => Http::response(['payment_id' => self::ID,
            'payment_url' => 'https://antilopay.com.evil.example/pay'])]);
        $this->assertSame(['id' => self::ID, 'url' => null],
            app(AntilopayInvoiceApi::class)->createInvoice($this->intent, $this->credentials, 'player@example.test'));
        $this->assertFalse(AntilopayInvoiceApi::validCheckoutUrl('https://user@pay.antilopay.com/pay'));
        $this->assertFalse(AntilopayInvoiceApi::validCheckoutUrl('https://pay.antilopay.com:8443/pay'));
        $this->assertFalse(AntilopayInvoiceApi::validCheckoutUrl('http://pay.antilopay.com/pay'));
        $this->assertFalse(AntilopayInvoiceApi::validCheckoutUrl('https://evil.example/pay'));
        $this->assertTrue(AntilopayInvoiceApi::validCheckoutUrl(self::URL));
    }

    public function test_invalid_email_is_rejected_before_http(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            app(AntilopayInvoiceApi::class)->createInvoice($this->intent, $this->credentials, 'not-an-email');
        } finally {
            Http::assertNothingSent();
        }
    }

    /** Synthetic committed preparation for recovery edge cases. */
    private function attempt(string $state = 'create_unknown', ?string $paymentId = null): DonationPaymentPreparation
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        app(DonationProviderSettings::class)->save($owner, 'antilopay', false, 'live', ['RUB'], $this->credentials);
        $user = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($user, 'RUB', 1, (string) Str::uuid());
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2,
            'https://cms.test/payments/antilopay/notify', 'https://cms.test/orders');
        $preparation = new DonationPaymentPreparation;
        $preparation->forceFill(['order_id' => $order->id, 'provider_code' => 'antilopay',
            'mode' => 'live', 'checkout_method' => 'GET', 'provider_label' => $order->order_uuid,
            'payer_amount_minor' => $order->total_minor, 'currency_code' => 'RUB'])->save();
        DB::table(self::TABLE)->insert([
            'preparation_id' => $preparation->id, 'order_uuid' => $order->order_uuid,
            'project_id' => 'ProjectFixture', 'amount_minor' => 1028, 'currency_code' => 'RUB',
            'status' => $state, 'payment_id' => $paymentId, 'checkout_until' => $order->expires_at,
            'created_at' => now()->subMinutes(3), 'updated_at' => now(),
        ]);

        return $preparation;
    }

    public function test_unknown_creation_is_recovered_by_order_without_recreating(): void
    {
        $preparation = $this->attempt();
        Http::fake([self::API.'check' => Http::response($this->paymentStatusData())]);
        $operations = app(AntilopayInvoiceOperations::class);
        $result = $operations->reconcile($preparation, $this->intent, $this->credentials);
        $this->assertSame('created', $result['localStatus']);
        $this->assertDatabaseHas(self::TABLE, ['preparation_id' => $preparation->id,
            'payment_id' => self::ID, 'status' => 'created', 'remote_amount_minor' => 1050]);
        $operations->assertOpenable($preparation, 'ProjectFixture');
        // The provider is disabled in this fixture; reconciliation must not reopen new checkout.
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Disabled provider opened checkout.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_known_id_survives_failed_reconciliation(): void
    {
        $preparation = $this->attempt('created_unverified', self::ID);
        Http::fake([self::API.'check' => Http::sequence()->push('unavailable', 503)->push($this->paymentStatusData())]);
        $operations = app(AntilopayInvoiceOperations::class);
        try {
            $operations->reconcile($preparation, $this->intent, $this->credentials);
            $this->fail('Unverified response accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas(self::TABLE, ['payment_id' => self::ID, 'status' => 'created_unverified']);
        }
        $this->assertSame('created', $operations->reconcile($preparation, $this->intent, $this->credentials)['localStatus']);
        Http::assertSentCount(2);
    }

    public function test_confirmed_reversal_remains_reviewable_on_later_incomplete_response(): void
    {
        $preparation = $this->attempt('created', self::ID);
        $refund = ['refund_id' => 'RefundFixture', 'order_id' => 'RefundOrder', 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([self::API.'check' => Http::sequence()
            ->push(array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$refund]]))
            ->push($this->paymentStatusData('SUCCESS'))]);
        $operations = app(AntilopayInvoiceOperations::class);
        $this->assertSame('refund_notified', $operations->reconcile($preparation, $this->intent, $this->credentials)['localStatus']);
        $this->assertSame('refund_notified', $operations->reconcile($preparation, $this->intent, $this->credentials)['localStatus']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    private function prepareInvoice(bool $bonus = false): DonationPaymentPreparation
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationSettings::class)->updateVisibility(true, $owner);
        app(DonationRates::class)->saveRate('RUB', '10.28', true, $owner);
        $settings = app(DonationProviderSettings::class);
        $settings->save($owner, 'antilopay', true, 'live', ['RUB'], $this->credentials);
        config([
            'donation-payments.checkout_enabled' => true,
            'donation-payments.callbacks_enabled' => true,
            'donation-payments.credits_enabled' => true,
            'donation-payments.bonus_quotes_enabled' => true,
            'wallet.enabled_sources.donations' => true,
        ]);
        app(DonationLiveActivation::class)->update($owner, 'live', null);
        if ($bonus) {
            $bonuses = app(DonationBonusSettings::class);
            $bonuses->save(true, [['currency' => 'RUB', 'threshold' => '10.28', 'percent' => '100']],
                $bonuses->read()['snapshot'], $owner);
        }
        URL::forceRootUrl('https://cms.test');
        URL::forceScheme('https');
        $user = User::factory()->create();
        $order = app(DonationOrders::class)->createDraft($user, 'RUB', 1, (string) Str::uuid());
        $this->intent = new PaymentIntent($order->order_uuid, 1, 'RUB', 1028, 2,
            'https://cms.test/payments/antilopay/notify', route('modules.donations.orders.show', ['orderUuid' => $order->order_uuid]));

        return app(DonationPaymentPreparations::class)->prepare($user, $order->order_uuid, 'antilopay');
    }

    /** @param array<string,mixed> $changes */
    private function notify(array $changes = [], bool $validSignature = true): TestResponse
    {
        $body = json_encode(array_replace($this->paymentStatusData('SUCCESS'), ['type' => 'payment'], $changes), JSON_THROW_ON_ERROR);
        $signature = AntilopayKeys::sign($body, $this->credentials['secret_key']);

        return $this->call('POST', '/payments/antilopay/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_APAY_CALLBACK' => $validSignature ? $signature : base64_encode('invalid')], $body);
    }

    public function test_normal_checkout_and_callback_credit_original_bonus_once_even_after_disable(): void
    {
        $preparation = $this->prepareInvoice(true);
        $order = $preparation->order;
        $user = User::query()->findOrFail($order->user_id);
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS'))->push($this->paymentStatusData('SUCCESS')),
        ]);
        $checkout = app(DonationPaymentCheckout::class);
        $this->assertTrue($checkout->available($user, $order));
        Http::assertNothingSent();
        $this->assertSame(self::URL, $checkout->build($user, $order)->redirectUrl);
        $this->assertSame(self::URL, $checkout->build($user, $order)->redirectUrl);
        Http::assertSentCount(2);
        $this->notify([], false)->assertStatus(400);
        $this->notify(['original_amount' => '10.29'])->assertStatus(400);
        Http::assertSentCount(2);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationProviderSettings::class)->save($owner, 'antilopay', false, 'live', ['RUB']);
        $bonuses = app(DonationBonusSettings::class);
        $bonuses->save(false, [], $bonuses->read()['snapshot'], $owner);
        $this->assertFalse($checkout->available($user, $order));
        $this->notify()->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas('wallet_entries', ['source_key' => 'donation:'.$order->order_uuid, 'amount' => 2]);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed', 'payment_id' => self::ID]);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'antilopay', 'status' => 'credited']);
        $this->assertDatabaseCount('module_donation_payment_settlements', 1);
    }

    public function test_success_requires_independent_api_confirmation_and_pending_replay_rechecks(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData())
                ->push($this->paymentStatusData('SUCCESS'))->push($this->paymentStatusData('SUCCESS')),
        ]);
        app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify()->assertStatus(503);
        $this->assertDatabaseCount('wallet_entries', 0);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'antilopay', 'status' => 'pending']);
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(1, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed']);
    }

    public function test_unknown_creation_is_not_repeated_and_callback_recovers_original_order(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'check' => Http::response($this->paymentStatusData('SUCCESS')),
        ]);
        $ops = app(AntilopayInvoiceOperations::class);
        try {
            $ops->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unknown payment opened.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas(self::TABLE, ['payment_id' => null, 'status' => 'create_unknown']);
        }
        try {
            $ops->create($preparation, $this->intent, $this->credentials);
            $this->fail('Uncertain payment recreated.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->notify()->assertOk();
        Http::assertSentCount(2);
        $this->assertDatabaseHas(self::TABLE, ['payment_id' => self::ID, 'status' => 'confirmed']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_confirmed_refund_prevents_pending_credit(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['refund_id' => 'RefundFixture', 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS'))
                ->push(array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$refund]])),
        ]);
        app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        config(['donation-payments.credits_enabled' => true]);
        $this->assertSame(0, app(DonationPaymentSettlements::class)->retryPending());
        $this->assertDatabaseHas(self::TABLE, ['status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['provider_code' => 'antilopay', 'status' => 'review']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_admin_recovers_unknown_creation_by_order_without_recreating(): void
    {
        $preparation = $this->prepareInvoice();
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'check' => Http::response($this->paymentStatusData('SUCCESS')),
        ]);
        $operations = app(AntilopayInvoiceOperations::class);
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unknown payment opened.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas(self::TABLE, ['status' => 'create_unknown', 'payment_id' => null]);
        }
        $url = '/admin/extensions/donations/orders/'.$this->intent->orderUuid.'/antilopay-recovery';
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post($url)->assertForbidden();
        Http::assertSentCount(1);
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin')->post($url)->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed', 'payment_id' => self::ID]);
        $this->assertDatabaseCount('wallet_entries', 1);
        Http::assertSentCount(2);
    }

    /** @param array<string,mixed> $data */
    private function refundNotify(array $data, bool $valid = true): TestResponse
    {
        $body = json_encode(['type' => 'refund', ...$data], JSON_THROW_ON_ERROR);
        $signature = AntilopayKeys::sign($body, $this->credentials['secret_key']);

        return $this->call('POST', '/payments/antilopay/notify', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_APAY_CALLBACK' => $valid ? $signature : base64_encode('invalid')], $body);
    }

    public function test_failed_refund_releases_only_verified_hold_and_credits_once(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['refund_id' => 'RefundFixture', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'FAIL'];
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS'))
                ->push('unavailable', 503)->push(array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$refund]]))
                ->push($this->paymentStatusData('SUCCESS')),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::response($refund),
        ]);
        app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        config(['donation-payments.credits_enabled' => false]);
        $this->notify()->assertOk();
        $this->refundNotify($refund, false)->assertStatus(400);
        $this->refundNotify($refund)->assertStatus(503);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'reversal_pending']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'pending']);
        $this->assertDatabaseCount('wallet_entries', 0);
        config(['donation-payments.credits_enabled' => true]);
        $this->refundNotify($refund)->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_signed_refund_is_verified_by_payment_and_refund_api_without_debit(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['refund_id' => 'RefundFixture', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS'))
                ->push(array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$refund]]))
                ->push($this->paymentStatusData('SUCCESS')),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::response($refund),
        ]);
        app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify()->assertOk();
        $this->refundNotify($refund)->assertOk();
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_payment_receipts', ['status' => 'credited']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_admin_test_isolated_and_recovery_does_not_create_twice(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationProviderSettings::class)->save($owner, 'antilopay', false, 'live', ['RUB'], $this->credentials);
        config(['donation-payments.callbacks_enabled' => true]);
        URL::forceRootUrl('https://cms.test');
        URL::forceScheme('https');
        $key = (string) Str::uuid();
        $reference = 'antilopay-test-'.$key;
        $this->intent = new PaymentIntent($reference, 0, 'RUB', 1028, 2, '', '');
        $path = '/admin/extensions/donations/providers/antilopay/test';
        $form = ['request_key' => $key, 'amount' => '10.28'];
        $table = 'module_donation_antilopay_admin_tests';
        $refund = ['refund_id' => 'RefundFixture', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS'))->push($this->paymentStatusData('SUCCESS'))
                ->push(array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$refund]])),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::response($refund),
        ]);
        $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
        $this->actingAs($auditor, 'admin')->post($path, $form)->assertForbidden();
        $this->actingAs($owner, 'admin')->post($path, $form)->assertSessionHasErrors('antilopay_test');
        $this->assertDatabaseHas($table, ['reference' => $reference, 'api_status' => 'create_unknown', 'payment_id' => null]);
        $this->post($path, $form)->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        $other = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $this->actingAs($other, 'admin')->post($path.'/'.$reference.'/refresh')->assertSessionHasErrors('antilopay_test');
        Http::assertSentCount(1);
        $this->actingAs($owner, 'admin')->post($path.'/'.$reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas($table, ['api_status' => 'created', 'payment_id' => self::ID, 'webhook_status' => null]);
        $this->post($path.'/'.$reference.'/refresh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas($table, ['api_status' => 'success', 'webhook_status' => null]);
        $this->notify([], false)->assertStatus(400);
        $this->notify()->assertOk();
        $this->assertDatabaseHas($table, ['api_status' => 'success', 'webhook_status' => 'success']);
        $this->refundNotify($refund)->assertOk();
        $this->assertDatabaseHas($table, ['api_status' => 'review', 'webhook_status' => 'success', 'refund_webhook_status' => 'review']);
        Http::assertSentCount(6);
        $this->assertDatabaseHas('module_donation_provider_settings', ['provider_code' => 'antilopay', 'enabled' => false]);
        foreach (['module_donation_orders', 'module_donation_payment_preparations', 'module_donation_payment_receipts',
            'module_donation_payment_settlements', 'wallet_entries'] as $isolated) {
            $this->assertDatabaseCount($isolated, 0);
        }
    }

    public function test_one_failed_refund_does_not_release_another_unresolved_refund(): void
    {
        $preparation = $this->prepareInvoice();
        $first = ['refund_id' => 'FirstRefund', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'FAIL'];
        $second = ['refund_id' => 'SecondRefund', 'payment_id' => self::ID, 'amount' => '2.00', 'status' => 'FAIL'];
        $firstPending = array_replace($first, ['status' => 'PENDING']);
        $secondPending = array_replace($second, ['status' => 'PENDING']);
        Http::fake(function (Request $request) use ($first, $second, $firstPending, $secondPending) {
            static $checks = 0;
            if ($request->url() === self::API.'create') {
                return Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]);
            }
            if ($request->url() === self::API.'check') {
                return Http::response(match ($checks++) {
                    0 => $this->paymentStatusData(),
                    1 => array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$firstPending, $secondPending]]),
                    2 => array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$first, $secondPending]]),
                    default => array_replace($this->paymentStatusData('SUCCESS'), ['refunds' => [$first, $second]]),
                });
            }
            $this->assertSame('https://lk.antilopay.com/api/v1/refund/check', $request->url());

            return Http::response($request['refund_id'] === $first['refund_id'] ? $first : $second);
        });
        app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify()->assertOk();
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->refundNotify($first)->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'reversal_pending']);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->refundNotify($second)->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'confirmed']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_admin_test_persists_claim_and_payment_id_before_independent_http(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationProviderSettings::class)->save($owner, 'antilopay', false, 'live', ['RUB'], $this->credentials);
        config(['donation-payments.callbacks_enabled' => true]);
        URL::forceRootUrl('https://cms.test');
        URL::forceScheme('https');
        $key = (string) Str::uuid();
        $reference = 'antilopay-test-'.$key;
        $this->intent = new PaymentIntent($reference, 0, 'RUB', 1028, 2, '', '');
        $table = 'module_donation_antilopay_admin_tests';
        Http::fake(function (Request $request) use ($table, $reference) {
            $this->assertSame(0, DB::transactionLevel());
            if ($request->url() === self::API.'create') {
                $this->assertDatabaseHas($table, ['reference' => $reference, 'api_status' => 'creating', 'payment_id' => null]);
                $this->assertSame($reference, $request['order_id']);
                $this->assertSame('https://cms.test', rtrim((string) $request['success_url'], '/'));

                return Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]);
            }
            $this->assertSame(self::API.'check', $request->url());
            $this->assertDatabaseHas($table, ['reference' => $reference, 'payment_id' => self::ID, 'api_status' => 'created_unverified']);

            return Http::response($this->paymentStatusData());
        });
        $path = '/admin/extensions/donations/providers/antilopay/test';
        $form = ['request_key' => $key, 'amount' => '10.28'];
        $this->post($path, $form)->assertSessionHasNoErrors();
        $this->post($path, $form)->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        $this->assertDatabaseHas($table, ['reference' => $reference, 'payment_id' => self::ID, 'api_status' => 'created', 'webhook_status' => null]);
        $this->assertDatabaseCount('module_donation_orders', 0);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_refund_received_before_payment_id_is_known_prevents_late_credit(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['refund_id' => 'EarlyRefund', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([
            self::API.'create' => Http::response('unavailable', 503),
            self::API.'check' => Http::response($this->paymentStatusData('SUCCESS')),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::response($refund),
        ]);
        try {
            app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
            $this->fail('Unknown Create outcome accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas(self::TABLE, ['status' => 'create_unknown', 'payment_id' => null]);
        }
        $this->refundNotify($refund, false)->assertStatus(400);
        $this->assertDatabaseCount('module_donation_antilopay_refund_inbox', 0);
        $this->refundNotify($refund)->assertStatus(503);
        $this->assertDatabaseHas('module_donation_antilopay_refund_inbox', ['refund_id' => 'EarlyRefund', 'state' => 'pending']);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['payment_id' => self::ID, 'status' => 'refund_notified']);
        $this->assertDatabaseHas('module_donation_antilopay_refund_inbox', ['state' => 'confirmed']);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->refundNotify($refund)->assertOk();
        $this->assertDatabaseCount('module_donation_antilopay_refund_inbox', 1);
    }

    public function test_signed_payment_refund_hint_holds_until_independent_api_confirmation(): void
    {
        $preparation = $this->prepareInvoice();
        $refund = ['refund_id' => 'HintRefund', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS'))->push($this->paymentStatusData('SUCCESS')),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::sequence()
                ->push(array_replace($refund, ['status' => 'WAIT_ANSWER']))->push($refund),
        ]);
        app(AntilopayInvoiceOperations::class)->create($preparation, $this->intent, $this->credentials);
        $this->notify(['refunds' => [$refund]])->assertStatus(503);
        $this->assertDatabaseHas(self::TABLE, ['status' => 'reversal_pending']);
        $this->assertDatabaseHas('module_donation_antilopay_refund_inbox', ['state' => 'pending']);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->notify()->assertOk();
        $this->assertDatabaseHas(self::TABLE, ['status' => 'refund_notified']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_same_project_api_key_recovery_requires_authenticated_probe_without_recreating(): void
    {
        $preparation = $this->attempt();
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        $settings = app(DonationProviderSettings::class);
        Http::fake([
            'https://lk.antilopay.com/api/v1/project/balance' => Http::sequence()->push('unavailable', 503)
                ->push(['project_identificator' => 'ProjectFixture', 'rub' => ['available' => 1, 'blocked' => 0, 'withdraw' => 0]]),
        ]);
        try {
            $settings->save($owner, 'antilopay', false, 'live', ['RUB'], ['secret_id' => 'ReplacementKey']);
            $this->fail('Unverified replacement accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame('SecretFixture', $settings->credentialsForDriver('antilopay')['secret_id']);
        }
        $settings->save($owner, 'antilopay', false, 'live', ['RUB'], ['secret_id' => 'ReplacementKey']);
        $this->assertSame('ReplacementKey', $settings->credentialsForDriver('antilopay')['secret_id']);
        $this->assertDatabaseHas(self::TABLE, ['preparation_id' => $preparation->id, 'status' => 'create_unknown']);
        try {
            $settings->save($owner, 'antilopay', false, 'live', ['RUB'], ['project_id' => 'AnotherProject']);
            $this->fail('Unresolved invoices moved to another project.');
        } catch (InvalidArgumentException) {
            $this->assertSame('ProjectFixture', $settings->credentialsForDriver('antilopay')['project_id']);
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_failed_test_refund_does_not_fake_payment_webhook_delivery(): void
    {
        $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($owner, 'admin');
        app(DonationProviderSettings::class)->save($owner, 'antilopay', false, 'live', ['RUB'], $this->credentials);
        config(['donation-payments.callbacks_enabled' => true]);
        URL::forceRootUrl('https://cms.test');
        URL::forceScheme('https');
        $key = (string) Str::uuid();
        $reference = 'antilopay-test-'.$key;
        $this->intent = new PaymentIntent($reference, 0, 'RUB', 1028, 2, '', '');
        $refund = ['refund_id' => 'FailedTestRefund', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'FAIL'];
        Http::fake([
            self::API.'create' => Http::response(['payment_id' => self::ID, 'payment_url' => self::URL]),
            self::API.'check' => Http::sequence()->push($this->paymentStatusData())->push($this->paymentStatusData('SUCCESS')),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::response($refund),
        ]);
        $path = '/admin/extensions/donations/providers/antilopay/test';
        $this->post($path, ['request_key' => $key, 'amount' => '10.28'])->assertSessionHasNoErrors();
        $this->refundNotify($refund)->assertOk();
        $this->assertDatabaseHas('module_donation_antilopay_admin_tests', [
            'api_status' => 'success', 'webhook_status' => null, 'refund_webhook_status' => 'fail',
        ]);
        $this->assertDatabaseCount('wallet_entries', 0);
        $this->assertDatabaseCount('module_donation_orders', 0);
    }

    public function test_known_refund_hold_is_confirmed_when_payment_list_is_missing(): void
    {
        $preparation = $this->attempt('reversal_pending', self::ID);
        DB::table(self::TABLE)->where('preparation_id', $preparation->id)
            ->update(['reversal_holds' => json_encode(['refund:KnownRefund'], JSON_THROW_ON_ERROR)]);
        $refund = ['refund_id' => 'KnownRefund', 'payment_id' => self::ID, 'amount' => '1.00', 'status' => 'COMPLETE'];
        Http::fake([
            self::API.'check' => Http::response($this->paymentStatusData('SUCCESS')),
            'https://lk.antilopay.com/api/v1/refund/check' => Http::response($refund),
        ]);
        $result = app(AntilopayInvoiceOperations::class)->reconcile($preparation, $this->intent, $this->credentials);
        $this->assertSame('refund_notified', $result['localStatus']);
        $this->assertDatabaseCount('wallet_entries', 0);
        Http::assertSentCount(2);
    }
}
