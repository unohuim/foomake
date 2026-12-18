<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve the terminal provider reference on the immutable quote. */
    public function up(): void
    {
        Schema::table('iq_checkout_quotes', function (Blueprint $table): void {
            $table->unsignedBigInteger('checkout_closed_at')->nullable();
            $table->string('expired_stripe_checkout_id')->nullable();
        });
    }

    /** Remove the unpaid Checkout outcome fields. */
    public function down(): void
    {
        if (DB::table('iq_checkout_quotes')->whereNotNull('checkout_closed_at')->exists()) {
            throw new RuntimeException('Preserve expired Checkout history before rolling back this migration.');
        }
        Schema::table('iq_checkout_quotes', fn (Blueprint $table) => $table
            ->dropColumn(['checkout_closed_at', 'expired_stripe_checkout_id']));
    }
};
