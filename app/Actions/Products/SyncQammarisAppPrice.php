<?php

namespace App\Actions\Products;

use App\Models\Product;

class SyncQammarisAppPrice
{
    public function __construct(private SyncSingleOffer $offers, private FillAppDraftOffer $drafts) {}

    public function handle(Product $product, array $source): string
    {
        if ($source['hidden']) {
            return 'hidden_retained';
        }
        $price = $source['price'];
        if (! is_int($price) || $price <= 0 || $price > 99999999) {
            return 'review_invalid_price';
        }
        $offer = $product->variants()->where('is_active', true)->lockForUpdate()->first();
        if (! $offer) {
            if ($this->drafts->fill($product, $source)) {
                return 'synced_new_offer';
            }
            if ($product->publication_status === Product::PUBLICATION_DRAFT && ! $product->variants()->exists()) {
                $product->forceFill(['base_price' => $price, 'app_normal_price' => $source['normal_price'] ?? null])->save();
            }

            return 'review_missing_offer';
        }
        if ((float) $offer->price !== (float) $price || (float) $product->base_price !== (float) $price
            || (float) $product->app_normal_price !== (float) ($source['normal_price'] ?? 0)) {
            $this->offers->handle($product, [
                'id' => $offer->id, 'volume' => $offer->volume, 'price' => $price,
                'stock' => $offer->stock, 'sku' => $offer->sku,
            ]);
        }

        return 'synced';
    }
}
