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
use Illuminate\Support\Str;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Data\PaymentIntent;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Services\AntilopayInvoiceApi;
use KaevCMS\Modules\Donations\Services\AntilopayInvoiceOperations;
use KaevCMS\Modules\Donations\Services\AntilopayKeys;
use KaevCMS\Modules\Donations\Services\DonationOrders;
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
    private function status(string $status = 'PENDING'): array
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

            return Http::response($this->status('SUCCESS'));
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
        Http::fake([self::API.'check' => Http::response(array_replace($this->status(), [$field => $value]))]);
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

    /** Synthetic committed preparation: A2 does not expose a player checkout. */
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
        Http::fake([self::API.'check' => Http::response($this->status())]);
        $operations = app(AntilopayInvoiceOperations::class);
        $result = $operations->reconcile($preparation, $this->intent, $this->credentials);
        $this->assertSame('created', $result['localStatus']);
        $this->assertDatabaseHas(self::TABLE, ['preparation_id' => $preparation->id,
            'payment_id' => self::ID, 'status' => 'created', 'remote_amount_minor' => 1050]);
        $operations->assertOpenable($preparation, 'ProjectFixture');
        // A2 is not a routable checkout yet, even if a fixture has recovered evidence.
        try {
            $operations->create($preparation, $this->intent, $this->credentials);
            $this->fail('Incomplete provider opened checkout.');
        } catch (LogicException) {
            Http::assertSentCount(1);
        }
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseCount('wallet_entries', 0);
    }

    public function test_known_id_survives_failed_reconciliation(): void
    {
        $preparation = $this->attempt('created_unverified', self::ID);
        Http::fake([self::API.'check' => Http::sequence()->push('unavailable', 503)->push($this->status())]);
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
            ->push(array_replace($this->status('SUCCESS'), ['refunds' => [$refund]]))
            ->push($this->status('SUCCESS'))]);
        $operations = app(AntilopayInvoiceOperations::class);
        $this->assertSame('refund_notified', $operations->reconcile($preparation, $this->intent, $this->credentials)['localStatus']);
        $this->assertSame('refund_notified', $operations->reconcile($preparation, $this->intent, $this->credentials)['localStatus']);
        $this->assertDatabaseCount('wallet_entries', 0);
    }
}
