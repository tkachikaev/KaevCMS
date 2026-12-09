<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_donation_antilopay_attempts', function (Blueprint $table): void {
            $table->text('reversal_holds')->nullable();
            $table->unsignedBigInteger('evidence_revision')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('module_donation_antilopay_attempts')->whereNotNull('reversal_holds')->exists()) {
            throw new RuntimeException('Cannot roll back Antilopay reversal evidence.');
        }
        Schema::table('module_donation_antilopay_attempts', function (Blueprint $table): void {
            $table->dropColumn(['reversal_holds', 'evidence_revision']);
        });
    }
};
