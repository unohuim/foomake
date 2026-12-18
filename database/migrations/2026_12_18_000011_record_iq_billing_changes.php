<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist immutable merchant previews and the provider operation serving each approval. */
    public function up(): void
    {
        Schema::create('iq_billing_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('agreement_id')->constrained('commercial_billing_agreements')->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->restrictOnDelete();
            $table->unsignedBigInteger('connection_revision');
            $table->string('request_digest', 64)->unique();
            $table->string('input_digest', 64);
            $table->string('confirmation_digest', 64)->nullable();
            $table->json('terms');
            $table->json('financials');
            $table->unsignedBigInteger('proration_at');
            $table->unsignedBigInteger('effective_at')->nullable();
            $table->unsignedBigInteger('expires_at');
            $table->string('stripe_invoice_id', 128)->nullable()->unique();
            $table->string('stripe_schedule_id', 128)->nullable()->unique();
            $table->string('state', 24)->default('quote');
            $table->index(['agreement_id', 'state']);
            $table->index(['state', 'id']);
        });
    }

    /** Drop sandbox change previews and reconciliation evidence. */
    public function down(): void
    {
        Schema::dropIfExists('iq_billing_changes');
    }
};
