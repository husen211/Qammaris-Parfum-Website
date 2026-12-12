<?php

namespace App\Support;

use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * UI-FIT-01: the cart lives in the session, which ends after SESSION_LIFETIME minutes without a visit; the browser then
 * drops the session cookie and a customer who comes back (or presses "Pesan" on an old checkout) finds an empty cart.
 * A small encrypted cookie keeps only variant id => quantity for a week, so the cart comes back in a new session.
 * Prices, names and availability are always read again from the catalog; nothing else about the customer is kept.
 */
class CartBackup
{
    public const COOKIE = 'qammaris_cart';

    public const DAYS = 7;

    public const MAX_LINES = 50;

    /** variant id => quantity from the backup cookie, only well-formed entries (1..99, at most 50 lines). */
    public static function stored(Request $request): array
    {
        $decoded = json_decode((string) $request->cookies->get(self::COOKIE, ''), true);
        if (! is_array($decoded)) {
            return [];
        }
        $lines = [];
        foreach (array_slice($decoded, 0, self::MAX_LINES, true) as $id => $quantity) {
            $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
            if ($id !== false && $quantity !== false) {
                $lines[$id] = $quantity;
            }
        }

        return $lines;
    }

    /**
     * variant id => quantity of a session cart, the form kept in the cookie. Same limits as stored(), so a cart the
     * cookie cannot hold whole does not rewrite the cookie on every response.
     */
    public static function compact(array $cart): array
    {
        $lines = [];
        foreach ($cart as $key => $item) {
            if (is_array($item) && isset($item['quantity'])) {
                $id = (int) ($item['variant_id'] ?? $key);
                $quantity = (int) $item['quantity'];
                if ($id >= 1 && $quantity >= 1 && $quantity <= 99) {
                    $lines[$id] = $quantity;
                }
            }
        }
        ksort($lines);

        return array_slice($lines, 0, self::MAX_LINES, true);
    }

    /**
     * Session cart entries for the stored lines, only for variants that can still be put in the cart (active, on a
     * published product). Same shape as CartController::add().
     */
    public static function restore(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $cart = [];
        $variants = ProductVariant::with(['product.brand', 'product.primaryImage'])
            ->active()
            ->whereHas('product', fn ($query) => $query->published())
            ->whereIn('id', array_keys($lines))
            ->get();
        foreach ($variants as $variant) {
            $cart[$variant->id] = self::entry($variant, $lines[$variant->id]);
        }

        return $cart;
    }

    public static function entry(ProductVariant $variant, int $quantity): array
    {
        return [
            'variant_id' => $variant->id,
            'product_id' => $variant->product_id,
            'product_name' => $variant->product->name,
            'slug' => $variant->product->slug,
            'brand_name' => $variant->product->brand?->name ?? 'Brand belum diisi',
            'volume' => $variant->volume,
            'price' => $variant->price,
            'quantity' => $quantity,
            'image' => $variant->product->primaryImage?->image_url ?? asset('images/product-placeholder.svg'),
        ];
    }

    public static function cookie(array $lines): Cookie
    {
        return $lines === []
            ? cookie()->forget(self::COOKIE)
            : cookie(self::COOKIE, json_encode($lines), self::DAYS * 24 * 60, null, null, null, true, false, 'lax');
    }
}
