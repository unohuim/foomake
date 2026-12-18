<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Pin the execution intent to the original forward update grant. */
    public function up(): void
    {
        Schema::table('iq_private_update_grants', function (Blueprint $table): void {
            $table->string('trigger', 16)->default('manual');
        });
    }

    /** Restore the legacy grant contract. */
    public function down(): void
    {
        Schema::table('iq_private_update_grants', fn (Blueprint $table) => $table->dropColumn('trigger'));
    }
};
