<?php

namespace App\Console\Commands;

use App\Actions\Orders\MemberRedemptions;
use App\Exceptions\MemberRedemptionUnanswered;
use App\Models\OnlineOrder;
use Illuminate\Console\Command;
use Throwable;

/**
 * MEMBER-03: asks Qammaris App again about the points and vouchers of website checkouts it gave no answer for, so an order
 * goes on by itself also when its customer closed the page. What staff asked for stays theirs to repeat.
 */
class SettleMemberPoints extends Command
{
    protected $signature = 'qammaris:orders:settle-member-points {--limit=20}';

    protected $description = 'Repeat unanswered member point requests of website checkouts';

    public function handle(MemberRedemptions $redemptions): int
    {
        $settled = 0;
        // In no fixed order, so one order the App cannot answer for never keeps the others waiting.
        $orders = OnlineOrder::query()->where('state_model', OnlineOrder::STATE_V2)->whereIn('lifecycle', MemberRedemptions::OPEN_LIFECYCLES)
            ->where('member_redemption_pending->source', 'customer')->inRandomOrder()->limit(max(1, (int) $this->option('limit')))->get();
        foreach ($orders as $order) {
            try {
                [$order] = $redemptions->settleForCustomer($order);
                $settled += (int) ($order->member_redemption_pending === null);
            } catch (MemberRedemptionUnanswered) {
                $this->warn('Qammaris App did not answer.');
                break;
            } catch (Throwable $failure) {
                $this->warn($order->code.': '.$failure->getMessage());
            }
        }
        $this->info("Settled {$settled} of {$orders->count()} request(s).");

        return self::SUCCESS;
    }
}
