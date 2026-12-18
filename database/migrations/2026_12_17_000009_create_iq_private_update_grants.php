<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keep updater grants separate from human browser download grants. */
    public function up(): void
    {
        Schema::create('iq_private_update_grants', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->unsignedBigInteger('connection_revision');
            $table->foreignUuid('release_id')->constrained('iq_publisher_releases')->cascadeOnDelete();
            $table->string('key_fingerprint', 64);
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    /** Remove only temporary updater grants. */
    public function down(): void
    {
        Schema::dropIfExists('iq_private_update_grants');
    }
};
