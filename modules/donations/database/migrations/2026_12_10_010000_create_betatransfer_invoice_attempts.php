<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_donation_betatransfer_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('preparation_id')->unique()->constrained('module_donation_payment_preparations')->restrictOnDelete();
            $table->uuid('order_uuid')->unique();
            $table->string('merchant_reference', 64)->unique();
            $table->char('merchant_key_hash', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->unsignedTinyInteger('currency_exponent');
            $table->string('payment_id', 32)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('status', 32);
            $table->string('remote_status', 32)->nullable();
            $table->unsignedBigInteger('reported_amount_minor')->nullable();
            $table->unsignedBigInteger('reported_paid_minor')->nullable();
            $table->unsignedBigInteger('reported_order_minor')->nullable();
            $table->char('reported_currency_code', 3)->nullable();
            $table->string('reported_amount_raw', 40)->nullable();
            $table->string('reported_paid_raw', 40)->nullable();
            $table->string('reported_order_raw', 40)->nullable();
            $table->boolean('reference_confirmed')->default(false);
            $table->text('review_note')->nullable();
            $table->unsignedBigInteger('review_admin_id')->nullable();
            $table->timestamp('review_noted_at')->nullable();
            $table->unsignedBigInteger('evidence_revision')->default(0);
            $table->timestamp('checkout_until');
            $table->timestamps();
            $table->index(['merchant_key_hash', 'status'], 'donation_betatransfer_attempt_state');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('module_donation_betatransfer_attempts') && DB::table('module_donation_betatransfer_attempts')->exists()) {
            throw new RuntimeException('Cannot roll back BetaTransfer payment evidence.');
        }
        Schema::dropIfExists('module_donation_betatransfer_attempts');
    }
};
