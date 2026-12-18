<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Store immutable publisher-authored price drafts, separate from active prices. */
    public function up(): void
    {
        Schema::create('commercial_catalog_price_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_catalog_product_id')
                ->constrained(indexName: 'catalog_drafts_product_fk');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('product_revision');
            $table->unsignedSmallInteger('annual_suggested_discount_bps');
            $table->json('tiers');
            $table->json('warnings');
            $table->timestamp('created_at');

            $table->unique(['commercial_catalog_product_id', 'product_revision'], 'catalog_drafts_product_revision_unique');
        });
    }

    /** Remove unpublished draft pricing. */
    public function down(): void
    {
        Schema::dropIfExists('commercial_catalog_price_drafts');
    }
};
