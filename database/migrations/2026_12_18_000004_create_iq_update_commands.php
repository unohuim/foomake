<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist an authorized request and its independently scoped site commands. */
    public function up(): void
    {
        Schema::create('iq_update_command_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('request_digest', 64)->unique();
            $table->string('input_digest', 64);
            $table->text('reason');
            $table->unsignedBigInteger('created_at');
        });
        Schema::create('iq_update_commands', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('batch_id')->constrained('iq_update_command_batches')->cascadeOnDelete();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->restrictOnDelete();
            $table->foreignUuid('release_id')->constrained('iq_publisher_releases')->restrictOnDelete();
            $table->unsignedBigInteger('connection_revision');
            $table->unsignedBigInteger('policy_revision');
            $table->string('channel', 16);
            $table->unsignedBigInteger('expires_at');
            $table->string('state', 16)->default('queued');
            $table->string('claim_request', 64)->nullable();
            $table->string('claim_input', 64)->nullable();
            $table->string('source_version', 32)->nullable();
            $table->string('signer_fingerprint', 64)->nullable();
            $table->unsignedBigInteger('claim_expires_at')->nullable();
            $table->text('signed_command')->nullable();
            $table->string('outcome_digest', 64)->nullable();
            $table->string('installed_version', 32)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->unsignedBigInteger('attempted_at')->nullable();
            $table->unique(['batch_id', 'installation_id']);
            $table->unique(['installation_id', 'claim_request']);
            $table->index(['installation_id', 'state', 'expires_at']);
        });
    }

    /** Remove the sandbox command data without modifying product entitlements. */
    public function down(): void
    {
        Schema::dropIfExists('iq_update_commands');
        Schema::dropIfExists('iq_update_command_batches');
    }
};
