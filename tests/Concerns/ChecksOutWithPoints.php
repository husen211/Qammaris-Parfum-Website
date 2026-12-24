<?php

namespace Tests\Concerns;

use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Models\OnlineOrder;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\OrderActor;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** MEMBER-03: website checkouts (goods Rp400.000) of a member who proved their number, against the fake App. */
trait ChecksOutWithPoints
{
    use BuildsV2Orders, FakesMemberApp;

    protected User $staff;

    protected function setUpPointsCheckout(): void
    {
        $this->withoutVite();
        Queue::fake();
        config([
            'orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.website_checkout' => true, 'orders.shipping_quotes.enabled' => true,
            'admin_push.vapid.public_key' => 'synthetic', 'admin_push.vapid.private_key' => 'synthetic',
        ]);
        $this->fakeMemberApp();
        $this->balance = 2000;
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER, 'name' => 'UJI Staf Order'])->fresh();
    }

    /** @return array{0: OnlineOrder, 1: string, 2: bool, 3: ?string} the action's own answer */
    protected function checkout(?array $member, array $details = [], ?string $key = null): array
    {
        $lines = ProductVariant::findMany(array_keys($this->orderLines()))
            ->mapWithKeys(fn (ProductVariant $variant) => [$variant->id => ['quantity' => $this->orderLines[$variant->id], 'price' => (string) $variant->price, 'stock_checked' => true]])->all();

        return app(CreateOnlineOrder::class)->fromWebsiteCheckout($lines, $details + [
            'customer_name' => 'UJI Member Sintetis', 'customer_phone' => self::PHONE, 'buyer_phone' => null, 'fulfillment' => 'pickup',
            'packaging' => 'no_paperbag', 'payment_preference' => 'transfer', 'member' => $member,
        ], $key ?? (string) Str::uuid());
    }

    /** What the checkout hands over once the code proved the number. @param  list<string>  $vouchers */
    protected function member(int $points, array $vouchers, int $discount, ?string $name = 'UJI Member Sintetis'): array
    {
        return ['phone' => self::MEMBER, 'name' => $name, 'points' => $points, 'voucher_ids' => $vouchers, 'discount' => $discount];
    }

    /** An order whose points the App took without saying so. @return array{0: OnlineOrder, 1: string, 2: bool, 3: ?string} */
    protected function unanswered(array $details = []): array
    {
        $this->fail = 'timeout';

        return $this->checkout($this->member(120, [self::TIER], 80000), $details);
    }

    /** An order points paid for completely, so no way to pay was chosen. */
    protected function paidWithPoints(array $details = []): OnlineOrder
    {
        return $this->checkout($this->member(1600, [], 400000), $details + ['payment_preference' => null])[0]->fresh();
    }

    protected function confirm(OnlineOrder $order): OnlineOrder
    {
        return app(OnlineOrderFulfillment::class)->confirmWebsiteOrder($order, $order->revision, OrderActor::user($this->staff));
    }

    protected function pack(OnlineOrder $order): OnlineOrder
    {
        return app(OnlineOrderFulfillment::class)->pack($order, $order->revision, OrderActor::user($this->staff), $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
    }
}
