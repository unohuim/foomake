<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist immutable candidates, channel assignments and approvals. */
    public function up(): void
    {
        Schema::create('iq_publisher_releases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('product_id', 128);
            $table->string('version', 32);
            $table->string('sha256', 64);
            $table->unsignedInteger('size');
            $table->json('compatibility');
            $table->text('changelog');
            $table->string('status', 16)->default('candidate');
            $table->unsignedBigInteger('revision')->default(0);
            $table->string('request_digest', 64)->unique();
            $table->string('input_digest', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at');
            $table->timestamp('released_at')->nullable();
            $table->unique(['product_id', 'version']);
        });
        Schema::create('iq_publisher_channels', function (Blueprint $table): void {
            $table->string('product_id', 128);
            $table->string('channel', 16);
            $table->foreignUuid('release_id')->constrained('iq_publisher_releases')->cascadeOnDelete();
            $table->primary(['product_id', 'channel']);
        });
        Schema::create('iq_publisher_release_actions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('release_id')->constrained('iq_publisher_releases')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('request_digest', 64)->unique();
            $table->string('input_digest', 64);
            $table->string('action', 24);
            $table->string('channel', 16)->nullable();
            $table->text('reason');
            $table->string('advisory_ref', 255)->nullable();
            $table->timestamp('occurred_at');
        });
    }

    /** Drop the publisher registry without touching billing. */
    public function down(): void
    {
        Schema::dropIfExists('iq_publisher_release_actions');
        Schema::dropIfExists('iq_publisher_channels');
        Schema::dropIfExists('iq_publisher_releases');
    }
};
