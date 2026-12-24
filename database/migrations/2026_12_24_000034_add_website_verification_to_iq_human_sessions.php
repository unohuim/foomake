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
            $table->string('website_token_digest', 64)->nullable()->unique();
            $table->string('website_email_digest', 64)->nullable();
            $table->unsignedBigInteger('website_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('iq_human_sessions', function (Blueprint $table): void {
            $table->dropUnique(['website_token_digest']);
            $table->dropColumn(['website_token_digest', 'website_email_digest', 'website_expires_at']);
        });
    }
};
