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
     * Quantities of confirmed orders whose goods are still on the App shelf, per App UUID, plus STOCK-02 drafts that may
     * be paid before Konfirmasi (see draftHolds), so a second customer is not offered the same bottles.
     *
     * @param  array<int, string>  $uuidOf  Website product ID => App UUID
     * @return array<string, int>
     */
    private function heldByOrders(array $uuidOf): array
    {
        $productIds = array_keys($uuidOf);
        $rows = OnlineOrderItem::query()
            ->join('online_orders', 'online_orders.id', '=', 'online_order_items.online_order_id')
            ->whereIn('online_order_items.product_id', $productIds)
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
        if (! $draft->items->contains(fn (OnlineOrderItem $item) => $item->stock_checked) && ! $draft->customerCanPay()) {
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
