<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_donation_antilopay_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('preparation_id')->unique()->constrained('module_donation_payment_preparations')->restrictOnDelete();
            $table->uuid('order_uuid')->unique();
            $table->string('project_id', 128);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 24);
            $table->string('payment_id', 128)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('remote_status', 24)->nullable();
            $table->unsignedBigInteger('remote_amount_minor')->nullable();
            $table->unsignedBigInteger('remote_fee_minor')->nullable();
            $table->timestamp('checkout_until');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('module_donation_antilopay_attempts') && DB::table('module_donation_antilopay_attempts')->exists()) {
            throw new RuntimeException('Cannot roll back Antilopay payment evidence.');
        }
        Schema::dropIfExists('module_donation_antilopay_attempts');
    }
};
