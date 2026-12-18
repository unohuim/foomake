<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain provider reimbursement references per original invoice on the accepted change. */
    public function up(): void
    {
        Schema::table('iq_billing_changes', function (Blueprint $table): void {
            $table->json('stripe_refund_sources')->nullable();
        });
    }

    /** Remove the per-invoice provider references while retaining the original settlement columns. */
    public function down(): void
    {
        Schema::table('iq_billing_changes', function (Blueprint $table): void {
            $table->dropColumn('stripe_refund_sources');
        });
    }
};
