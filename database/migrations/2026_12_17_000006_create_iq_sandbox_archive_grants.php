<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store expiring browser grants without retaining usable download URLs. */
    public function up(): void
    {
        Schema::create('iq_sandbox_archive_grants', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->uuid('human_id');
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->unsignedBigInteger('connection_revision');
            $table->string('release_id', 128);
            $table->string('artifact_sha256', 64);
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    /** Remove sandbox grants without touching any licenses or paid assignments. */
    public function down(): void
    {
        Schema::dropIfExists('iq_sandbox_archive_grants');
    }
};
