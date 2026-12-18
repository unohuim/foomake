<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An immutable, unpublished price book revision.
 */
final class CommercialCatalogPriceDraft extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'created_by_user_id', 'product_revision', 'annual_suggested_discount_bps', 'tiers', 'warnings',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tiers' => 'array', 'warnings' => 'array'];
    }
}
