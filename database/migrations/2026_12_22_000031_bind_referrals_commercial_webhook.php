<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store the dedicated commercial endpoint independently of the existing MRP webhook. */
    public function up(): void
    {
        Schema::table('iq_referrals_launch_catalog', function (Blueprint $table): void {
            $table->string('stripe_webhook_endpoint_id', 128)->nullable();
            $table->text('encrypted_stripe_webhook_secret')->nullable();
        });
    }

    /** Protect a live webhook binding from accidental removal during rollback. */
    public function down(): void
    {
        if (DB::table('iq_referrals_launch_catalog')->whereNotNull('stripe_webhook_endpoint_id')->exists()) {
            throw new RuntimeException('Retain the verified commercial Stripe webhook binding.');
        }
        Schema::table('iq_referrals_launch_catalog', function (Blueprint $table): void {
            $table->dropColumn(['stripe_webhook_endpoint_id', 'encrypted_stripe_webhook_secret']);
        });
    }
};
