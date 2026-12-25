<?php

namespace App\Models;

use App\Support\Rupiah;
use App\Support\SearchMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Product extends Model
{
    use HasFactory, HasSlug;

    public const PUBLICATION_DRAFT = 'draft';

    public const PUBLICATION_PUBLISHED = 'published';

    public const PUBLICATION_ARCHIVED = 'archived';

    public const AVAILABILITY_UNKNOWN = 'unknown';

    public const AVAILABILITY_AVAILABLE = 'available';

    public const AVAILABILITY_SOLD_OUT = 'sold_out';

    public const AVAILABILITY_FRESH_HOURS = 36;

    protected $fillable = [
        'brand_id',
        'category_id',
        'name',
        'slug',
        'description',
        'base_price',
        'compare_at_price',
        'fragrance_notes',
        'gender',
        'is_best_seller',
        'is_active',
        'publication_status',
        'published_at',
        'archived_at',
        'availability_status',
        'stock_quantity',
        'availability_source',
        'availability_checked_at',
        'view_count',
        'meta_description',
    ];

    protected $casts = [
        'base_price' => 'decimal:2',
        'compare_at_price' => 'decimal:2',
        'app_normal_price' => 'decimal:2',
        'fragrance_notes' => 'array',
        'is_best_seller' => 'boolean',
        'is_active' => 'boolean',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
        'stock_quantity' => 'integer',
        'availability_checked_at' => 'datetime',
        'qammaris_app_hidden' => 'boolean',
        'availability_restock_eta' => 'date',
        'view_count' => 'integer',
    ];

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Relationship: Product belongs to Brand
     */
    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * Relationship: Product belongs to Category
     */
    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Relationship: Product has many Variants
     */
    public function variants()
    {
        return $this->hasMany(ProductVariant::class)->orderBy('volume');
    }

    /**
     * The single active offer used by catalog and cart consumers.
     */
    public function activeOffer()
    {
        return $this->hasOne(ProductVariant::class)->where('is_active', true);
    }

    /**
     * Relationship: Product has many Images
     */
    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    /**
     * Get primary image
     */
    public function primaryImage()
    {
        return $this->hasOne(ProductImage::class)->where('is_primary', true);
    }

    /**
     * Provider-specific identifiers used by imports without replacing the internal ID.
     */
    public function externalIdentities()
    {
        return $this->hasMany(ProductExternalIdentity::class);
    }

    /** The Qammaris App UUID this product holds now (one per product and provider; follows App merges). */
    public function qammarisAppIdentity()
    {
        return $this->hasOne(ProductExternalIdentity::class)->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP);
    }

    /**
     * Accessor: Formatted price in Rupiah
     */
    public function getFormattedPriceAttribute(): ?string
    {
        $price = $this->cheapest_price;

        return $price === null ? null : Rupiah::format($price);
    }

    /**
     * Accessor: Get cheapest variant price
     */
    public function getCheapestPriceAttribute()
    {
        $minPrice = $this->getAttribute('variants_min_price');
        if ($minPrice !== null) {
            return $minPrice;
        }

        if ($this->relationLoaded('variants')) {
            return $this->variants->where('is_active', true)->min('price') ?? $this->base_price;
        }

        return $this->variants()->where('is_active', true)->min('price') ?? $this->base_price;
    }

    /**
     * The price shown struck through beside a selling price, or null: the App's normal price while it discounts the
     * product (APP-DISCOUNT-01), otherwise the Owner's own compare price. Only ever above the selling price.
     */
    public function struckPrice(mixed $sellingPrice): ?string
    {
        foreach ([$this->app_normal_price, $this->compare_at_price] as $price) {
            if ($price !== null && (float) $price > (float) $sellingPrice) {
                return $price;
            }
        }

        return null;
    }

    /**
     * Accessor: Get most expensive variant price
     */
    public function getMostExpensivePriceAttribute()
    {
        $maxPrice = $this->getAttribute('variants_max_price');
        if ($maxPrice !== null) {
            return $maxPrice;
        }

        if ($this->relationLoaded('variants')) {
            return $this->variants->where('is_active', true)->max('price') ?? $this->base_price;
        }

        return $this->variants()->where('is_active', true)->max('price') ?? $this->base_price;
    }

    /**
     * Accessor: Price range display
     */
    public function getPriceRangeAttribute(): string
    {
        $cheapest = $this->cheapest_price;
        $mostExpensive = $this->most_expensive_price;

        if ($cheapest === null || $mostExpensive === null) {
            return 'Harga belum diisi';
        }

        if ($cheapest == $mostExpensive) {
            return Rupiah::format($cheapest);
        }

        return Rupiah::format($cheapest).' - '.Rupiah::format($mostExpensive);
    }

    /**
     * Scope: Active products
     */
    public function scopeActive($query)
    {
        return $this->scopePublished($query);
    }

    /**
     * Public visibility during the compatibility transition.
     */
    public function scopePublished($query)
    {
        return $query
            ->where('publication_status', self::PUBLICATION_PUBLISHED)
            ->where('is_active', true)
            ->where('qammaris_app_hidden', false);
    }

    /**
     * CAT-SOLDOUT-01 (Owner 2026-12-21): sold-out products come after every other product in public lists.
     */
    public function scopeSoldOutLast($query)
    {
        return $query->orderByRaw('CASE WHEN products.availability_status = ? THEN 1 ELSE 0 END', [self::AVAILABILITY_SOLD_OUT]);
    }

    /**
     * ORD-12: admin orders also accept an App draft the App still shows, so a product can be sold before its photo.
     */
    public function scopeOrderableByAdmin($query)
    {
        return $query->where('qammaris_app_hidden', false)->where(fn ($orderable) => $orderable
            ->where(fn ($published) => $published->where('publication_status', self::PUBLICATION_PUBLISHED)->where('is_active', true))
            ->orWhere(fn ($draft) => $draft->where('publication_status', self::PUBLICATION_DRAFT)
                ->whereHas('externalIdentities', fn ($identity) => $identity->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP))));
    }

    /**
     * CAT-ADMIN-ONE-01 "Perlu dicek": an App product the Owner must look at, hidden by the App or not orderable yet.
     */
    public function scopeNeedsAppCheck($query)
    {
        return $query->where('publication_status', '!=', self::PUBLICATION_ARCHIVED)
            ->whereHas('externalIdentities', fn ($identity) => $identity->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP))
            ->where(fn ($check) => $check->where('qammaris_app_hidden', true)
                ->orWhereDoesntHave('activeOffer', fn ($offer) => $offer->where('price', '>', 0)));
    }

    /**
     * Scope: Best sellers
     */
    public function scopeBestSellers($query)
    {
        return $query->where('is_best_seller', true);
    }

    /**
     * Scope: Filter by brand
     */
    public function scopeByBrand($query, $brandId)
    {
        return $query->where('brand_id', $brandId);
    }

    /**
     * Scope: Filter by category
     */
    public function scopeByCategory($query, $categoryId)
    {
        return $query->where('category_id', $categoryId);
    }

    /**
     * Scope: Search products
     */
    public function scopeSearch($query, $term, bool $rank = true)
    {
        $term = SearchMatcher::term($term);
        if ($term === '') {
            return $query;
        }
        $candidates = (clone $query)->reorder()->withoutEagerLoads()->select(['products.id', 'products.name', 'products.brand_id'])
            ->with(['brand:id,name', 'variants:id,product_id,sku,volume,is_active'])->get();

        return SearchMatcher::constrain($query, $term, $candidates,
            fn ($product) => [$product->name, $product->brand?->name, ...$product->variants->where('is_active', true)->map(fn ($variant) => $variant->volume.' ml')->all()],
            fn ($product) => $product->variants->pluck('sku')->all(), $rank);
    }

    /**
     * Increment view count
     */
    public function incrementViewCount()
    {
        $this->increment('view_count');
    }

    public function isPublished(): bool
    {
        return $this->publication_status === self::PUBLICATION_PUBLISHED && $this->is_active;
    }

    public function isPubliclyVisible(): bool
    {
        return $this->isPublished() && ! $this->qammaris_app_hidden;
    }

    public function markArchived(): void
    {
        if ($this->publication_status === self::PUBLICATION_ARCHIVED && ! $this->is_active) {
            return;
        }

        $this->update([
            'publication_status' => self::PUBLICATION_ARCHIVED,
            'archived_at' => now(),
            'is_active' => false,
        ]);
    }

    public function markPublished(): void
    {
        if ($this->publication_status === self::PUBLICATION_PUBLISHED && $this->is_active) {
            return;
        }

        $this->update([
            'publication_status' => self::PUBLICATION_PUBLISHED,
            'published_at' => $this->published_at ?? now(),
            'archived_at' => null,
            'is_active' => true,
        ]);
    }

    public function getEffectiveAvailabilityAttribute(): string
    {
        $status = $this->availability_status ?? self::AVAILABILITY_UNKNOWN;

        if ($status === self::AVAILABILITY_AVAILABLE && $this->availability_source !== 'qammaris_app') {
            if (! $this->availability_checked_at) {
                return self::AVAILABILITY_UNKNOWN;
            }

            if ($this->availability_checked_at->lt(now()->subHours(self::AVAILABILITY_FRESH_HOURS))) {
                return self::AVAILABILITY_UNKNOWN;
            }
        }

        if (! in_array($status, [
            self::AVAILABILITY_UNKNOWN,
            self::AVAILABILITY_AVAILABLE,
            self::AVAILABILITY_SOLD_OUT,
        ], true)) {
            return self::AVAILABILITY_UNKNOWN;
        }

        return $status;
    }

    public function scopeEffectiveAvailability(Builder $query, string $availability): Builder
    {
        if ($availability === self::AVAILABILITY_SOLD_OUT) {
            return $query->where('availability_status', self::AVAILABILITY_SOLD_OUT);
        }

        $threshold = now()->subHours(self::AVAILABILITY_FRESH_HOURS);
        if ($availability === self::AVAILABILITY_AVAILABLE) {
            return $query->where('availability_status', self::AVAILABILITY_AVAILABLE)
                ->where(function (Builder $query) use ($threshold): void {
                    $query->where('availability_source', 'qammaris_app')
                        ->orWhere(function (Builder $query) use ($threshold): void {
                            $query->whereNotNull('availability_checked_at')->where('availability_checked_at', '>=', $threshold);
                        });
                });
        }

        return $query->where(function (Builder $query) use ($threshold): void {
            $query->whereNull('availability_status')
                ->orWhereNotIn('availability_status', [self::AVAILABILITY_AVAILABLE, self::AVAILABILITY_SOLD_OUT])
                ->orWhere(function (Builder $query) use ($threshold): void {
                    $query->where('availability_status', self::AVAILABILITY_AVAILABLE)
                        ->where(function (Builder $query): void {
                            $query->whereNull('availability_source')->orWhere('availability_source', '!=', 'qammaris_app');
                        })
                        ->where(function (Builder $query) use ($threshold): void {
                            $query->whereNull('availability_checked_at')->orWhere('availability_checked_at', '<', $threshold);
                        });
                });
        });
    }
}
