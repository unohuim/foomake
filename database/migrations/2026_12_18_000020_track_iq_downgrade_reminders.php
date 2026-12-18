<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Record which advance reminder window has already been queued for the approved change. */
    public function up(): void
    {
        Schema::table('iq_billing_changes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('downgrade_reminder_stage')->default(0);
        });
    }

    /** Remove the reminder scheduling cursor. */
    public function down(): void
    {
        Schema::table('iq_billing_changes', fn (Blueprint $table) => $table->dropColumn('downgrade_reminder_stage'));
    }
};
