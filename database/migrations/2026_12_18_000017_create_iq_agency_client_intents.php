<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Bind a proposed client name to the approving identity and installation generation. */
    public function up(): void
    {
        Schema::create('iq_agency_client_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->unsignedBigInteger('connection_revision');
            $table->string('request_digest', 64)->unique();
            $table->text('name');
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('accepted_at')->nullable();
        });
    }

    /** Remove standalone IQ registration intents. */
    public function down(): void
    {
        Schema::dropIfExists('iq_agency_client_intents');
    }
};
