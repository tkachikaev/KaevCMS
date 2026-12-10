<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_donation_betatransfer_admin_tests', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 38)->unique();
            $table->unsignedBigInteger('admin_id')->index();
            $table->char('merchant_key_hash', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->unsignedTinyInteger('currency_exponent');
            $table->string('payment_id', 32)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('api_status', 32);
            $table->string('remote_status', 32)->nullable();
            $table->unsignedBigInteger('reported_amount_minor')->nullable();
            $table->unsignedBigInteger('reported_paid_minor')->nullable();
            $table->unsignedBigInteger('reported_order_minor')->nullable();
            $table->char('reported_currency_code', 3)->nullable();
            $table->string('reported_amount_raw', 40)->nullable();
            $table->string('reported_paid_raw', 40)->nullable();
            $table->string('reported_order_raw', 40)->nullable();
            $table->boolean('reference_confirmed')->default(false);
            $table->string('webhook_status', 24)->nullable();
            $table->timestamp('webhook_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('evidence_revision')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['merchant_key_hash', 'api_status'], 'donation_betatransfer_test_state');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('module_donation_betatransfer_admin_tests') && DB::table('module_donation_betatransfer_admin_tests')->exists()) {
            throw new RuntimeException('Cannot roll back BetaTransfer test payment evidence.');
        }
        Schema::dropIfExists('module_donation_betatransfer_admin_tests');
    }
};
