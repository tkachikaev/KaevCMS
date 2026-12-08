<?php

namespace KaevCMS\Modules\Donations\Services;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Services\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Administrative rules; payment settlement must never read mutable settings. */
final class DonationBonusSettings
{
    public const MAX_RULES = 100;

    public const MAX_PERCENT = DonationMoney::MAX_BONUS_PERCENT;

    public function __construct(
        private readonly DonationCurrencyRegistry $currencies,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{enabled:bool,rules:list<array{currency:string,threshold_minor:int,percent:int}>,snapshot:string} */
    public function read(bool $lock = false): array
    {
        $query = DB::table('module_donation_bonus_settings')->where('id', 1);
        $row = $lock ? $query->lockForUpdate()->first() : $query->first();
        if ($row === null) {
            throw new RuntimeException('Donation bonus settings are missing.');
        }

        return $this->state($row);
    }

    /** @return list<array{currency:string,threshold_minor:int,percent:int}> */
    public function activeRules(bool $lock = false): array
    {
        if (config('donation-payments.bonus_quotes_enabled') !== true) {
            return [];
        }
        $state = $this->read($lock);

        return $state['enabled'] ? $state['rules'] : [];
    }

    /** @return array{bonus_percent:int,bonus_coins:int,total_coins:int} */
    public function quote(string $currency, int $totalMinor, int $coins, bool $lock = false): array
    {
        $percent = 0;
        $threshold = 0;
        foreach ($this->activeRules($lock) as $rule) {
            if (
                $rule['currency'] === $currency && $rule['threshold_minor'] <= $totalMinor
                && $rule['threshold_minor'] > $threshold
            ) {
                $threshold = $rule['threshold_minor'];
                $percent = $rule['percent'];
            }
        }
        $bonus = DonationMoney::bonusCoins($coins, $percent);

        return ['bonus_percent' => $percent, 'bonus_coins' => $bonus, 'total_coins' => $coins + $bonus];
    }

    /** @param  array<int|string, mixed>  $rules */
    public function save(bool $enabled, array $rules, string $snapshot, Admin $admin): void
    {
        if ($admin->exists === false || $admin->is_active === false || in_array($admin->role, [AdminRole::Owner, AdminRole::Administrator], true) === false) {
            throw new AuthorizationException;
        }
        $normalized = $this->normalize($rules);

        DB::transaction(function () use ($enabled, $normalized, $snapshot, $admin): void {
            // Same stable tariff lock as order creation.
            $settings = DB::table('module_donation_settings')->where('id', 1)->lockForUpdate()->first();
            $row = DB::table('module_donation_bonus_settings')->where('id', 1)->lockForUpdate()->first();
            if ($settings === null || $row === null) {
                throw new RuntimeException('Donation bonus settings are missing.');
            }
            $before = $this->state($row);
            if (hash_equals($before['snapshot'], $snapshot) === false) {
                throw ValidationException::withMessages(['snapshot' => __('module-donations::messages.bonus_stale')]);
            }
            if ($before['enabled'] === $enabled && $before['rules'] === $normalized) {
                return;
            }

            DB::table('module_donation_bonus_settings')->where('id', 1)->update([
                'enabled' => $enabled,
                'rules' => json_encode($normalized, JSON_THROW_ON_ERROR),
                'updated_by_admin_id' => $admin->getKey(),
                'updated_at' => now(),
            ]);
            if ($this->audit->success(category: 'module', action: 'donations.bonuses_updated', actor: $admin,
                target: 'donations', details: [
                    'enabled_before' => $before['enabled'], 'enabled_after' => $enabled,
                    'rules_before' => $before['rules'], 'rules_after' => $normalized,
                ]) === null) {
                throw new RuntimeException('Unable to audit Donations bonus settings.');
            }
        });
    }

    /**
     * @param  array<int|string, mixed>  $rules
     * @return list<array{currency:string,threshold_minor:int,percent:int}>
     */
    private function normalize(array $rules): array
    {
        if (count($rules) > self::MAX_RULES) {
            $this->invalid('');
        }
        $result = [];
        $seen = [];
        foreach ($rules as $key => $rule) {
            if (
                is_array($rule) === false || is_string($rule['currency'] ?? null) === false
                || is_string($rule['threshold'] ?? null) === false
                || (is_string($rule['percent'] ?? null) === false && is_int($rule['percent'] ?? null) === false)
            ) {
                $this->invalid((string) $key);
            }
            $currency = $this->currencies->find($rule['currency']);
            $percent = (string) $rule['percent'];
            if ($currency === null || preg_match('/\A[1-9][0-9]{0,2}\z/D', $percent) !== 1 || (int) $percent > self::MAX_PERCENT) {
                $this->invalid((string) $key);
            }
            $threshold = $this->minor($rule['threshold'], $currency['exponent'], (string) $key);
            $identity = $currency['code'].':'.$threshold;
            if (isset($seen[$identity])) {
                throw ValidationException::withMessages(['rules.'.$key.'.threshold' => __('module-donations::messages.bonus_duplicate')]);
            }
            $seen[$identity] = true;
            $result[] = ['currency' => $currency['code'], 'threshold_minor' => $threshold, 'percent' => (int) $percent];
        }
        usort($result, static fn (array $a, array $b): int => [$a['currency'], $a['threshold_minor']] <=> [$b['currency'], $b['threshold_minor']]);

        return $result;
    }

    private function minor(string $amount, int $exponent, string $key): int
    {
        if (preg_match('/\A[0-9]{1,15}(?:[.,][0-9]{1,4})?\z/D', $amount) !== 1) {
            $this->invalid($key);
        }
        $parts = explode('.', str_replace(',', '.', $amount), 2);
        $fraction = $parts[1] ?? '';
        if (strlen($fraction) > $exponent) {
            $this->invalid($key);
        }
        $digits = ltrim($parts[0].str_pad($fraction, $exponent, '0'), '0');
        $maximum = (string) (DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS);
        if (
            $digits === '' || strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)
        ) {
            $this->invalid($key);
        }

        return (int) $digits;
    }

    /** @return array{enabled:bool,rules:list<array{currency:string,threshold_minor:int,percent:int}>,snapshot:string} */
    private function state(object $row): array
    {
        $enabled = in_array($row->enabled, [true, 1, '1'], true);
        $rules = json_decode((string) $row->rules, true, flags: JSON_THROW_ON_ERROR);
        if (is_array($rules) === false || array_is_list($rules) === false || count($rules) > self::MAX_RULES) {
            throw new RuntimeException('Invalid stored donation bonus settings.');
        }
        $normalized = [];
        $seen = [];
        foreach ($rules as $rule) {
            if (
                is_array($rule) === false || is_string($rule['currency'] ?? null) === false || $this->currencies->find($rule['currency']) === null
                || is_int($rule['threshold_minor'] ?? null) === false || $rule['threshold_minor'] < 1
                || $rule['threshold_minor'] > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS
                || is_int($rule['percent'] ?? null) === false || $rule['percent'] < 1 || $rule['percent'] > self::MAX_PERCENT
            ) {
                throw new RuntimeException('Invalid stored donation bonus threshold.');
            }
            $identity = $rule['currency'].':'.$rule['threshold_minor'];
            if (isset($seen[$identity])) {
                throw new RuntimeException('Duplicate stored donation bonus threshold.');
            }
            $seen[$identity] = true;
            // MySQL JSON can reorder object keys; normalize before hashing.
            $normalized[] = ['currency' => $rule['currency'], 'threshold_minor' => $rule['threshold_minor'], 'percent' => $rule['percent']];
        }

        return ['enabled' => $enabled, 'rules' => $normalized,
            'snapshot' => hash('sha256', json_encode([$enabled, $normalized], JSON_THROW_ON_ERROR))];
    }

    private function invalid(string $key): never
    {
        throw ValidationException::withMessages([$key === '' ? 'rules' : 'rules.'.$key => __('module-donations::messages.bonus_invalid')]);
    }
}
