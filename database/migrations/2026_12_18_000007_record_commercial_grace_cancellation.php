<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve provider-confirmed grace cancellation separately from voluntary nonrenewal. */
    public function up(): void
    {
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->unsignedBigInteger('renewal_cutoff_canceled_at')->nullable();
            $table->index(['renewal_cutoff_canceled_at', 'renewal_failure_first_at'], 'commercial_grace_cutoff_due_index');
        });
    }

    /** Remove the cancellation marker without changing stored payment or renewal evidence. */
    public function down(): void
    {
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->dropIndex('commercial_grace_cutoff_due_index');
            $table->dropColumn('renewal_cutoff_canceled_at');
        });
    }
};
