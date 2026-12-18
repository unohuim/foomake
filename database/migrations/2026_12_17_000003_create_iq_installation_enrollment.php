<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist enrollment, site ownership and credentials independently of a human session. */
    public function up(): void
    {
        Schema::table('iq_human_sessions', function (Blueprint $table): void {
            $table->string('site_url', 2048)->nullable();
            $table->string('sensitive_action', 64)->nullable();
            $table->uuid('sensitive_target')->nullable();
            $table->string('sensitive_digest', 64)->nullable();
            $table->unsignedBigInteger('sensitive_expires_at')->nullable();
            $table->unsignedBigInteger('sensitive_consumed_at')->nullable();
            $table->string('sensitive_idempotency', 64)->nullable();
        });
        Schema::create('iq_installation_enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('human_id');
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('installation_uuid');
            $table->string('site_url', 2048);
            $table->string('environment', 16);
            $table->uuid('network_uuid')->nullable();
            $table->string('child_site_ref', 32)->nullable();
            $table->string('public_key', 44);
            $table->string('nonce', 64);
            $table->unsignedBigInteger('deadline');
            $table->unsignedBigInteger('last_probe_at')->nullable();
            $table->unsignedBigInteger('verified_until')->nullable();
            $table->unsignedBigInteger('consumed_at')->nullable();
            $table->uuid('issued_installation_id')->nullable();
            $table->string('exchange_nonce', 32)->nullable();
        });
        Schema::create('iq_installation_poll_nonces', function (Blueprint $table): void {
            $table->foreignUuid('enrollment_id')->constrained('iq_installation_enrollments')->cascadeOnDelete();
            $table->string('nonce', 32);
            $table->primary(['enrollment_id', 'nonce']);
        });
        Schema::create('iq_installations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('installation_uuid')->unique();
            $table->string('site_digest', 64)->unique();
            $table->string('site_url', 2048);
            $table->string('environment', 16);
            $table->uuid('network_uuid')->nullable();
            $table->string('child_site_ref', 32)->nullable();
            $table->string('public_key', 44);
            $table->string('access_digest', 64)->unique();
            $table->unsignedBigInteger('access_expires_at');
            $table->string('refresh_digest', 64)->unique();
            $table->unsignedBigInteger('refresh_expires_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
        });
        Schema::create('iq_spent_installation_credentials', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->string('request_nonce', 32);
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('request_deadline');
            $table->unsignedBigInteger('replayed_at')->nullable();
        });
        Schema::create('iq_installation_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->unsignedBigInteger('occurred_at');
        });
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->uuid('source_quote_id')->nullable()->unique('commercial_source_quote_unique');
        });
        Schema::create('iq_checkout_quotes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('installation_uuid');
            $table->string('idempotency_digest', 64)->unique();
            $table->string('selection_digest', 64);
            $table->string('price_id', 128);
            $table->string('currency', 3);
            $table->string('interval', 8);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('expires_at');
        });
    }

    /** Remove the standalone enrollment storage. */
    public function down(): void
    {
        Schema::dropIfExists('iq_checkout_quotes');
        Schema::table('commercial_billing_agreements', function (Blueprint $table): void {
            $table->dropUnique('commercial_source_quote_unique');
            $table->dropColumn('source_quote_id');
        });
        Schema::dropIfExists('iq_installation_poll_nonces');
        Schema::dropIfExists('iq_installation_enrollments');
        Schema::dropIfExists('iq_spent_installation_credentials');
        Schema::dropIfExists('iq_installation_audits');
        Schema::dropIfExists('iq_installations');
        Schema::table('iq_human_sessions', fn (Blueprint $table) => $table->dropColumn([
            'site_url', 'sensitive_action', 'sensitive_target', 'sensitive_digest', 'sensitive_expires_at',
            'sensitive_consumed_at', 'sensitive_idempotency',
        ]));
    }
};
