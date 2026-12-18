<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Historical invitations retain single-product semantics. Serialize new invitations on the source site row. */
    public function up(): void
    {
        Schema::table('iq_client_handovers', function (Blueprint $table): void {
            $table->json('product_snapshot')->nullable();
            $table->index(['source_tenant_id', 'site_digest', 'expires_at'], 'iq_handover_source_window');
        });
        Schema::table('iq_client_handovers', fn (Blueprint $t) => $t->dropUnique(['source_tenant_id', 'site_digest']));
    }

    /** Do not discard an invitation or transfer journal during rollback. */
    public function down(): void
    {
        if (DB::table('iq_client_handovers')->whereNotNull('product_snapshot')->exists()) {
            throw new RuntimeException('Retain the multi-product handover journal.');
        }
        Schema::table('iq_client_handovers', fn (Blueprint $t) => $t->unique(['source_tenant_id', 'site_digest']));
        Schema::table('iq_client_handovers', function (Blueprint $t): void {
            $t->dropIndex('iq_handover_source_window');
            $t->dropColumn('product_snapshot');
        });
    }
};
