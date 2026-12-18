<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain the GitHub run and exact source revision of automated candidates. */
    public function up(): void
    {
        Schema::table('iq_publisher_releases', function (Blueprint $table): void {
            $table->string('source_commit', 40)->nullable();
            $table->string('source_run', 255)->nullable();
        });
    }

    /** Remove only the automated candidate source references. */
    public function down(): void
    {
        Schema::table('iq_publisher_releases', fn (Blueprint $table) => $table->dropColumn(['source_commit', 'source_run']));
    }
};
