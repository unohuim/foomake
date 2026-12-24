<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A global publisher product, independent of any purchasing tenant.
 */
final class CommercialCatalogProduct extends Model
{
    public const VISIBILITIES = ['draft', 'coming_soon', 'published', 'retired'];

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'description', 'visibility', 'images', 'features', 'editions', 'platforms'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['images' => 'array', 'features' => 'array', 'editions' => 'array', 'platforms' => 'array', 'revision' => 'integer'];
    }

    /** Restrict a query to products authorized for public discovery. */
    #[Scope]
    protected function advertised(Builder $query): void
    {
        $query->whereIn('visibility', ['coming_soon', 'published']);
    }

    /** Get this product's immutable draft price revisions. */
    public function priceDrafts(): HasMany
    {
        return $this->hasMany(CommercialCatalogPriceDraft::class);
    }

    /** Get the latest price draft for the publisher editor. */
    public function latestPriceDraft(): HasOne
    {
        return $this->hasOne(CommercialCatalogPriceDraft::class)->latestOfMany();
    }

    /**
     * Return only approved public metadata.
     *
     * @return array<string, mixed>
     */
    public function catalogEntry(): array
    {
        return [
            'id' => $this->slug,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'visibility' => $this->visibility,
            'images' => $this->images,
            'features' => $this->features,
            'editions' => $this->editions,
            'prices' => [],
        ];
    }
}
