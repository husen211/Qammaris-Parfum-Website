<?php

namespace App\Support\OwnerApi;

use App\Actions\Products\EvaluateProductPublicationReadiness;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\ProductImage;
use App\Support\CatalogAvailability;
use App\Support\ProductList;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** OWNER-API-01: a catalog product as the admin pages show it. A field that can be changed is named as the change names it. */
final class ProductData
{
    public function __construct(private ProductList $list, private EvaluateProductPublicationReadiness $readiness) {}

    /** @param  Collection<int, Product>  $products */
    public function rows(Collection $products): array
    {
        $products->loadMissing(['brand', 'category', 'variants', 'images', 'externalIdentities']);
        $notes = $this->list->notes($products);
        $orderable = Product::query()->orderableByAdmin()->whereKey($products->modelKeys())->pluck('id');

        return $products->map(function (Product $product) use ($notes, $orderable): array {
            $offer = $product->variants->firstWhere('is_active', true);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'brand' => $product->brand?->name,
                'category' => $product->category?->name,
                'size_ml' => $offer?->volume,
                'price' => OwnerApi::rupiah($product->cheapest_price),
                'compare_at_price' => OwnerApi::rupiah($product->compare_at_price),
                'publication' => $product->publication_status,
                'availability' => CatalogAvailability::label($product),
                'photo_count' => $product->images->count(),
                // What an order line names; nothing while the product cannot be ordered.
                'variant_id' => $offer !== null && (float) $offer->price > 0 && $orderable->contains($product->id) ? $offer->id : null,
            ] + $notes[$product->id];
        })->all();
    }

    public function detail(Product $product): array
    {
        [$row] = $this->rows($product->newCollection([$product]));
        $offer = $product->variants->firstWhere('is_active', true) ?? $product->variants->first();

        return $row + $product->only(['brand_id', 'category_id', 'gender', 'description', 'is_best_seller', 'availability_status']) + self::notes($product) + [
            'sku' => $offer?->sku,
            'photos' => $product->images->map(fn (ProductImage $image) => ['id' => $image->id, 'primary' => $image->is_primary, 'url' => url($image->image_url)])->values()->all(),
            // Empty when it can be published, or when a published product has everything.
            'blockers' => array_values($this->readiness->handle($product)),
            'app' => $this->app($product),
            'published_at' => OwnerApi::time($product->published_at),
            'updated_at' => OwnerApi::time($product->updated_at),
            'links' => [
                'website' => $product->isPubliclyVisible() ? route('products.show', $product) : null,
                'admin' => route('admin.products.edit', $product->id),
            ],
        ];
    }

    public function changed(Product $product, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'product' => $this->detail($product->fresh())], $status);
    }

    /** @return array{top_notes: string, middle_notes: string, base_notes: string} the comma lists of the admin form */
    public static function notes(Product $product): array
    {
        $notes = (array) ($product->fragrance_notes ?? []);

        return collect(['top', 'middle', 'base'])
            ->mapWithKeys(fn (string $part) => [$part.'_notes' => implode(', ', (array) ($notes[$part] ?? []))])->all();
    }

    /** The Qammaris App product this one follows for its price and availability. */
    private function app(Product $product): ?array
    {
        $id = $product->externalIdentities->firstWhere('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)?->external_product_id;
        if ($id === null) {
            return null;
        }
        $snapshot = DB::table('qammaris_app_products')->where('id', $id)->value('snapshot');
        $source = $snapshot === null ? [] : json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        $syncedAt = DB::table('qammaris_app_sync_states')->where('id', 'products')->value('last_synced_at');

        return [
            'product_id' => $id,
            'name' => $source['name'] ?? null,
            'price' => $source['price'] ?? null,
            'hidden' => (bool) $product->qammaris_app_hidden,
            'synced_at' => $syncedAt === null ? null : OwnerApi::time(Carbon::parse($syncedAt)),
        ];
    }
}
