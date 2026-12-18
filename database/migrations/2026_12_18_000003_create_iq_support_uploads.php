<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Track only bounded upload grants and quarantined byte identities. */
    public function up(): void
    {
        Schema::create('iq_support_uploads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->restrictOnDelete();
            $table->unsignedBigInteger('connection_revision');
            $table->string('request_digest', 64)->unique();
            $table->string('media_type', 10);
            $table->unsignedInteger('size');
            $table->string('sha256', 64);
            $table->unsignedBigInteger('expires_at')->index();
            $table->string('state', 16)->default('pending');
        });
    }

    /** Drop the sandbox grant registry after its test files have been removed. */
    public function down(): void
    {
        Schema::dropIfExists('iq_support_uploads');
    }
};
