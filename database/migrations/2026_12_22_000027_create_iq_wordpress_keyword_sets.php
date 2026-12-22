<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store each publisher-managed list separately from its observations. */
    public function up(): void
    {
        Schema::create('iq_wordpress_keyword_sets', function (Blueprint $table): void {
            $table->string('plugin_slug', 100)->primary();
            $table->json('terms');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at');
        });
    }

    /** Remove keyword configuration without changing the collected history. */
    public function down(): void
    {
        Schema::dropIfExists('iq_wordpress_keyword_sets');
    }
};
