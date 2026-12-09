<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_donation_antilopay_refund_inbox', function (Blueprint $table): void {
            $table->id();
            $table->string('project_id', 128);
            $table->string('payment_id', 128);
            $table->string('refund_id', 128);
            $table->unsignedBigInteger('amount_minor');
            $table->string('notice_status', 24);
            $table->string('state', 16);
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
            // Hashes preserve case-sensitive provider identities under MySQL's
            // case-insensitive default collation and SQLite test databases.
            $table->char('identity_hash', 64)->unique();
            $table->char('payment_scope', 64);
            $table->index(['payment_scope', 'state'], 'donation_antilopay_refund_state');
        });
        Schema::table('module_donation_antilopay_admin_tests', function (Blueprint $table): void {
            $table->string('refund_webhook_status', 24)->nullable();
            $table->timestamp('refund_webhook_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('module_donation_antilopay_refund_inbox')->exists()
            || DB::table('module_donation_antilopay_admin_tests')->whereNotNull('refund_webhook_status')->exists()) {
            throw new RuntimeException('Cannot roll back Antilopay refund notification evidence.');
        }
        Schema::table('module_donation_antilopay_admin_tests', function (Blueprint $table): void {
            $table->dropColumn(['refund_webhook_status', 'refund_webhook_at']);
        });
        Schema::dropIfExists('module_donation_antilopay_refund_inbox');
    }
};
