<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store the exact tenant-admin action approved through a publisher email link. */
    public function up(): void
    {
        Schema::create('iq_agency_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email_digest', 64);
            $table->string('action', 32);
            $table->uuid('target_id')->nullable();
            $table->unsignedBigInteger('connection_revision')->nullable();
            $table->text('name')->nullable();
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('used_at')->nullable();
        });
    }

    /** Remove the first-party approval records. */
    public function down(): void
    {
        Schema::dropIfExists('iq_agency_approvals');
    }
};
