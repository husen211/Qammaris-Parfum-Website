<?php

namespace App\Actions\Orders;

use App\Models\OnlineOrderItem;
use App\Models\ProductExternalIdentity;
use App\Services\QammarisAppClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * STOCK-01 (Owner 2026-12-18): a customer cannot order more than the store has. Stock is Qammaris App's shelf count
 * minus what confirmed Website orders still need: an active order takes goods off the shelf in the App only when it is
 * packed, handed over or its keep is set aside, so until then its quantity is counted here. STOCK-02: a draft checkout
 * whose line the App confirmed may be paid before Konfirmasi, so that line is counted too until the draft is confirmed or
 * cancelled (unpaid ones expire, ORD-15); other drafts are not counted. The count is never shown to the customer.
 *
 * Only products linked to the App are checked. When the switch is off or the App cannot answer, nothing is refused
 * and the order flow stays as before.
 */
class CheckoutStock
{
    public const SHORT = 'short';

    public const SOLD_OUT = 'sold_out';

    public function __construct(private readonly QammarisAppClient $app) {}

    public static function enabled(): bool
    {
        return (bool) config('orders.stock_check');
    }

    /**
     * @param  list<array{id: int, product_id: int, quantity: int}>  $lines  variant ID, product ID and wanted quantity
     * @return array<int, string> variant ID => SHORT (some left) or SOLD_OUT (none left), only for lines above stock
     */
    public function shortages(array $lines): array
    {
        return $this->review($lines)['short'];
    }

    /**
     * STOCK-02 (Owner 2026-12-18): `checked` lists the lines whose stock the App actually answered and that fit; such a
     * line needs no admin stock check before payment, whatever the quantity. Manual products, an App that did not
     * answer, or the switch off leave a line unchecked (2 pcs or more then waits for the admin as before).
     *
     * @param  list<array{id: int, product_id: int, quantity: int}>  $lines
     * @return array{short: array<int, string>, checked: list<int>}
     */
    public function review(array $lines): array
    {
        $none = ['short' => [], 'checked' => []];
        if (! self::enabled() || $lines === []) {
            return $none;
        }
        $productIds = array_values(array_unique(array_map(fn ($line) => (int) $line['product_id'], $lines)));
        $uuidOf = ProductExternalIdentity::query()
            ->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)
            ->whereIn('product_id', $productIds)
            ->pluck('external_product_id', 'product_id')
            ->map(fn ($uuid) => strtolower((string) $uuid))
            ->all();
        if ($uuidOf === []) {
            return $none;
        }

        try {
            // The App answers at most 50 ids per request; a bigger cart is asked in parts.
            $stock = [];
            foreach (array_chunk(array_values(array_unique($uuidOf)), 50) as $part) {
                $stock += $this->app->stock($part);
            }
        } catch (RuntimeException $error) {
            Log::warning('checkout_stock_unavailable', ['reason' => $error->getMessage()]);

            return $none;
        }

        $wanted = [];
        foreach ($lines as $line) {
            if ($uuid = $uuidOf[(int) $line['product_id']] ?? null) {
                $wanted[$uuid] = ($wanted[$uuid] ?? 0) + (int) $line['quantity'];
            }
        }
        $held = $this->heldByOrders($uuidOf);

        $short = $checked = [];
        foreach ($lines as $line) {
            $uuid = $uuidOf[(int) $line['product_id']] ?? null;
            $onShelf = $uuid === null ? null : ($stock[$uuid] ?? null);
            if ($onShelf === null) {
                continue;
            }
            $free = $onShelf - ($held[$uuid] ?? 0);
            if ($wanted[$uuid] > $free) {
                $short[(int) $line['id']] = $free > 0 ? self::SHORT : self::SOLD_OUT;
            } else {
                $checked[] = (int) $line['id'];
            }
        }

        return ['short' => $short, 'checked' => $checked];
    }

    /**
     * Quantities of confirmed orders whose goods are still on the App shelf, plus App-confirmed lines of draft checkouts
     * (payable before Konfirmasi, STOCK-02), per App UUID. An unpaid draft holds only within the ORD-15 payment window
     * from its creation (48 hours if that is off), so one nobody pays or confirms cannot block the product forever.
     *
     * @param  array<int, string>  $uuidOf  Website product ID => App UUID
     * @return array<string, int>
     */
    private function heldByOrders(array $uuidOf): array
    {
        $rows = OnlineOrderItem::query()
            ->join('online_orders', 'online_orders.id', '=', 'online_order_items.online_order_id')
            ->whereIn('online_order_items.product_id', array_keys($uuidOf))
            ->where(fn ($query) => $query->where('online_orders.lifecycle', 'active')
                ->orWhere(fn ($draft) => $draft->where('online_orders.lifecycle', 'draft')->where('online_order_items.stock_checked', true)
                    ->where(fn ($window) => $window->where('online_orders.payment_status', '!=', 'unpaid')
                        ->orWhere('online_orders.created_at', '>=', now()->subHours((int) config('orders.unpaid_cancel_hours') ?: 48)))))
            ->where(fn ($query) => $query->whereNull('online_orders.preparation_status')->orWhere('online_orders.preparation_status', '!=', 'packed'))
            ->where(fn ($query) => $query->whereNull('online_orders.handover_status')->orWhere('online_orders.handover_status', '!=', 'handed_over'))
            // A keep whose goods staff set aside is already off the App shelf (App rule websiteKeepSetAside).
            ->where(fn ($query) => $query->whereNull('online_orders.keep_stock_confirmed_at')
                ->orWhereNotIn('online_orders.keep_status', ['active', 'converted'])
                ->orWhereNull('online_orders.keep_status'))
            ->groupBy('online_order_items.product_id')
            ->selectRaw('online_order_items.product_id, SUM(online_order_items.quantity) as quantity')
            ->pluck('quantity', 'online_order_items.product_id');

        $held = [];
        foreach ($rows as $productId => $quantity) {
            $uuid = $uuidOf[(int) $productId];
            $held[$uuid] = ($held[$uuid] ?? 0) + (int) $quantity;
        }

        return $held;
    }
}
