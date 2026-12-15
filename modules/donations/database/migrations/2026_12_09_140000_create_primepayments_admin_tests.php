<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_donation_primepayments_admin_tests', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 64)->unique();
            $table->unsignedBigInteger('admin_id')->index();
            $table->string('project_id', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->string('provider_order_id', 20)->nullable()->unique('donation_primepayments_test_order_unique');
            $table->text('checkout_url')->nullable();
            $table->string('api_status', 24);
            $table->string('webhook_status', 24)->nullable();
            $table->timestamp('webhook_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('module_donation_primepayments_admin_tests') && DB::table('module_donation_primepayments_admin_tests')->exists()) {
            throw new RuntimeException('Cannot roll back PrimePayments test payment evidence.');
        }
        Schema::dropIfExists('module_donation_primepayments_admin_tests');
    }
};
