<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Bind each explicit rollback to its reviewed evidence without changing forward command records. */
    public function up(): void
    {
        Schema::table('iq_update_commands', function (Blueprint $table): void {
            $table->string('rollback_evidence_id', 128)->nullable();
            $table->string('rollback_evidence_digest', 64)->nullable();
        });
    }

    /** Remove unpublished rollback support without touching financial data. */
    public function down(): void
    {
        Schema::table('iq_update_commands', fn (Blueprint $table) => $table->dropColumn([
            'rollback_evidence_id', 'rollback_evidence_digest',
        ]));
    }
};
