<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iq_wordpress_directory_observations', function (Blueprint $table): void {
            $table->string('plugin_slug', 100);
            $table->string('kind', 24);
            $table->date('observed_on');
            $table->json('payload');
            $table->timestamp('collected_at');
            $table->primary(['plugin_slug', 'kind', 'observed_on'], 'iq_wp_directory_observation_key');
            $table->index(['kind', 'observed_on'], 'iq_wp_directory_kind_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iq_wordpress_directory_observations');
    }
};
