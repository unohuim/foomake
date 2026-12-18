<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Track the original-invoice reimbursement independently from entitlement. */
    public function up(): void
    {
        Schema::table('commercial_cutoff_payment_exceptions', function (Blueprint $table): void {
            $table->string('disposition', 16)->default('unresolved')->index();
            $table->string('credit_note_id', 128)->nullable()->unique();
            $table->string('refund_id', 128)->nullable()->unique();
            $table->string('reconcile_reason', 48)->nullable();
        });
    }

    /** Drop reimbursement state without erasing the underlying payment evidence. */
    public function down(): void
    {
        Schema::table('commercial_cutoff_payment_exceptions', function (Blueprint $table): void {
            $table->dropIndex(['disposition']);
            $table->dropUnique(['credit_note_id']);
            $table->dropUnique(['refund_id']);
            $table->dropColumn(['disposition', 'credit_note_id', 'refund_id', 'reconcile_reason']);
        });
    }
};
