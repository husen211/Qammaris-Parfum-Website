<?php

namespace App\Actions\Orders;

use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Models\ProductExternalIdentity;
use App\Services\QammarisAppClient;
use App\Support\OnlineOrderMoney;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * STOCK-01 (Owner 2026-12-18): a customer cannot order more than the store has. Stock is Qammaris App's shelf count
 * minus what confirmed Website orders still need: an active order takes goods off the shelf in the App only when it is
 * packed, handed over or its keep is set aside, so until then its quantity is counted here. STOCK-02: a draft with an
 * App-checked line, or one the customer may pay before Konfirmasi, is counted too until it expires; drafts nobody
 * checked are not. The count is never shown to the customer.
 *
 * Only products linked to the App are checked. When the switch is off or the App cannot answer, nothing is refused
 * and the order flow stays as before.
 *
 * Staff orders are never refused (Owner 2026-12-24: the shelf can hold more than the system says); staff only read the
 * App's count beside a quantity above it, see forStaff().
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
        $uuidOf = self::appUuids(array_map(fn ($line) => (int) $line['product_id'], $lines));
        $stock = $this->appStock($uuidOf);
        if ($stock === []) {
            return ['short' => [], 'checked' => []];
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
     * The note "Stok di sistem N" for staff who make or change an order (Owner 2026-12-24). It never refuses anything.
     * `stock` is the App's shelf count, `held` what other Website orders still need from it, and `free` the quantity
     * above which the note shows: goods this order already took off the App shelf stay its own.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{stock: int, held: int, free: int}> product ID => numbers, only products the App answered
     */
    public function forStaff(array $productIds, ?OnlineOrder $order = null): array
    {
        $uuidOf = self::appUuids($productIds);
        $stock = $this->appStock($uuidOf);
        if ($stock === []) {
            return [];
        }
        $held = $this->heldByOrders($uuidOf, $order?->id);

        $numbers = [];
        foreach ($uuidOf as $productId => $uuid) {
            if (($onShelf = $stock[$uuid] ?? null) === null) {
                continue;
            }
            $others = $held[$uuid] ?? 0;
            $own = $order && self::offShelf($order) ? (int) $order->items->where('product_id', $productId)->sum('quantity') : 0;
            $numbers[$productId] = ['stock' => $onShelf, 'held' => $others, 'free' => max(0, $onShelf - $others) + $own];
        }

        return $numbers;
    }

    /**
     * @param  array<int, int>  $productIds
     * @return array<int, string> Website product ID => App UUID; empty while the switch is off
     */
    private static function appUuids(array $productIds): array
    {
        if (! self::enabled() || $productIds === []) {
            return [];
        }

        return ProductExternalIdentity::query()
            ->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)
            ->whereIn('product_id', array_values(array_unique($productIds)))
            ->pluck('external_product_id', 'product_id')
            ->map(fn ($uuid) => strtolower((string) $uuid))
            ->all();
    }

    /**
     * @param  array<int, string>  $uuidOf  Website product ID => App UUID
     * @return array<string, ?int> App UUID => shelf count; empty when nothing is linked or the App cannot answer
     */
    private function appStock(array $uuidOf): array
    {
        $stock = [];
        try {
            // The App answers at most 50 ids per request; a bigger cart is asked in parts.
            foreach (array_chunk(array_values(array_unique($uuidOf)), 50) as $part) {
                $stock += $this->app->stock($part);
            }
        } catch (RuntimeException $error) {
            Log::warning('checkout_stock_unavailable', ['reason' => $error->getMessage()]);

            return [];
        }

        return $stock;
    }

    /** Goods the App already took off its shelf for this order: packed, handed over, or a keep staff set aside. */
    private static function offShelf(OnlineOrder $order): bool
    {
        return $order->preparation_status === 'packed' || $order->handover_status === 'handed_over'
            || ($order->keep_stock_confirmed_at !== null && in_array($order->keep_status, ['active', 'converted'], true));
    }

    /**
     * Quantities of confirmed orders whose goods are still on the App shelf, per App UUID, plus STOCK-02 drafts that may
     * be paid before Konfirmasi (see draftHolds), so a second customer is not offered the same bottles.
     *
     * @param  array<int, string>  $uuidOf  Website product ID => App UUID
     * @param  ?int  $exceptOrderId  the order staff are changing: it does not compete with itself
     * @return array<string, int>
     */
    private function heldByOrders(array $uuidOf, ?int $exceptOrderId = null): array
    {
        $productIds = array_keys($uuidOf);
        $rows = OnlineOrderItem::query()
            ->join('online_orders', 'online_orders.id', '=', 'online_order_items.online_order_id')
            ->whereIn('online_order_items.product_id', $productIds)
            ->when($exceptOrderId, fn ($query) => $query->where('online_orders.id', '!=', $exceptOrderId))
            // Only the current order model: a legacy (ORD-01) order left "active" must not hold bottles forever (W3).
            ->where('online_orders.state_model', OnlineOrder::STATE_V2)
            ->where('online_orders.lifecycle', 'active')
            ->where(fn ($query) => $query->whereNull('online_orders.preparation_status')->orWhere('online_orders.preparation_status', '!=', 'packed'))
            ->where(fn ($query) => $query->whereNull('online_orders.handover_status')->orWhere('online_orders.handover_status', '!=', 'handed_over'))
            // A keep whose goods staff set aside is already off the App shelf (App rule websiteKeepSetAside).
            ->where(fn ($query) => $query->whereNull('online_orders.keep_stock_confirmed_at')
                ->orWhereNotIn('online_orders.keep_status', ['active', 'converted'])
                ->orWhereNull('online_orders.keep_status'))
            ->groupBy('online_order_items.product_id')
            ->selectRaw('online_order_items.product_id, SUM(online_order_items.quantity) as quantity')
            ->pluck('quantity', 'online_order_items.product_id')
            ->map(fn ($quantity) => (int) $quantity)
            ->all();

        // Only drafts that can still hold: money came in, or inside the hold window (see draftHolds).
        [$since, $dueSince] = self::holdWindow();
        $drafts = OnlineOrder::query()->where('state_model', OnlineOrder::STATE_V2)->where('source', 'website')
            ->where('lifecycle', 'draft')->whereHas('items', fn ($items) => $items->whereIn('product_id', $productIds))
            ->when($exceptOrderId, fn ($query) => $query->whereKeyNot($exceptOrderId))
            ->where(fn ($query) => $query->where('payment_status', '!=', 'unpaid')->orWhereHas('payments')
                ->orWhere('created_at', '>=', $since)->orWhere('payment_due_at', '>=', $dueSince))
            ->with('items')->get();
        foreach ($drafts as $draft) {
            if (! self::draftHolds($draft)) {
                continue;
            }
            foreach ($draft->items as $item) {
                if (isset($uuidOf[(int) $item->product_id])) {
                    $rows[(int) $item->product_id] = ($rows[(int) $item->product_id] ?? 0) + (int) $item->quantity;
                }
            }
        }

        $held = [];
        foreach ($rows as $productId => $quantity) {
            $uuid = $uuidOf[(int) $productId];
            $held[$uuid] = ($held[$uuid] ?? 0) + $quantity;
        }

        return $held;
    }

    /**
     * A draft holds its goods while it is paid or keeps money not refunded (until confirmed), or while it has an App-checked line or may be paid:
     * for the ORD-15 window from its creation (48 hours if that is off), or until its ORD-15 deadline plus a margin for
     * the 5-minute sweep that cancels it. So a checked draft still waiting for ongkir keeps its bottles, and a draft
     * nobody pays or confirms cannot block the product for longer than that, even with the sweep off.
     */
    private static function draftHolds(OnlineOrder $draft): bool
    {
        $money = OnlineOrderMoney::totals($draft);
        if ($draft->payment_status === 'paid' || $money['received'] - $money['refunded'] > 0) {
            return true;
        }
        // MEMBER-03: while Qammaris App is still asked about points nobody can pay yet, but the goods wait for this customer.
        if (! $draft->items->contains(fn (OnlineOrderItem $item) => $item->stock_checked) && ! $draft->customerCanPay() && $draft->totalIsCertain()) {
            return false;
        }
        [$since, $dueSince] = self::holdWindow();

        return $draft->created_at->gte($since) || ($draft->payment_due_at !== null && $draft->payment_due_at->gte($dueSince));
    }

    /** @return array{0: Carbon, 1: Carbon} created since, deadline since */
    private static function holdWindow(): array
    {
        $hours = (int) config('orders.unpaid_cancel_hours');

        return [now()->subHours($hours > 0 ? $hours : 48), now()->subMinutes(15)];
    }
}
