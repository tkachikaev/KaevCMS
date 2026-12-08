<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = $this->missingColumns();
        if ($columns === []) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            // MySQL commits DDL separately. Publish both columns in one ALTER.
            $definitions = [
                'bonus_percent' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
                'bonus_coins' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            ];
            $additions = array_map(fn (string $column): string => 'ADD COLUMN '.$column.' '.$definitions[$column], $columns);
            DB::statement('ALTER TABLE module_donation_orders '.implode(', ', $additions));

            return;
        }

        DB::transaction(function () use ($columns): void {
            Schema::table('module_donation_orders', function (Blueprint $table) use ($columns): void {
                if (in_array('bonus_percent', $columns, true)) {
                    $table->unsignedTinyInteger('bonus_percent')->default(0);
                }
                if (in_array('bonus_coins', $columns, true)) {
                    $table->unsignedInteger('bonus_coins')->default(0);
                }
            });
        });
    }

    public function down(): void
    {
        $columns = array_values(array_diff(['bonus_percent', 'bonus_coins'], $this->missingColumns()));
        if ($columns === []) {
            return;
        }
        if (DB::table('module_donation_orders')->where(function ($query) use ($columns): void {
            foreach ($columns as $column) {
                $query->orWhere($column, '!=', 0);
            }
        })->exists()) {
            throw new RuntimeException('Cannot discard promised donation bonuses.');
        }
        if (DB::connection()->getDriverName() === 'mysql') {
            $drops = array_map(fn (string $column): string => 'DROP COLUMN '.$column, $columns);
            DB::statement('ALTER TABLE module_donation_orders '.implode(', ', $drops));

            return;
        }

        DB::transaction(function () use ($columns): void {
            Schema::table('module_donation_orders', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        });
    }

    /** @return list<string> */
    private function missingColumns(): array
    {
        return array_values(array_diff(['bonus_percent', 'bonus_coins'], Schema::getColumnListing('module_donation_orders')));
    }
};
