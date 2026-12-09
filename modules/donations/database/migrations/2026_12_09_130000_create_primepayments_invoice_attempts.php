<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_donation_primepayments_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('preparation_id')->unique()->constrained('module_donation_payment_preparations')->restrictOnDelete();
            $table->uuid('order_uuid')->unique();
            $table->string('project_id', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 24);
            $table->string('provider_order_id', 20)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->timestamp('checkout_until');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('module_donation_primepayments_attempts') && DB::table('module_donation_primepayments_attempts')->exists()) {
            throw new RuntimeException('Cannot roll back PrimePayments invoice evidence.');
        }
        Schema::dropIfExists('module_donation_primepayments_attempts');
    }
};
