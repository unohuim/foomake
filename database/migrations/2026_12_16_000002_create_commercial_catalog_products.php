<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Create publisher-managed product metadata with revision checks. */
    public function up(): void
    {
        Schema::create('commercial_catalog_products', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 128)->unique();
            $table->string('name');
            $table->text('description');
            $table->string('visibility', 16)->index();
            $table->json('images');
            $table->json('features');
            $table->json('editions');
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });
    }

    /** Remove the catalog table. */
    public function down(): void
    {
        Schema::dropIfExists('commercial_catalog_products');
    }
};
