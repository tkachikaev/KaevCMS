<?php

namespace KaevCMS\Modules\Donations\Services;

use InvalidArgumentException;
use RuntimeException;

/** Currency-aware exact order amounts. Never derive an order amount from merchant balance. */
final class BetaTransferMoney
{
    public function __construct(
        private readonly DonationCurrencyRegistry $currencies,
        private readonly DonationMoney $money,
    ) {}

    public function format(int $minor, string $currency, int $exponent): string
    {
        if ($minor < 1 || $minor > DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS
            || ($this->currencies->find($currency)['exponent'] ?? null) !== $exponent) {
            throw new InvalidArgumentException('Invalid BetaTransfer order amount.');
        }

        // Standard invoice fields use decimal amounts, including ".00" for
        // integral currencies. Three-decimal currencies retain all digits.
        return $this->money->format($minor * (10 ** max(0, 2 - $exponent)), max(2, $exponent));
    }

    /** Parse an exact decimal string already preserved from the JSON body. */
    public function parse(string $value, string $currency, int $exponent): int
    {
        if (($this->currencies->find($currency)['exponent'] ?? null) !== $exponent
            || preg_match('/\A(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,18}))?\z/D', $value, $parts) !== 1) {
            throw new RuntimeException('Invalid BetaTransfer monetary amount.');
        }
        $fraction = rtrim($parts[2] ?? '', '0');
        if (strlen($fraction) > $exponent) {
            throw new RuntimeException('Invalid BetaTransfer currency precision.');
        }
        // Check the minor-unit string before conversion; never round or use floats.
        $digits = ltrim($parts[1].str_pad($fraction, $exponent, '0'), '0');
        $digits = $digits === '' ? '0' : $digits;
        $maximum = (string) (DonationMoney::MAX_UNIT_PRICE_MINOR * DonationMoney::MAX_COINS);
        if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            throw new RuntimeException('BetaTransfer monetary amount exceeds local limits.');
        }

        return (int) $digits;
    }
}
