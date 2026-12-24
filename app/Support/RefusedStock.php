<?php

namespace App\Support;

use App\Actions\Orders\CheckoutStock;
use App\Models\Product;

/**
 * STOCK-04 (Owner 2026-12-24): the catalog follows the App's shelf count, so it says Tersedia while other orders already
 * have the last bottle. Only the browser whose cart was refused learns that. For that browser the product page is the
 * sold-out page, with "Kabari saya" instead of a button that would only be refused again, until a bottle is free.
 */
class RefusedStock
{
    private const SESSION_KEY = 'refused_stock';

    public function __construct(private readonly CheckoutStock $stock) {}

    public static function remember(int $productId): void
    {
        session()->put(self::key($productId), true);
    }

    public static function remembered(Product $product): bool
    {
        return session()->has(self::key($product->id));
    }

    /** Asks the App again, so the page follows a bottle that came back. An App that cannot answer changes nothing. */
    public function stillTaken(Product $product): bool
    {
        if (! CheckoutStock::enabled() || ! self::remembered($product)) {
            return false;
        }
        $offer = $product->activeOffer;
        $line = $offer ? [['id' => $offer->id, 'product_id' => $product->id, 'quantity' => 1]] : [];
        if ($offer && in_array($offer->id, $this->stock->review($line)['checked'], true)) {
            session()->forget(self::key($product->id));

            return false;
        }

        return true;
    }

    private static function key(int $productId): string
    {
        return self::SESSION_KEY.'.'.$productId;
    }
}
