<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Enrich untouched publisher defaults and preserve recorded observations. */
    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $metadata = json_decode(file_get_contents(database_path('data/referrals-pro-catalog-source.json')), true, flags: JSON_THROW_ON_ERROR);
        $history = json_decode(file_get_contents(database_path('data/referrals-directory-keyword-baseline.json')), true, flags: JSON_THROW_ON_ERROR);
        $stamp = Carbon::parse($history['observedAt'])->utc();
        DB::transaction(function () use ($metadata, $history, $stamp): void {
            $product = DB::table('commercial_catalog_products')->where('slug', 'foomake-referrals-pro')->lockForUpdate()->first();
            if ($product && (int) $product->revision === 0) {
                $fields = [];
                if ($product->description === 'Premium edition of Foomake Referrals for WooCommerce.') {
                    $fields['description'] = $metadata['description'];
                }
                foreach (['features', 'images'] as $field) {
                    if (json_decode($product->{$field}, true, flags: JSON_THROW_ON_ERROR) === []) {
                        $fields[$field] = json_encode($metadata[$field], JSON_THROW_ON_ERROR);
                    }
                }
                $editions = json_decode($product->editions, true, flags: JSON_THROW_ON_ERROR);
                foreach ($editions as $index => $edition) {
                    if (($edition['slug'] ?? null) === 'foomake-referrals-pro' && ($edition['distribution'] ?? null) === 'private'
                        && ! isset($edition['compatibility']['free'])) {
                        $editions[$index]['compatibility']['free'] = $metadata['compatibility']['free'];
                        $fields['editions'] = json_encode($editions, JSON_THROW_ON_ERROR);
                    }
                }
                if ($fields !== []) {
                    DB::table('commercial_catalog_products')->where('id', $product->id)->update([
                        ...$fields, 'revision' => $product->revision + 1, 'updated_at' => now('UTC'),
                    ]);
                }
            }

            DB::table('iq_wordpress_directory_observations')->insertOrIgnore([
                'plugin_slug' => $history['slug'], 'kind' => 'search', 'observed_on' => $stamp->toDateString(),
                'payload' => json_encode($history['terms'], JSON_THROW_ON_ERROR), 'collected_at' => $stamp,
            ]);
        }, 3);
    }

    /** Published or edited catalog records remain intact on application rollback. */
    public function down(): void
    {
    }
};
