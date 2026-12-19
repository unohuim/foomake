<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Install a dated public snapshot without depending on external HTTP during deployment. */
    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $snapshot = json_decode(file_get_contents(database_path('data/foomake-wordpress-bootstrap.json')), true, flags: JSON_THROW_ON_ERROR);
        $observed = Carbon::parse($snapshot['collectedAt'])->utc();
        DB::transaction(function () use ($snapshot, $observed): void {
            foreach ($snapshot['products'] as $product) {
                foreach (['images', 'features', 'editions'] as $field) {
                    $product[$field] = json_encode($product[$field], JSON_THROW_ON_ERROR);
                }
                DB::table('commercial_catalog_products')->insertOrIgnore([
                    ...$product,
                    'created_at' => $observed,
                    'updated_at' => $observed,
                ]);
            }

            $feeds = [];
            foreach (['listing', 'totals', 'distribution', 'search'] as $kind) {
                $feeds[] = [$kind, $observed->toDateString(), $snapshot[$kind]];
            }
            foreach ($snapshot['downloads'] as $date => $count) {
                $feeds[] = ['downloads', $date, ['count' => $count]];
            }

            foreach ($feeds as [$kind, $date, $payload]) {
                DB::table('iq_wordpress_directory_observations')->insertOrIgnore([
                    'plugin_slug' => $snapshot['plugin'],
                    'kind' => $kind,
                    'observed_on' => $date,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'collected_at' => $observed,
                ]);
            }

            DB::table('iq_wordpress_directory_observations')->insertOrIgnore([
                'plugin_slug' => '_publisher',
                'kind' => 'sync-bootstrap',
                'observed_on' => $observed->toDateString(),
                'payload' => json_encode(['source' => 'bootstrap', 'failures' => [], 'plugins' => 1], JSON_THROW_ON_ERROR),
                'collected_at' => $observed,
            ]);
        });
    }

    /** Keep catalog and verified observations across deployment rollbacks. */
    public function down(): void
    {
    }
};
