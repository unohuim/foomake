<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('website_activation_pending')->default(false);
        });

        Schema::create('iq_website_account_emails', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('deduplication_key')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->text('site_url');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('requested_at');
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->index(['sent_at', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iq_website_account_emails');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('website_activation_pending');
        });
    }
};
