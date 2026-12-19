<?php

namespace App\Console\Commands;

use App\Actions\Orders\OnlineOrderFulfillment;
use App\Models\OnlineOrder;
use App\Support\OnlineOrderMoney;
use Illuminate\Console\Command;
use Throwable;

/**
 * ORD-15 (Owner 2026-11-11): an order that can be paid but receives no money within 48 hours is cancelled.
 * The clock starts when the order can first be paid (final total; confirmed, or a website order payable at once);
 * this sweep sets that deadline, clears it when the order stops being payable, and cancels what is overdue.
 * Every unpaid order is visited in id order (a fixed batch let unpayable drafts crowd out new orders, W1). A Website
 * draft that cannot be paid and has seen nothing happen for orders.abandoned_draft_days is cancelled too (Owner 2026-12-19).
 */
class ExpireUnpaidOrders extends Command
{
    protected $signature = 'qammaris:orders:expire-unpaid {--chunk=200}';

    protected $description = 'Set payment deadlines and cancel orders left unpaid past them';

    public function handle(OnlineOrderFulfillment $fulfillment): int
    {
        $hours = (int) config('orders.unpaid_cancel_hours', 48);
        $abandonDays = (int) config('orders.abandoned_draft_days', 7);
        if ($hours <= 0 && $abandonDays <= 0) {
            $this->info('Automatic cancellation is off.');

            return self::SUCCESS;
        }
        $set = $cleared = $cancelled = $abandoned = 0;
        OnlineOrder::query()->where('state_model', OnlineOrder::STATE_V2)
            ->whereIn('lifecycle', ['draft', 'active'])->where('payment_status', 'unpaid')
            ->with('items')->chunkById(max(1, (int) $this->option('chunk')), function ($orders) use ($fulfillment, $hours, $abandonDays, &$set, &$cleared, &$cancelled, &$abandoned): void {
                foreach ($orders as $order) {
                    $payable = self::expirable($order);
                    if ($payable && $hours <= 0) {
                        continue;
                    }
                    if (! $payable) {
                        if ($hours > 0 && $order->payment_due_at !== null) {
                            OnlineOrder::query()->whereKey($order->getKey())->update(['payment_due_at' => null]);
                            $cleared++;
                        }
                        if ($abandonDays > 0 && self::abandoned($order, $abandonDays)) {
                            try {
                                if ($fulfillment->cancelAbandonedDraft($order, $abandonDays)->lifecycle === 'cancelled') {
                                    $abandoned++;
                                }
                            } catch (Throwable $failure) {
                                $this->warn($order->code.': '.$failure->getMessage());
                            }
                        }

                        continue;
                    }
                    if ($order->payment_due_at === null) {
                        // Saved without a revision: a deadline is not a change staff or the App act on.
                        OnlineOrder::query()->whereKey($order->getKey())->update(['payment_due_at' => now()->addHours($hours)]);
                        $set++;

                        continue;
                    }
                    if ($order->payment_due_at->isPast()) {
                        try {
                            if ($fulfillment->expireUnpaid($order, $hours)->lifecycle === 'cancelled') {
                                $cancelled++;
                            }
                        } catch (Throwable $failure) {
                            $this->warn($order->code.': '.$failure->getMessage());
                        }
                    }
                }
            });
        $this->info("Deadlines set {$set}, cleared {$cleared}, cancelled {$cancelled}, abandoned drafts {$abandoned}.");

        return self::SUCCESS;
    }

    /** Can be paid now, has received nothing, is not kept, and nothing has left the store. */
    public static function expirable(OnlineOrder $order): bool
    {
        return $order->customerCanPay() && $order->keep_status !== 'active' && $order->handover_status === 'pending'
            && ! $order->biteshipBusy() && OnlineOrderMoney::totals($order)['received'] === 0;
    }

    /**
     * A Website draft nobody can pay yet (e.g. waiting for ongkir) that received nothing, is not kept, has not left the
     * store, and has had no event (customer or staff change) for $days days.
     */
    public static function abandoned(OnlineOrder $order, int $days): bool
    {
        if ($order->lifecycle !== 'draft' || $order->source !== 'website' || $order->payment_status !== 'unpaid'
            || $order->keep_status === 'active' || $order->handover_status !== 'pending' || $order->biteshipBusy()
            || $order->created_at === null || $order->created_at->gt(now()->subDays($days))
            || OnlineOrderMoney::totals($order)['received'] !== 0) {
            return false;
        }
        $lastEvent = $order->events()->reorder()->max('created_at');

        return $lastEvent === null || now()->subDays($days)->gte($lastEvent);
    }
}
