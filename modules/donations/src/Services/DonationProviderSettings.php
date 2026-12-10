<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Contracts\PaymentProvider;
use KaevCMS\Modules\Donations\Models\DonationCurrencyRate;
use KaevCMS\Modules\Donations\Models\DonationPaymentPreparation;
use KaevCMS\Modules\Donations\Models\DonationProviderSetting;
use KaevCMS\Modules\Donations\Models\DonationSetting;
use KaevCMS\Modules\Donations\Providers\PayPalProvider;
use RuntimeException;
use Throwable;

/**
 * One independent configuration per installed provider. C2 checkout is inert.
 * All credentials are stored as one encrypted payload, never returned to the view or audit.
 */
final class DonationProviderSettings
{
    // Encrypted inside the existing credential payload, never a field in the UI.
    // At most four retired YooMoney secrets are retained for 24 hours after rotation.
    private const YOOMONEY_RETIRED_KEYS = '_yoomoney_retired_hmac_keys';

    private const YOOMONEY_GRACE_HOURS = 24;

    private const FREEKASSA_RETIRED_KEYS = '_freekassa_retired_secret2_keys';

    private const FREEKASSA_GRACE_HOURS = 24;

    private const FREEKASSA_API_NONCE = '_freekassa_api_last_nonce';

    private const ENOT_RETIRED_KEYS = '_enot_retired_webhook_keys';

    private const ENOT_GRACE_HOURS = 24;

    private const LAVA_RETIRED_KEYS = '_lava_retired_webhook_keys';

    private const LAVA_GRACE_HOURS = 24;

    public function __construct(
        private readonly DonationProviderRegistry $registry,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array{code:string,name:string,enabled:bool,mode:string,currency_codes:list<string>,configured_fields:list<string>,supports_test:bool,supported_currencies:list<string>}> */
    public function overview(): array
    {
        $result = [];
        foreach ($this->registry->all() as $code => $driver) {
            if ($code === 'paypal' && $driver instanceof PayPalProvider) {
                continue; // Dedicated PayPal credentials / activation UI, never the generic editor.
            }
            $row = DonationProviderSetting::query()->find($code);
            $configured = [];
            if ($row !== null) {
                try {
                    $configured = array_keys(array_intersect_key(
                        $this->readCredentials($row), $driver->credentialFields(),
                    ));
                } catch (Throwable) {
                    // Never display a broken config as ready or leak the exception/secret.
                    $configured = [];
                }
            }
            $result[] = [
                'code' => $code,
                'name' => $driver->name(),
                'enabled' => $row !== null && $row->getRawOriginal('enabled') !== null
                    && in_array($row->getRawOriginal('enabled'), [true, 1, '1'], true),
                'mode' => $row?->mode === 'live' ? 'live' : 'test',
                'currency_codes' => is_array($row?->currency_codes) ? $row->currency_codes : [],
                'configured_fields' => $configured,
                'supports_test' => $driver->supportsTestMode(),
                'supported_currencies' => $driver->supportedCurrencies(),
            ];
        }

        return $result;
    }

    /** @return array<string,string> decrypted ONLY for internal trusted driver execution. */
    public function credentialsForDriver(string $code): array
    {
        $this->registry->get($code);
        $row = DonationProviderSetting::query()->find($code);
        if ($row === null) {
            throw new RuntimeException('Payment provider is not configured.');
        }

        return array_intersect_key($this->readCredentials($row), $this->registry->get($code)->credentialFields());
    }

    /**
     * Trusted signing keys for ONE immutable payment preparation. Rotated keys are
     * accepted only for orders prepared before rotation, and for a short grace
     * period. The read-only provider UI and API never expose prior secrets.
     *
     * @return list<array<string,string>>
     */
    public function notificationVerificationCredentials(DonationPaymentPreparation $preparation): array
    {
        $code = (string) $preparation->provider_code;
        $driver = $this->registry->get($code);
        $row = DonationProviderSetting::query()->find($code);
        if ($row === null) {
            throw new RuntimeException('Payment provider is not configured.');
        }
        $stored = $this->readCredentials($row);
        $current = array_intersect_key($stored, $driver->credentialFields());
        $result = [$current];
        if ($preparation->mode !== 'live' || ! in_array($code, ['yoomoney', 'freekassa', 'enot', 'lava'], true)) {
            return $result;
        }
        $now = CarbonImmutable::now();
        $retiredKeys = match ($code) {
            'yoomoney' => $this->readRetiredYooMoneyKeys($stored),
            'freekassa' => $this->readRetiredFreeKassaKeys($stored),
            'lava' => $this->readRetiredKeys($stored, self::LAVA_RETIRED_KEYS),
            default => $this->readRetiredKeys($stored, self::ENOT_RETIRED_KEYS),
        };
        $field = match ($code) {
            'yoomoney' => 'notification_secret',
            'freekassa' => 'secret_2',
            default => 'webhook_key',
        };
        foreach ($retiredKeys as $retired) {
            $expiresAt = CarbonImmutable::parse($retired['expires_at']);
            // The serialized provider-settings lock also guards preparation.
            // Compare the immutable ID boundary, not seconds-precision timestamps.
            if ((int) $preparation->getKey() <= $retired['max_preparation_id']
                && $now->lessThan($expiresAt)) {
                $result[] = [...$current, $field => $retired['secret']];
            }
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $currencyCodes
     * @param  array<array-key, mixed>  $suppliedCredentials
     * @param  list<string>|null  $callbackSenderIps
     * @param  list<string>|null  $callbackProxyIps
     */
    public function save(
        Admin $admin,
        string $code,
        bool $enabled,
        string $mode,
        array $currencyCodes,
        array $suppliedCredentials = [],
        ?array $callbackSenderIps = null,
        ?array $callbackProxyIps = null,
        bool $clearPallySignature = false,
    ): void {
        $this->authorizeManage($admin);
        if ($clearPallySignature && ($code !== 'pally' || ($suppliedCredentials['signature_token'] ?? '') !== '')) {
            throw new InvalidArgumentException('Conflicting Pally signature reset.');
        }
        if ($code === 'paypal' && $this->registry->get('paypal') instanceof PayPalProvider) {
            throw new InvalidArgumentException('Configure PayPal in its dedicated administration page.');
        }
        $driver = $this->registry->get($code);
        if (! in_array($mode, ['test', 'live'], true) || ($mode === 'test' && ! $driver->supportsTestMode())) {
            throw new InvalidArgumentException('Unsupported provider mode.');
        }
        $allowed = array_unique($driver->supportedCurrencies());
        if (count($currencyCodes) > 200) {
            throw new InvalidArgumentException('Invalid provider currency selection.');
        }
        $validatedCurrencies = [];
        foreach ($currencyCodes as $currency) {
            if (! is_string($currency) || ! in_array($currency, $allowed, true)) {
                throw new InvalidArgumentException('Unsupported payment provider currency.');
            }
            $validatedCurrencies[] = $currency;
        }
        if (count($validatedCurrencies) !== count(array_unique($validatedCurrencies))) {
            throw new InvalidArgumentException('Invalid provider currency selection.');
        }
        $fields = $driver->credentialFields();
        $validatedCredentials = [];
        foreach ($suppliedCredentials as $key => $value) {
            $maximum = $code === 'antilopay' && in_array($key, ['secret_key', 'callback_key'], true)
                ? AntilopayKeys::MAX_KEY_BYTES : 1024;
            if (! is_string($key) || ! array_key_exists($key, $fields) || ! is_string($value) || strlen($value) > $maximum) {
                throw new InvalidArgumentException('Invalid payment provider configuration.');
            }
            $validatedCredentials[$key] = $value;
        }
        if ($code !== 'freekassa' && ($callbackSenderIps !== null || $callbackProxyIps !== null)) {
            throw new InvalidArgumentException('Unexpected provider callback IP policy.');
        }
        if (($callbackSenderIps !== null && ! FreeKassaCallbackSecurity::validateStored($callbackSenderIps))
            || ($callbackProxyIps !== null && ! FreeKassaCallbackSecurity::validateStored($callbackProxyIps, true))) {
            throw new InvalidArgumentException('Invalid FreeKassa callback IP policy.');
        }
        $currencyCodes = $validatedCurrencies;
        $suppliedCredentials = $validatedCredentials;
        // A lost Create response must not prevent restoring API access to the
        // same project. Probe proposed API credentials outside the transaction,
        // then compare the exact old and new snapshots under the settings lock.
        $antilopayRotation = null;
        if ($code === 'antilopay' && $suppliedCredentials !== []) {
            $current = DonationProviderSetting::query()->find('antilopay');
            if ($current !== null) {
                $before = array_intersect_key($this->readCredentials($current), $fields);
                $after = array_replace($before, array_filter($suppliedCredentials, static fn (string $value): bool => $value !== ''));
                if (isset($before['project_id'], $after['project_id'])
                    && $before !== $after && $before['project_id'] === $after['project_id']
                    && ($before['callback_key'] ?? null) === ($after['callback_key'] ?? null)
                    && $this->antilopayHasOutstanding($before['project_id'])) {
                    try {
                        app(AntilopayProjectApi::class)->checkConnection($after);
                    } catch (Throwable) {
                        throw new InvalidArgumentException('Antilopay replacement API credentials could not be verified.');
                    }
                    $antilopayRotation = ['before' => $before, 'after' => $after];
                }
            }
        }
        // The API token is the existing merchant scope. A replacement secret
        // for the SAME token can recover access; never rebind to another token.
        $betaTransferRotation = null;
        if ($code === 'betatransfer' && $suppliedCredentials !== []) {
            $current = DonationProviderSetting::query()->find('betatransfer');
            if ($current !== null) {
                $before = array_intersect_key($this->readCredentials($current), $fields);
                $after = array_replace($before, array_filter($suppliedCredentials, static fn (string $value): bool => $value !== ''));
                if (isset($before['api_key'], $after['api_key']) && $before !== $after
                    && $before['api_key'] === $after['api_key'] && $this->betaTransferHasOutstanding($before['api_key'])) {
                    try {
                        app(BetaTransferAccountApi::class)->checkConnection($after);
                    } catch (Throwable) {
                        throw new InvalidArgumentException('BetaTransfer replacement API secret could not be verified.');
                    }
                    $betaTransferRotation = ['before' => $before, 'after' => $after];
                }
            }
        }
        DB::transaction(function () use ($admin, $code, $enabled, $mode, $currencyCodes, $suppliedCredentials, $callbackSenderIps, $callbackProxyIps, $fields, $driver, $clearPallySignature, $antilopayRotation, $betaTransferRotation): void {
            // Serialize the initial insert too, not only updates to an existing provider row.
            DonationSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $row = DonationProviderSetting::query()->whereKey($code)->lockForUpdate()->first();
            if ($row === null) {
                $row = new DonationProviderSetting;
                $row->forceFill(['provider_code' => $code, 'enabled' => false,
                    'mode' => 'test', 'currency_codes' => [], 'credentials_ciphertext' => null])->save();
                $row = DonationProviderSetting::query()->whereKey($code)->lockForUpdate()->firstOrFail();
            }
            $stored = $this->readCredentials($row);
            $credentials = array_intersect_key($stored, $fields);
            $oldSecret = $credentials['notification_secret'] ?? null;
            $oldFreeKassaSecret = $credentials['secret_2'] ?? null;
            foreach ($suppliedCredentials as $key => $value) {
                // Empty secret input means "keep", never "clear". Rotations overwrite atomically.
                if ($value !== '') {
                    $credentials[$key] = $value;
                }
            }
            if ($clearPallySignature) {
                unset($credentials['signature_token']);
            }
            // Preserve a bounded, encrypted verification grace for existing live
            // preparations when YooMoney or FreeKassa rotate callback secrets.
            $retired = [];
            if ($code === 'yoomoney') {
                $now = CarbonImmutable::now();
                foreach ($this->readRetiredYooMoneyKeys($stored) as $entry) {
                    if ($now->lessThan(CarbonImmutable::parse($entry['expires_at']))) {
                        $retired[] = $entry;
                    }
                }
                if (is_string($oldSecret) && $oldSecret !== ''
                    && isset($credentials['notification_secret'])
                    && $oldSecret !== $credentials['notification_secret']) {
                    $retired[] = [
                        'secret' => $oldSecret,
                        'rotated_at' => $now->toIso8601String(),
                        'max_preparation_id' => (int) (DonationPaymentPreparation::query()
                            ->where('provider_code', 'yoomoney')->max('id') ?? 0),
                        'expires_at' => $now->addHours(self::YOOMONEY_GRACE_HOURS)->toIso8601String(),
                    ];
                }
                if ($retired !== []) {
                    // Bound encrypted data growth; extraordinary repeated rotations
                    // require manual verification of oldest delayed transfers.
                    $credentials[self::YOOMONEY_RETIRED_KEYS] = json_encode(
                        array_slice($retired, -4), JSON_THROW_ON_ERROR,
                    );
                }
            }
            if ($code === 'freekassa') {
                $now = CarbonImmutable::now();
                $retiredFreeKassa = [];
                foreach ($this->readRetiredFreeKassaKeys($stored) as $entry) {
                    if ($now->lessThan(CarbonImmutable::parse($entry['expires_at']))) {
                        $retiredFreeKassa[] = $entry;
                    }
                }
                if (is_string($oldFreeKassaSecret) && $oldFreeKassaSecret !== ''
                    && isset($credentials['secret_2']) && $oldFreeKassaSecret !== $credentials['secret_2']) {
                    $retiredFreeKassa[] = [
                        'secret' => $oldFreeKassaSecret,
                        'rotated_at' => $now->toIso8601String(),
                        'max_preparation_id' => (int) (DonationPaymentPreparation::query()
                            ->where('provider_code', 'freekassa')->max('id') ?? 0),
                        'expires_at' => $now->addHours(self::FREEKASSA_GRACE_HOURS)->toIso8601String(),
                    ];
                }
                if ($retiredFreeKassa !== []) {
                    $credentials[self::FREEKASSA_RETIRED_KEYS] = json_encode(
                        array_slice($retiredFreeKassa, -4), JSON_THROW_ON_ERROR,
                    );
                }
                if (isset($stored[self::FREEKASSA_API_NONCE])) {
                    $credentials[self::FREEKASSA_API_NONCE] = $stored[self::FREEKASSA_API_NONCE];
                }
                // Dedicated metadata is inside the existing encrypted payload;
                // the public driver never receives the callback security settings.
                foreach ([
                    FreeKassaCallbackSecurity::SENDERS_KEY => $callbackSenderIps,
                    FreeKassaCallbackSecurity::PROXIES_KEY => $callbackProxyIps,
                ] as $key => $values) {
                    if ($values !== null) {
                        $credentials[$key] = json_encode($values, JSON_THROW_ON_ERROR);
                    } elseif (isset($stored[$key])) {
                        $credentials[$key] = $stored[$key];
                    }
                }
                if ($enabled && $callbackSenderIps === []) {
                    throw new InvalidArgumentException('Cannot enable FreeKassa with no trusted callback addresses.');
                }
                if ($enabled && $callbackSenderIps === null && isset($stored[FreeKassaCallbackSecurity::SENDERS_KEY])
                    && $this->freeKassaPolicyList($stored, FreeKassaCallbackSecurity::SENDERS_KEY, false) === []) {
                    throw new InvalidArgumentException('Cannot enable FreeKassa with no trusted callback addresses.');
                }
            }
            // Retain previous ENOT signing keys only for the same merchant
            // and existing preparations; a shop change cannot inherit trust.
            if ($code === 'enot' && isset($stored['shop_id'], $credentials['shop_id'])
                && strtolower($stored['shop_id']) === strtolower($credentials['shop_id'])) {
                $now = CarbonImmutable::now();
                $retiredEnot = [];
                foreach ($this->readRetiredKeys($stored, self::ENOT_RETIRED_KEYS) as $entry) {
                    if ($now->lessThan(CarbonImmutable::parse($entry['expires_at']))) {
                        $retiredEnot[] = $entry;
                    }
                }
                $oldEnotKey = $stored['webhook_key'] ?? '';
                if (strlen($oldEnotKey) >= 8 && isset($credentials['webhook_key'])
                    && $oldEnotKey !== $credentials['webhook_key']) {
                    $retiredEnot[] = [
                        'secret' => $oldEnotKey,
                        'rotated_at' => $now->toIso8601String(),
                        'max_preparation_id' => (int) (DonationPaymentPreparation::query()
                            ->where('provider_code', 'enot')->max('id') ?? 0),
                        'expires_at' => $now->addHours(self::ENOT_GRACE_HOURS)->toIso8601String(),
                    ];
                }
                if ($retiredEnot !== []) {
                    $credentials[self::ENOT_RETIRED_KEYS] = json_encode(
                        array_slice($retiredEnot, -4), JSON_THROW_ON_ERROR,
                    );
                }
            }
            if ($code === 'enot' && isset($stored['shop_id'], $credentials['shop_id'])
                && strtolower($stored['shop_id']) !== strtolower($credentials['shop_id'])
                && Schema::hasTable('module_donation_enot_attempts')
                && DB::table('module_donation_enot_attempts')->where('shop_id', strtolower($stored['shop_id']))
                    ->where(function ($query): void {
                        $query->whereIn('status', ['creating', 'create_unknown', 'created'])
                            ->orWhereExists(function ($receipts): void {
                                $receipts->selectRaw('1')->from('module_donation_payment_receipts as r')
                                    ->whereColumn('r.preparation_id', 'module_donation_enot_attempts.preparation_id')
                                    ->where('r.provider_code', 'enot')->where('r.status', 'pending');
                            });
                    })->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding ENOT invoices before changing shops.');
            }
            // Retain previous LAVA signing keys only for the same merchant
            // and existing preparations; a shop change cannot inherit trust.
            if ($code === 'lava' && isset($stored['shop_id'], $credentials['shop_id'])
                && strtolower($stored['shop_id']) === strtolower($credentials['shop_id'])) {
                $now = CarbonImmutable::now();
                $retiredLava = [];
                foreach ($this->readRetiredKeys($stored, self::LAVA_RETIRED_KEYS) as $entry) {
                    if ($now->lessThan(CarbonImmutable::parse($entry['expires_at']))) {
                        $retiredLava[] = $entry;
                    }
                }
                $oldLavaKey = $stored['webhook_key'] ?? '';
                if (strlen($oldLavaKey) >= 8 && isset($credentials['webhook_key'])
                    && $oldLavaKey !== $credentials['webhook_key']) {
                    $retiredLava[] = [
                        'secret' => $oldLavaKey,
                        'rotated_at' => $now->toIso8601String(),
                        'max_preparation_id' => (int) (DonationPaymentPreparation::query()
                            ->where('provider_code', 'lava')->max('id') ?? 0),
                        'expires_at' => $now->addHours(self::LAVA_GRACE_HOURS)->toIso8601String(),
                    ];
                }
                if ($retiredLava !== []) {
                    $credentials[self::LAVA_RETIRED_KEYS] = json_encode(
                        array_slice($retiredLava, -4), JSON_THROW_ON_ERROR,
                    );
                }
            }
            if ($code === 'lava' && isset($stored['shop_id'], $credentials['shop_id'])
                && strtolower($stored['shop_id']) !== strtolower($credentials['shop_id'])
                && Schema::hasTable('module_donation_lava_attempts')
                && DB::table('module_donation_lava_attempts')->where('shop_id', strtolower($stored['shop_id']))
                    ->where(function ($query): void {
                        $query->whereIn('status', ['creating', 'create_unknown', 'created'])
                            ->orWhereExists(function ($receipts): void {
                                $receipts->selectRaw('1')->from('module_donation_payment_receipts as r')
                                    ->whereColumn('r.preparation_id', 'module_donation_lava_attempts.preparation_id')
                                    ->where('r.provider_code', 'lava')->where('r.status', 'pending');
                            });
                    })->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding LAVA invoices before changing shops.');
            }
            if ($code === 'lava' && isset($stored['shop_id'], $credentials['shop_id'])
                && strtolower($stored['shop_id']) !== strtolower($credentials['shop_id'])
                && Schema::hasTable('module_donation_lava_admin_tests')
                && DB::table('module_donation_lava_admin_tests')->where('shop_id', strtolower($stored['shop_id']))
                    ->whereIn('api_status', ['creating', 'create_unknown', 'created'])->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding LAVA test invoices before changing shops.');
            }
            if ($code === 'primepayments' && isset($stored['project_id'], $credentials['project_id'])
                && ($stored['project_id'] !== $credentials['project_id']
                    || ($stored['secret_1'] ?? '') !== ($credentials['secret_1'] ?? '')
                    || ($stored['secret_2'] ?? '') !== ($credentials['secret_2'] ?? ''))
                && Schema::hasTable('module_donation_primepayments_attempts')
                && DB::table('module_donation_primepayments_attempts')->where('project_id', $stored['project_id'])
                    ->where(function ($query): void {
                        $query->whereIn('status', ['creating', 'create_unknown', 'created_unverified', 'created', 'currency_unverified'])
                            ->orWhereExists(function ($receipts): void {
                                $receipts->selectRaw('1')->from('module_donation_payment_receipts as r')
                                    ->whereColumn('r.preparation_id', 'module_donation_primepayments_attempts.preparation_id')
                                    ->where('r.provider_code', 'primepayments')->where('r.status', 'pending');
                            });
                    })->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding PrimePayments invoices before changing credentials.');
            }
            if ($code === 'primepayments' && isset($stored['project_id'], $credentials['project_id'])
                && ($stored['project_id'] !== $credentials['project_id']
                    || ($stored['secret_1'] ?? '') !== ($credentials['secret_1'] ?? '')
                    || ($stored['secret_2'] ?? '') !== ($credentials['secret_2'] ?? ''))
                && Schema::hasTable('module_donation_primepayments_admin_tests')
                && DB::table('module_donation_primepayments_admin_tests')->where('project_id', $stored['project_id'])
                    ->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'currency_unverified', 'refund_pending'])->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding PrimePayments tests before changing credentials.');
            }
            if ($code === 'betatransfer' && isset($stored['api_key'], $credentials['api_key'])
                && array_intersect_key($stored, $fields) !== $credentials && $this->betaTransferHasOutstanding($stored['api_key'])) {
                if ($betaTransferRotation === null || $betaTransferRotation['before'] !== array_intersect_key($stored, $fields)
                    || $betaTransferRotation['after'] !== $credentials) {
                    throw new InvalidArgumentException('Reconcile outstanding BetaTransfer invoices before changing credentials.');
                }
                if ($this->audit->success('module', 'donations.betatransfer_api_secret_recovered', $admin, 'donations-provider', [
                    'provider_code' => 'betatransfer',
                ]) === null) {
                    throw new RuntimeException('Unable to audit BetaTransfer credential recovery.');
                }
            }
            if ($code === 'antilopay' && isset($stored['project_id'], $credentials['project_id'])
                && array_intersect_key($stored, $fields) !== $credentials && $this->antilopayHasOutstanding($stored['project_id'])) {
                if ($antilopayRotation === null || $antilopayRotation['before'] !== array_intersect_key($stored, $fields)
                    || $antilopayRotation['after'] !== $credentials) {
                    throw new InvalidArgumentException('Reconcile outstanding Antilopay invoices before changing credentials.');
                }
                if ($this->audit->success('module', 'donations.antilopay_api_credentials_recovered', $admin, 'donations-provider', [
                    'provider_code' => 'antilopay',
                ]) === null) {
                    throw new RuntimeException('Unable to audit Antilopay credential recovery.');
                }
            }
            if ($code === 'pally' && isset($stored['shop_id'], $credentials['shop_id'])
                && ($stored['shop_id'] !== $credentials['shop_id']
                    || ($stored['api_token'] ?? '') !== ($credentials['api_token'] ?? '')
                    || ($stored['signature_token'] ?? '') !== ($credentials['signature_token'] ?? ''))
                && Schema::hasTable('module_donation_pally_attempts')
                && DB::table('module_donation_pally_attempts')->where('shop_id', $stored['shop_id'])
                    ->where(function ($query): void {
                        $query->whereIn('status', ['creating', 'create_unknown', 'created_unverified', 'created', 'underpaid', 'overpaid', 'reversal_pending'])
                            ->orWhereExists(function ($receipts): void {
                                $receipts->selectRaw('1')->from('module_donation_payment_receipts as r')
                                    ->whereColumn('r.preparation_id', 'module_donation_pally_attempts.preparation_id')
                                    ->where('r.provider_code', 'pally')->where('r.status', 'pending');
                            });
                    })->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding Pally invoices before changing credentials.');
            }
            if ($code === 'pally' && isset($stored['shop_id'], $credentials['shop_id'])
                && ($stored['shop_id'] !== $credentials['shop_id']
                    || ($stored['api_token'] ?? '') !== ($credentials['api_token'] ?? '')
                    || ($stored['signature_token'] ?? '') !== ($credentials['signature_token'] ?? ''))
                && Schema::hasTable('module_donation_pally_admin_tests')
                && DB::table('module_donation_pally_admin_tests')->where('shop_id', $stored['shop_id'])
                    ->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'underpaid', 'overpaid', 'reversal_pending'])->exists()) {
                throw new InvalidArgumentException('Reconcile outstanding Pally tests before changing credentials.');
            }
            if ($code === 'betatransfer' && $enabled && ! $this->betaTransferCheckoutReady()) {
                throw new InvalidArgumentException('BetaTransfer checkout prerequisites are unavailable.');
            }
            if ($code === 'antilopay' && $enabled && ! $this->antilopayCheckoutReady()) {
                throw new InvalidArgumentException('Antilopay checkout prerequisites are unavailable.');
            }
            if ($code === 'pally' && $enabled && ! $this->pallyCheckoutReady()) {
                throw new InvalidArgumentException('Pally checkout prerequisites are unavailable.');
            }
            if ($code === 'primepayments' && $enabled && ! $this->primePaymentsCheckoutReady()) {
                throw new InvalidArgumentException('PrimePayments checkout prerequisites are unavailable.');
            }
            if ($code === 'lava' && $enabled && ! $this->lavaCheckoutReady()) {
                throw new InvalidArgumentException('LAVA checkout prerequisites are unavailable.');
            }
            if ($code === 'enot' && $enabled && ! $this->enotCheckoutReady()) {
                throw new InvalidArgumentException('ENOT checkout prerequisites are unavailable.');
            }
            if ($enabled || (in_array($code, ['enot', 'lava', 'primepayments', 'pally', 'antilopay', 'betatransfer'], true) && $credentials !== [])) {
                if ($enabled && $currencyCodes === []) {
                    throw new InvalidArgumentException('Select at least one provider currency.');
                }
                foreach ($fields as $key => $spec) {
                    if ($spec['required'] && (! isset($credentials[$key]) || $credentials[$key] === '')) {
                        throw new InvalidArgumentException('Required provider configuration is missing.');
                    }
                }
                $driver->assertConfiguration($credentials, $mode);
            }
            $row->forceFill([
                'enabled' => $enabled,
                'mode' => $mode,
                'currency_codes' => $currencyCodes,
                'credentials_ciphertext' => $credentials === [] ? null : Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR)),
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();
            // Deliberately redact credential values and even secret fragments.
            if ($this->audit->success(category: 'module', action: 'donations.provider_updated', actor: $admin,
                target: 'donations-provider', details: [
                    'provider_code' => $code,
                    'enabled' => $enabled,
                    'mode' => $mode,
                    'currency_codes' => $currencyCodes,
                ]) === null) {
                throw new RuntimeException('Unable to audit Donations provider configuration.');
            }
        });
    }

    /**
     * FreeKassa requires strictly increasing API nonces. Serialize the counter
     * through the existing provider settings row, including across PHP workers.
     * Internal metadata is encrypted and never passed to the provider driver.
     */
    public function nextFreeKassaApiNonce(string $merchantId): int
    {
        return DB::transaction(function () use ($merchantId): int {
            $row = DonationProviderSetting::query()->whereKey('freekassa')->lockForUpdate()->firstOrFail();
            $stored = $this->readCredentials($row);
            if (($stored['merchant_id'] ?? '') !== $merchantId) {
                throw new RuntimeException('FreeKassa merchant configuration changed.');
            }
            $old = $stored[self::FREEKASSA_API_NONCE] ?? '0';
            if (! preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/D', $old)) {
                throw new RuntimeException('FreeKassa API nonce storage is invalid.');
            }
            $nonce = max(time(), (int) $old + 1);
            $stored[self::FREEKASSA_API_NONCE] = (string) $nonce;
            $row->forceFill(['credentials_ciphertext' => Crypt::encryptString(
                json_encode($stored, JSON_THROW_ON_ERROR),
            )])->save();

            return $nonce;
        }, 3);
    }

    /** @return array{senders:list<string>,proxies:list<string>,customized:bool} */
    public function freeKassaCallbackPolicy(): array
    {
        $row = DonationProviderSetting::query()->find('freekassa');
        $stored = $row === null ? [] : $this->readCredentials($row);

        return [
            'senders' => $this->freeKassaPolicyList($stored, FreeKassaCallbackSecurity::SENDERS_KEY, false),
            'proxies' => $this->freeKassaPolicyList($stored, FreeKassaCallbackSecurity::PROXIES_KEY, true),
            'customized' => array_key_exists(FreeKassaCallbackSecurity::SENDERS_KEY, $stored),
        ];
    }

    /** @param array<string,string> $stored
     * @return list<string>
     */
    private function freeKassaPolicyList(array $stored, string $key, bool $proxies): array
    {
        if (! array_key_exists($key, $stored)) {
            return $proxies ? [] : FreeKassaCallbackSecurity::INITIAL_SENDERS;
        }
        try {
            $items = json_decode($stored[$key], true, 512, JSON_THROW_ON_ERROR);
            if (! FreeKassaCallbackSecurity::validateStored($items, $proxies)) {
                throw new RuntimeException('Invalid stored FreeKassa IP policy.');
            }

            return $items;
        } catch (Throwable) {
            throw new RuntimeException('Unable to read FreeKassa callback security policy.');
        }
    }

    /**
     * Safe local checks only; a successful result does NOT prove the remote API or webhook works.
     *
     * @return array{state:string,matched_currencies:list<string>}
     */
    public function localDiagnostic(string $code): array
    {
        $driver = $this->registry->get($code);
        $row = DonationProviderSetting::query()->find($code);
        if ($row === null) {
            return ['state' => 'not_configured', 'matched_currencies' => []];
        }
        try {
            if (! in_array($row->mode, ['test', 'live'], true)
                || ($row->mode === 'test' && ! $driver->supportsTestMode())) {
                return ['state' => 'invalid', 'matched_currencies' => []];
            }
            if (($code === 'enot' && ! $this->enotCheckoutReady()) || ($code === 'lava' && ! $this->lavaCheckoutReady())
                || ($code === 'primepayments' && ! $this->primePaymentsCheckoutReady()) || ($code === 'pally' && ! $this->pallyCheckoutReady())
                || ($code === 'antilopay' && ! $this->antilopayCheckoutReady())
                || ($code === 'betatransfer' && ! $this->betaTransferCheckoutReady())) {
                return ['state' => 'invalid', 'matched_currencies' => []];
            }
            $credentials = $this->readCredentials($row);
            if ($code === 'freekassa' && $this->freeKassaPolicyList($credentials,
                FreeKassaCallbackSecurity::SENDERS_KEY, false) === []) {
                return ['state' => 'invalid', 'matched_currencies' => []];
            }
            foreach ($driver->credentialFields() as $field => $spec) {
                if ($spec['required'] && (! isset($credentials[$field]) || $credentials[$field] === '')) {
                    return ['state' => 'invalid', 'matched_currencies' => []];
                }
            }
            $driver->assertConfiguration($credentials, (string) $row->mode);
            $supported = $driver->supportedCurrencies();
            $currencies = $row->getAttribute('currency_codes') ?? [];
            if (! is_array($currencies) || $currencies === []
                || array_diff($currencies, $supported) !== []) {
                return ['state' => 'invalid', 'matched_currencies' => []];
            }
            // Admin-only sandbox probes pay a nominal amount; no player coin rate is needed.
            if ($code === 'freekassa' && $row->mode === 'test') {
                return ['state' => $row->enabled ? 'local_ok' : 'disabled', 'matched_currencies' => $currencies];
            }
            $matched = [];
            foreach ($currencies as $currency) {
                if ($this->hasValidEnabledRate($currency)) {
                    $matched[] = $currency;
                }
            }
            if ($matched === []) {
                return ['state' => 'no_active_rate', 'matched_currencies' => []];
            }

            return ['state' => $row->enabled ? 'local_ok' : 'disabled', 'matched_currencies' => $matched];
        } catch (Throwable) {
            return ['state' => 'invalid', 'matched_currencies' => []];
        }
    }

    /** Independent readiness even when another provider has already opened global payments. */
    private function enotCheckoutReady(): bool
    {
        try {
            return Schema::hasTable('module_donation_enot_attempts')
                && (app()->environment('testing') || (app()->environment('production')
                    && config('app.debug') === false && config('database.default') === 'mysql'
                    && is_string(config('app.url')) && str_starts_with(config('app.url'), 'https://')));
        } catch (Throwable) {
            return false;
        }
    }

    /** Independent readiness even when another provider has already opened global payments. */
    private function lavaCheckoutReady(): bool
    {
        try {
            return Schema::hasTable('module_donation_lava_attempts')
                && Schema::hasTable('module_donation_lava_admin_tests')
                && (app()->environment('testing') || (app()->environment('production')
                    && config('app.debug') === false && config('database.default') === 'mysql'
                    && is_string(config('app.url')) && str_starts_with(config('app.url'), 'https://')));
        } catch (Throwable) {
            return false;
        }
    }

    /** Same local readiness policy as LAVA; no mandatory remote acceptance flag. */
    private function primePaymentsCheckoutReady(): bool
    {
        try {
            return Schema::hasTable('module_donation_primepayments_attempts')
                && Schema::hasColumn('module_donation_primepayments_attempts', 'signed_create_confirmed')
                && (app()->environment('testing') || (app()->environment('production')
                    && config('app.debug') === false && config('database.default') === 'mysql'
                    && is_string(config('app.url')) && str_starts_with(config('app.url'), 'https://')));
        } catch (Throwable) {
            return false;
        }
    }

    private function pallyCheckoutReady(): bool
    {
        try {
            return Schema::hasTable('module_donation_pally_attempts')
                && (app()->environment('testing') || (app()->environment('production')
                    && config('app.debug') === false && config('database.default') === 'mysql'
                    && is_string(config('app.url')) && str_starts_with(config('app.url'), 'https://')));
        } catch (Throwable) {
            return false;
        }
    }

    private function betaTransferHasOutstanding(string $key): bool
    {
        $hash = hash('sha256', $key);

        return (Schema::hasTable('module_donation_betatransfer_attempts')
                && DB::table('module_donation_betatransfer_attempts')->where('merchant_key_hash', $hash)
                    ->whereIn('status', ['creating', 'create_unknown', 'created_unverified', 'created', 'payment_reported', 'payment_verified', 'verification', 'review'])->exists())
            || (Schema::hasTable('module_donation_betatransfer_admin_tests')
                && DB::table('module_donation_betatransfer_admin_tests')->where('merchant_key_hash', $hash)
                    ->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'verification', 'review'])->exists());
    }

    private function antilopayHasOutstanding(string $project): bool
    {
        return (Schema::hasTable('module_donation_antilopay_attempts')
                && DB::table('module_donation_antilopay_attempts')->where('project_id', $project)
                    ->where(function ($query): void {
                        $query->whereIn('status', ['creating', 'create_unknown', 'created_unverified', 'created', 'payment_verified', 'reversal_pending'])
                            ->orWhereExists(function ($receipts): void {
                                $receipts->selectRaw('1')->from('module_donation_payment_receipts as r')
                                    ->whereColumn('r.preparation_id', 'module_donation_antilopay_attempts.preparation_id')
                                    ->where('r.provider_code', 'antilopay')->where('r.status', 'pending');
                            });
                    })->exists())
            || (Schema::hasTable('module_donation_antilopay_admin_tests')
                && DB::table('module_donation_antilopay_admin_tests')->where('project_id', $project)
                    ->whereIn('api_status', ['creating', 'create_unknown', 'created_unverified', 'created', 'reversal_pending'])->exists())
            || (Schema::hasTable('module_donation_antilopay_refund_inbox')
                && DB::table('module_donation_antilopay_refund_inbox as i')->where('i.project_id', $project)->where('i.state', 'pending')
                    ->where(function ($query): void {
                        // An unmatched signed refund alone cannot trap merchant settings.
                        // Unknown local Create claims already have their own guard.
                        $query->whereExists(function ($attempts): void {
                            $attempts->selectRaw('1')->from('module_donation_antilopay_attempts as a')
                                ->whereColumn('a.project_id', 'i.project_id')->whereColumn('a.payment_id', 'i.payment_id');
                        })->orWhereExists(function ($tests): void {
                            $tests->selectRaw('1')->from('module_donation_antilopay_admin_tests as t')
                                ->whereColumn('t.project_id', 'i.project_id')->whereColumn('t.payment_id', 'i.payment_id');
                        });
                    })->exists());
    }

    private function betaTransferCheckoutReady(): bool
    {
        try {
            // Same local prerequisites as other deferred providers.
            // No connection probe, diagnostic invoice or successful payment required.
            return Schema::hasTable('module_donation_betatransfer_attempts')
                && Schema::hasColumns('module_donation_betatransfer_attempts', ['reference_confirmed', 'reported_currency_code', 'evidence_revision'])
                && (app()->environment('testing') || (app()->environment('production')
                    && config('app.debug') === false && config('database.default') === 'mysql'
                    && is_string(config('app.url')) && str_starts_with(config('app.url'), 'https://')));
        } catch (Throwable) {
            return false;
        }
    }

    private function antilopayCheckoutReady(): bool
    {
        try {
            return Schema::hasTable('module_donation_antilopay_attempts')
                && Schema::hasColumns('module_donation_antilopay_attempts', ['reversal_holds', 'evidence_revision'])
                && Schema::hasTable('module_donation_antilopay_refund_inbox')
                && (app()->environment('testing') || (app()->environment('production')
                    && config('app.debug') === false && config('database.default') === 'mysql'
                    && is_string(config('app.url')) && str_starts_with(config('app.url'), 'https://')));
        } catch (Throwable) {
            return false;
        }
    }

    /** Live-ready provider is never inferred from a currency alone. */
    public function isAvailableForLivePayment(string $code, string $currencyCode): bool
    {
        if ($code === 'betatransfer' && ! $this->betaTransferCheckoutReady()) {
            return false;
        }
        if ($code === 'antilopay' && ! $this->antilopayCheckoutReady()) {
            return false;
        }
        if ($code === 'pally' && ! $this->pallyCheckoutReady()) {
            return false;
        }
        if ($code === 'primepayments' && ! $this->primePaymentsCheckoutReady()) {
            return false;
        }
        if ($code === 'lava' && ! $this->lavaCheckoutReady()) {
            return false;
        }
        if ($code === 'enot' && ! $this->enotCheckoutReady()) {
            return false;
        }

        try {
            $driver = $this->registry->get($code);
            $row = DonationProviderSetting::query()->find($code);
            if ($row === null || ! in_array($row->getRawOriginal('enabled'), [true, 1, '1'], true)
                || $row->mode !== 'live' || ! in_array($currencyCode, $driver->supportedCurrencies(), true)
                || ! in_array($currencyCode, $row->currency_codes ?? [], true)) {
                return false;
            }
            if (! $this->hasValidEnabledRate($currencyCode)) {
                return false;
            }
            $driver->assertConfiguration($this->readCredentials($row), 'live');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string,string>  $stored
     * @return list<array{secret:string,rotated_at:string,max_preparation_id:int,expires_at:string}>
     */
    private function readRetiredFreeKassaKeys(array $stored): array
    {
        return $this->readRetiredKeys($stored, self::FREEKASSA_RETIRED_KEYS);
    }

    /**
     * @param  array<string,string>  $stored
     * @return list<array{secret:string,rotated_at:string,max_preparation_id:int,expires_at:string}>
     */
    private function readRetiredYooMoneyKeys(array $stored): array
    {
        return $this->readRetiredKeys($stored, self::YOOMONEY_RETIRED_KEYS);
    }

    /**
     * @param  array<string,string>  $stored
     * @return list<array{secret:string,rotated_at:string,max_preparation_id:int,expires_at:string}>
     */
    private function readRetiredKeys(array $stored, string $field): array
    {
        if (! isset($stored[$field])) {
            return [];
        }
        try {
            $values = json_decode($stored[$field], true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($values) || count($values) > 4) {
                throw new RuntimeException('Invalid retained payment secrets.');
            }
            foreach ($values as $entry) {
                if (! is_array($entry) || ! is_string($entry['secret'] ?? null)
                    || strlen($entry['secret']) < 8 || strlen($entry['secret']) > 1024
                    || ! is_string($entry['rotated_at'] ?? null)
                    || ! is_int($entry['max_preparation_id'] ?? null)
                    || $entry['max_preparation_id'] < 0
                    || ! is_string($entry['expires_at'] ?? null)) {
                    throw new RuntimeException('Invalid retained payment secrets.');
                }
                CarbonImmutable::parse($entry['rotated_at']);
                CarbonImmutable::parse($entry['expires_at']);
            }

            return array_values($values);
        } catch (Throwable) {
            throw new RuntimeException('Unable to read protected payment key history.');
        }
    }

    private function hasValidEnabledRate(string $code): bool
    {
        $rate = DonationCurrencyRate::query()->where('currency_code', $code)->first();
        $currency = app(DonationCurrencyRegistry::class)->find($code, app()->getLocale());

        return $rate !== null && $currency !== null
            && in_array($rate->getRawOriginal('enabled'), [true, 1, '1'], true)
            && (int) $rate->exponent === $currency['exponent']
            && (int) $rate->unit_price_minor > 0
            && (int) $rate->unit_price_minor <= DonationMoney::MAX_UNIT_PRICE_MINOR;
    }

    /** @return list<string> */
    public function configuredCurrencies(PaymentProvider $driver): array
    {
        return array_values(array_intersect($driver->supportedCurrencies(),
            DonationCurrencyRate::query()->pluck('currency_code')->all()));
    }

    private function authorizeManage(Admin $admin): void
    {
        if (! in_array($admin->role, [AdminRole::Owner, AdminRole::Administrator], true)) {
            throw new AuthorizationException;
        }
    }

    /** @return array<string,string> */
    private function readCredentials(DonationProviderSetting $row): array
    {
        if ($row->credentials_ciphertext === null) {
            return [];
        }
        try {
            $credentials = json_decode(Crypt::decryptString($row->credentials_ciphertext), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($credentials)) {
                throw new RuntimeException('Invalid provider configuration.');
            }
            foreach ($credentials as $key => $value) {
                if (! is_string($key) || ! is_string($value)) {
                    throw new RuntimeException('Invalid provider configuration.');
                }
            }

            return $credentials;
        } catch (Throwable) {
            throw new RuntimeException('Unable to read protected provider configuration.');
        }
    }
}
