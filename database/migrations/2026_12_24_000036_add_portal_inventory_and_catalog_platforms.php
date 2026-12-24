<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store merchant-requested observations separately from license assignments. */
    public function up(): void
    {
        Schema::table('iq_installations', function (Blueprint $table): void {
            $table->json('product_inventory')->nullable();
            $table->unsignedBigInteger('product_inventory_observed_at')->nullable();
        });
        Schema::table('commercial_catalog_products', function (Blueprint $table): void {
            $table->json('platforms')->nullable();
        });
    }

    /** Remove the portal metadata introduced by this migration. */
    public function down(): void
    {
        Schema::table('iq_installations', function (Blueprint $table): void {
            $table->dropColumn(['product_inventory', 'product_inventory_observed_at']);
        });
        Schema::table('commercial_catalog_products', function (Blueprint $table): void {
            $table->dropColumn('platforms');
        });
    }
};
