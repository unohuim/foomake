<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keep the provider credit note and refund tied to one accepted commercial operation. */
    public function up(): void
    {
        Schema::table('iq_billing_changes', function (Blueprint $table): void {
            $table->string('stripe_credit_note_id', 128)->nullable()->unique();
            $table->string('stripe_refund_id', 128)->nullable()->unique();
            $table->unsignedBigInteger('stripe_credit_note_attempted_at')->nullable();
        });
    }

    /** Remove the annual-refund provider references. */
    public function down(): void
    {
        Schema::table('iq_billing_changes', function (Blueprint $table): void {
            $table->dropUnique(['stripe_credit_note_id']);
            $table->dropUnique(['stripe_refund_id']);
            $table->dropColumn(['stripe_credit_note_id', 'stripe_refund_id', 'stripe_credit_note_attempted_at']);
        });
    }
};
