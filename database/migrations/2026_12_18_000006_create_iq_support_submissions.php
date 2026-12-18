<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain a sandbox submission and its scoped private attachments together. */
    public function up(): void
    {
        Schema::create('iq_support_submissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('product_id', 128);
            $table->text('subject');
            $table->text('description');
            $table->string('request_digest', 64)->unique();
            $table->string('input_digest', 64);
            $table->unsignedBigInteger('received_at');
            $table->unsignedBigInteger('retain_until')->index();
        });
        Schema::table('iq_support_uploads', function (Blueprint $table): void {
            $table->foreignUuid('submission_id')->nullable()->constrained('iq_support_submissions')->restrictOnDelete();
            $table->unsignedBigInteger('retain_until')->nullable()->index();
        });
    }

    /** Drop sandbox support records after removing their private fixtures. */
    public function down(): void
    {
        Schema::table('iq_support_uploads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('submission_id');
            $table->dropColumn('retain_until');
        });
        Schema::dropIfExists('iq_support_submissions');
    }
};
