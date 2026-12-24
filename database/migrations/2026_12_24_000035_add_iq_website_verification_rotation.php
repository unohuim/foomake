<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iq_human_sessions', function (Blueprint $table): void {
            $table->boolean('website_rotation_required')->default(false);
            $table->unsignedBigInteger('website_revoked_at')->nullable();
        });

        Schema::create('iq_website_verification_rotations', function (Blueprint $table): void {
            $table->string('spent_digest', 64)->primary();
            $table->foreignUuid('challenge_id')->references('challenge_id')->on('iq_human_sessions')->cascadeOnDelete();
            $table->string('request_digest', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iq_website_verification_rotations');
        Schema::table('iq_human_sessions', fn (Blueprint $table) => $table->dropColumn(['website_rotation_required', 'website_revoked_at']));
    }
};
