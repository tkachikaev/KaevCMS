<?php

namespace Tests\Feature\Modules;

use App\Support\Modules\ModuleManager;
use App\Support\Modules\ModuleRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use KaevCMS\Modules\Donations\Services\BetaTransferMoney;
use KaevCMS\Modules\Donations\Services\DonationCurrencyRegistry;
use KaevCMS\Modules\Donations\Services\DonationMoney;
use RuntimeException;
use Tests\TestCase;

final class DonationBetaTransferMoneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $module = app(ModuleManager::class)->enable('donations');
        app(ModuleRuntime::class)->bootModule($module);
    }

    public function test_order_currency_precision_is_preserved_without_conversion(): void
    {
        $money = new BetaTransferMoney(new DonationCurrencyRegistry, new DonationMoney);
        foreach ([
            ['RUB', 2, 1028, '10.28'], ['USD', 2, 1028, '10.28'],
            ['EUR', 2, 1028, '10.28'], ['KZT', 2, 1028, '10.28'],
            ['JPY', 0, 1028, '1028.00'], ['KWD', 3, 1028, '1.028'],
        ] as [$currency, $exponent, $minor, $formatted]) {
            $this->assertSame($formatted, $money->format($minor, $currency, $exponent));
            $this->assertSame($minor, $money->parse($formatted, $currency, $exponent));
        }
    }

    public function test_subminor_values_are_not_rounded(): void
    {
        $money = new BetaTransferMoney(new DonationCurrencyRegistry, new DonationMoney);
        $this->expectException(RuntimeException::class);
        $money->parse('10.001', 'EUR', 2);
    }

    public function test_mismatched_exponent_is_rejected(): void
    {
        $money = new BetaTransferMoney(new DonationCurrencyRegistry, new DonationMoney);
        $this->expectException(InvalidArgumentException::class);
        $money->format(100, 'JPY', 2);
    }
}
