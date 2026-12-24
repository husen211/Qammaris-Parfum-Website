<?php

namespace App\Support;

use App\Actions\Products\EvaluateProductPublicationReadiness;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The products of the admin page and of the Owner's assistant: one set of filters, counts and row notes. */
final class ProductList
{
    public const SORTS = ['latest', 'name_asc', 'name_desc'];

    public const PUBLICATIONS = [Product::PUBLICATION_DRAFT, Product::PUBLICATION_PUBLISHED, Product::PUBLICATION_ARCHIVED, 'check'];

    public const AVAILABILITIES = [Product::AVAILABILITY_UNKNOWN, Product::AVAILABILITY_AVAILABLE, Product::AVAILABILITY_SOLD_OUT];

    /** CAT-ADMIN-ONE-01: short words for the publish blockers a draft row lists. */
    private const MISSING_LABELS = [
        'name' => 'nama', 'slug' => 'slug', 'brand' => 'merek', 'category' => 'kategori', 'description' => 'deskripsi',
        'gender' => 'peruntukan', 'offer' => 'ukuran & harga', 'volume' => 'ukuran & harga', 'price' => 'ukuran & harga',
        'primary_image' => 'foto', 'primary_image_file' => 'foto',
    ];

    public function __construct(private EvaluateProductPublicationReadiness $readiness) {}

    /** @param  array{brand_id?: int, availability?: string, publication?: string, search?: string, sort?: string}  $filters */
    public function query(array $filters): Builder
    {
        $query = Product::with(['brand', 'category', 'primaryImage', 'variants', 'externalIdentities']);

        if (isset($filters['brand_id'])) {
            $query->where('brand_id', $filters['brand_id']);
        }
        if (isset($filters['availability'])) {
            $query->effectiveAvailability($filters['availability']);
        }

        match ($filters['publication'] ?? null) {
            'check' => $query->needsAppCheck(),
            // Archived products only appear under their own tab, so retired duplicates stop cluttering the list.
            null => $query->where('publication_status', '!=', Product::PUBLICATION_ARCHIVED),
            default => $query->where('publication_status', $filters['publication']),
        };

        $sort = $filters['sort'] ?? 'latest';
        if (isset($filters['search'])) {
            $query->search($filters['search'], $sort === 'latest');
        }

        return match ($sort) {
            'name_asc' => $query->orderBy('name')->orderBy('id'),
            'name_desc' => $query->orderByDesc('name')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };
    }

    /** @return array{all: int, draft: int, published: int, check: int, archived: int} */
    public function counts(): array
    {
        return [
            'all' => Product::where('publication_status', '!=', Product::PUBLICATION_ARCHIVED)->count(),
            'draft' => Product::where('publication_status', Product::PUBLICATION_DRAFT)->count(),
            'published' => Product::where('publication_status', Product::PUBLICATION_PUBLISHED)->count(),
            'check' => Product::needsAppCheck()->count(),
            'archived' => Product::where('publication_status', Product::PUBLICATION_ARCHIVED)->count(),
        ];
    }

    /** @return Collection<int, array{from_app: bool, check: ?string, missing: list<string>}> keyed by product id */
    public function notes(Collection $products): Collection
    {
        $blockers = $this->readiness->forReview($products->where('publication_status', Product::PUBLICATION_DRAFT));

        return $products->mapWithKeys(fn (Product $product) => [$product->id => $this->note($product, $blockers->get($product->id) ?? [])]);
    }

    private function note(Product $product, array $blockers): array
    {
        $fromApp = $product->externalIdentities->contains('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP);
        $check = null;
        // Same conditions as Product::scopeNeedsAppCheck.
        if ($fromApp && $product->publication_status !== Product::PUBLICATION_ARCHIVED) {
            if ($product->qammaris_app_hidden) {
                $check = 'Disembunyikan di aplikasi';
            } elseif (! $product->variants->contains(fn ($offer) => $offer->is_active && (float) $offer->price > 0)) {
                $check = (float) $product->base_price > 0 ? 'Ukuran belum diisi' : 'Harga belum ada di aplikasi';
            }
        }

        return [
            'from_app' => $fromApp,
            'check' => $check,
            'missing' => array_values(array_unique(array_map(fn ($key) => self::MISSING_LABELS[$key] ?? $key, array_keys($blockers)))),
        ];
    }
}
