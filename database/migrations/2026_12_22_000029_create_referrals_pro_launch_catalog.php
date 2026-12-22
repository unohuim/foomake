<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain an immutable approved schedule and its private provider binding. */
    public function up(): void
    {
        Schema::create('iq_referrals_launch_catalog', function (Blueprint $table): void {
            $table->string('revision', 80)->primary();
            $table->string('manifest_digest', 64);
            $table->boolean('founding_enrollment')->default(true);
            $table->foreignId('founding_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('founding_changed_at')->nullable();
            $table->string('seller_id', 100)->nullable();
            $table->string('seller_name', 180)->nullable();
            $table->boolean('seller_charges_enabled')->nullable();
            $table->string('stripe_product_id', 128)->nullable();
            $table->json('stripe_prices')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('prepared_at')->nullable();
        });

        $manifest = file_get_contents(database_path('data/referrals-pro-launch-prices.json'));
        DB::table('iq_referrals_launch_catalog')->insert([
            'revision' => json_decode($manifest, true, flags: JSON_THROW_ON_ERROR)['revision'],
            'manifest_digest' => hash('sha256', $manifest),
        ]);
    }

    /** Protect provider references already attached to an approved schedule. */
    public function down(): void
    {
        if (DB::table('iq_referrals_launch_catalog')->whereNotNull('stripe_product_id')->exists()) {
            throw new RuntimeException('Retain the prepared Stripe Price references when rolling back code.');
        }

        Schema::dropIfExists('iq_referrals_launch_catalog');
    }
};
