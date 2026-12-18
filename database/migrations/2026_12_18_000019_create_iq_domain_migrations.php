<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist distinct website and installation revisions and bounded migration access. */
    public function up(): void
    {
        Schema::table('iq_installations', function (Blueprint $table): void {
            $table->unsignedBigInteger('website_revision')->nullable();
        });
        Schema::create('iq_domain_migrations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('source_id');
            $table->unsignedBigInteger('started_by');
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->uuid('destination_id');
            $table->text('old_site_url');
            $table->text('new_site_url');
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('ended_at')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->json('product_ids');
            $table->string('request_digest', 64)->unique();
            $table->string('body_digest', 64);
            $table->string('end_digest', 64)->nullable();
            $table->index(['tenant_id', 'source_id', 'expires_at']);
            $table->index(['tenant_id', 'destination_id', 'expires_at']);
        });
        Schema::create('iq_domain_migration_extensions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('migration_id')->constrained('iq_domain_migrations')->cascadeOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('prior_expiry');
            $table->unsignedBigInteger('new_expiry');
            $table->unsignedBigInteger('recorded_at');
            $table->text('reason');
            $table->string('request_digest', 64)->unique();
            $table->string('body_digest', 64);
            $table->json('result');
        });
        Schema::create('iq_domain_migration_products', function (Blueprint $table): void {
            $table->foreignUuid('migration_id')->constrained('iq_domain_migrations')->cascadeOnDelete();
            $table->foreignUuid('agreement_id')->constrained('commercial_billing_agreements')->cascadeOnDelete();
            $table->unsignedBigInteger('destination_revision');
            $table->primary(['migration_id', 'agreement_id']);
        });
    }

    /** Remove the migration authorization ledger only when no prior migration depends on it. */
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('iq_domain_migrations')->exists()) {
            throw new RuntimeException('Reconcile domain migrations before removing the transition ledger.');
        }
        Schema::dropIfExists('iq_domain_migration_products');
        Schema::dropIfExists('iq_domain_migration_extensions');
        Schema::dropIfExists('iq_domain_migrations');
        Schema::table('iq_installations', fn (Blueprint $table) => $table->dropColumn('website_revision'));
    }
};
