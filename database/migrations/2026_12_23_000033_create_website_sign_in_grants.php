<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_sign_in_grants', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->string('purpose', 8);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('email_digest', 64)->nullable();
            $table->uuid('human_session_id')->nullable();
            $table->string('browser_digest', 64)->nullable()->unique();
            $table->text('delivery')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable();
            $table->index(['purpose', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_sign_in_grants');
    }
};
