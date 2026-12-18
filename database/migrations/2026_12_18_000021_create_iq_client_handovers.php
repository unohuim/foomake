<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store independent, time-limited client handovers and bind recipient checkout quotes. */
    public function up(): void
    {
        Schema::create('iq_client_handovers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('source_tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('started_by');
            $table->uuid('site_id');
            $table->uuid('installation_uuid');
            $table->string('site_digest', 64);
            $table->text('site_url');
            $table->uuid('agency_client_id');
            $table->uuid('source_agreement_id');
            $table->uuid('destination_agreement_id')->nullable();
            $table->unsignedBigInteger('recipient_tenant_id')->nullable();
            $table->unsignedBigInteger('recipient_user_id')->nullable();
            $table->text('recipient_email');
            $table->string('recipient_digest', 64);
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('accepted_at')->nullable();
            $table->unsignedBigInteger('checkout_started_at')->nullable();
            $table->unsignedBigInteger('paid_at')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->string('request_digest', 64)->unique();
            $table->string('selection_digest', 64);
            $table->string('acceptance_digest', 64)->nullable();
            $table->json('extensions')->nullable();
            $table->unsignedBigInteger('transition_notified_at')->nullable();
            $table->unsignedBigInteger('expiration_notified_at')->nullable();
            $table->unsignedBigInteger('expiration_queued_at')->nullable();
            $table->unique(['source_tenant_id', 'site_digest']);
            $table->index(['site_id', 'source_tenant_id']);
            $table->index(['expires_at', 'paid_at']);
        });
        Schema::table('iq_checkout_quotes', fn (Blueprint $table) => $table->uuid('handover_id')->nullable());
    }

    /** Preserve a recorded ownership transition on rollback. */
    public function down(): void
    {
        if (DB::table('iq_client_handovers')->exists()) {
            throw new RuntimeException('Reconcile client handovers before removing their ownership ledger.');
        }
        Schema::table('iq_checkout_quotes', fn (Blueprint $table) => $table->dropColumn('handover_id'));
        Schema::dropIfExists('iq_client_handovers');
    }
};
