<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Preserve the first proved failure of the currently unpaid renewal. */
    public function up(): void
    {
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->string('renewal_failure_invoice_id')->nullable();
            $table->unsignedBigInteger('renewal_failure_first_at')->nullable();
            $table->unsignedBigInteger('renewal_failure_period_end')->nullable();
        });
    }

    /** Remove the failure projection without changing the paid period. */
    public function down(): void
    {
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->dropColumn(['renewal_failure_invoice_id', 'renewal_failure_first_at', 'renewal_failure_period_end']);
        });
    }
};
