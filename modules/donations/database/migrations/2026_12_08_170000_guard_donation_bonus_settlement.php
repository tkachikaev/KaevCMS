<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->guardExists()) {
            return;
        }

        // This invariant stays in force even if an older PHP handler is restored.
        // Its wallet credit and settlement insert are already in one transaction.
        $mismatch = <<<'SQL'
            EXISTS (
                SELECT 1
                FROM module_donation_orders AS donation
                WHERE donation.id = NEW.order_id
                  AND donation.bonus_coins > 0
                  AND NOT EXISTS (
                      SELECT 1 FROM wallet_entries AS entry
                      WHERE entry.id = NEW.wallet_entry_id
                        AND entry.amount = donation.coins + donation.bonus_coins
                  )
            )
            SQL;

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::unprepared(<<<SQL
                CREATE TRIGGER donation_bonus_settlement_amount
                BEFORE INSERT ON module_donation_payment_settlements
                FOR EACH ROW
                BEGIN
                    IF $mismatch THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Donation bonus settlement amount mismatch';
                    END IF;
                END
                SQL);

            return;
        }

        DB::unprepared(<<<SQL
            CREATE TRIGGER donation_bonus_settlement_amount
            BEFORE INSERT ON module_donation_payment_settlements
            FOR EACH ROW WHEN $mismatch
            BEGIN
                SELECT RAISE(ABORT, 'Donation bonus settlement amount mismatch');
            END
            SQL);
    }

    public function down(): void
    {
        if (! $this->guardExists()) {
            return;
        }
        if (DB::table('module_donation_orders')->where('bonus_coins', '>', 0)->exists()) {
            throw new RuntimeException('Cannot remove the settlement guard while promised donation bonuses exist.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS donation_bonus_settlement_amount');
    }

    private function guardExists(): bool
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->where('TRIGGER_NAME', 'donation_bonus_settlement_amount')->exists();
        }

        return DB::table('sqlite_master')->where('type', 'trigger')
            ->where('name', 'donation_bonus_settlement_amount')->exists();
    }
};
