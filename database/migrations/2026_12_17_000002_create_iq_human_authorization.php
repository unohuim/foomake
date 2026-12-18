<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Create durable account-level limits, challenges and scoped human sessions. */
    public function up(): void
    {
        Schema::create('iq_auth_accounts', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
        });

        Schema::create('iq_auth_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_digest', 64);
            $table->string('request_key', 64)->unique();
            $table->string('request_digest', 64);
            $table->text('identity');
            $table->uuid('installation_uuid');
            $table->string('verifier_digest', 64);
            $table->string('code_digest', 64);
            $table->unsignedTinyInteger('failures')->default(0);
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('delivered_at')->nullable();
            $table->unsignedBigInteger('proof_expires_at')->nullable();
            $table->string('verification_key', 64)->nullable();
            $table->string('exchange_key', 64)->nullable();
            $table->index(['account_digest', 'issued_at'], 'iq_auth_account_time');
        });

        Schema::create('iq_human_sessions', function (Blueprint $table): void {
            $table->uuid('challenge_id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('installation_uuid');
            $table->string('token_digest', 64)->unique();
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
        });
    }

    /** Remove IQ authorization records in dependency order. */
    public function down(): void
    {
        Schema::dropIfExists('iq_human_sessions');
        Schema::dropIfExists('iq_auth_challenges');
        Schema::dropIfExists('iq_auth_accounts');
    }
};
