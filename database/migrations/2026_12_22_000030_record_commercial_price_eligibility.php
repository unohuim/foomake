<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain the accepted offer separately from the settled subscription generation. */
    public function up(): void
    {
        Schema::table('iq_checkout_quotes', function (Blueprint $table): void {
            $table->string('price_schedule', 16)->nullable();
            $table->unsignedBigInteger('checkout_authorized_at')->nullable();
        });
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->string('price_schedule', 16)->nullable();
        });
        Schema::table('commercial_cutoff_subscriptions', function (Blueprint $table): void {
            $table->string('price_schedule', 16)->nullable();
        });
    }

    /** Retain historical terms when rolling application code back. */
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('iq_checkout_quotes')->whereNotNull('price_schedule')->exists()
            || \Illuminate\Support\Facades\DB::table('commercial_billing_agreements')->whereNotNull('price_schedule')->exists()) {
            throw new RuntimeException('Preserve commercial pricing records when rolling back application code.');
        }
        Schema::table('iq_checkout_quotes', fn (Blueprint $table) => $table->dropColumn(['price_schedule', 'checkout_authorized_at']));
        Schema::table('commercial_billing_agreements', fn (Blueprint $table) => $table->dropColumn('price_schedule'));
        Schema::table('commercial_cutoff_subscriptions', fn (Blueprint $table) => $table->dropColumn('price_schedule'));
    }
};
