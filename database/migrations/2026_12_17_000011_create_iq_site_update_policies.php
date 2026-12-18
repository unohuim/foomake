<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Persist an update policy per website and product and its authorized change evidence. */
    public function up(): void
    {
        Schema::create('iq_site_update_policies', function (Blueprint $table): void {
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->string('product_id', 128);
            $table->unsignedBigInteger('revision');
            $table->json('policy');
            $table->primary(['installation_id', 'product_id']);
        });
        Schema::create('iq_site_update_policy_audits', function (Blueprint $table): void {
            $table->uuid('human_id')->primary();
            $table->foreignUuid('installation_id')->constrained('iq_installations')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('product_id', 128);
            $table->string('request_digest', 64);
            $table->json('result');
            $table->timestamp('occurred_at');
        });
        Schema::table('iq_private_update_grants', function (Blueprint $table): void {
            $table->unsignedBigInteger('policy_revision')->default(0);
            $table->string('channel', 16)->default('stable');
        });
    }

    /** Leave release binaries and paid allocations intact when removing this feature. */
    public function down(): void
    {
        Schema::table('iq_private_update_grants', fn (Blueprint $table) => $table->dropColumn(['policy_revision', 'channel']));
        Schema::dropIfExists('iq_site_update_policy_audits');
        Schema::dropIfExists('iq_site_update_policies');
    }
};
