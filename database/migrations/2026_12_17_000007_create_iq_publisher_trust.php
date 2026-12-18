<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist public trust history and a common lock for both signing purposes. */
    public function up(): void
    {
        Schema::create('iq_publisher_trust_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('iq_publisher_trust_state')->insert(['id' => 1]);

        Schema::create('iq_publisher_keysets', function (Blueprint $table): void {
            $table->string('purpose', 16);
            $table->unsignedBigInteger('revision');
            $table->unsignedBigInteger('expires_at');
            $table->text('envelope');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at');
            $table->primary(['purpose', 'revision']);
        });

        Schema::create('iq_publisher_public_keys', function (Blueprint $table): void {
            $table->string('purpose', 16);
            $table->string('kid', 128);
            $table->string('fingerprint', 64)->unique();
            $table->unsignedBigInteger('active_at');
            $table->unsignedBigInteger('retire_at');
            $table->string('status', 16);
            $table->primary(['purpose', 'kid']);
        });
    }

    /** Remove only publisher trust records. */
    public function down(): void
    {
        Schema::dropIfExists('iq_publisher_public_keys');
        Schema::dropIfExists('iq_publisher_keysets');
        Schema::dropIfExists('iq_publisher_trust_state');
    }
};
