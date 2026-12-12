<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Exceptions\InvalidOrderTransition;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\OrderActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * A "Tambahan" makes the order unpaid. Once the goods are handed over (or a Biteship driver is booked and may pick
 * them up) nothing asks for payment again, so the order would sit handed over and unpaid, never Selesai. Same moment
 * Ubah pesanan stops. A discount stays allowed: it is the way to settle damaged goods.
 */
class OrderSurchargeLockTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
    }

    private function adjust(OnlineOrder $order, string $direction, string $amount)
    {
        return $this->actingAs($this->staff)->post(route('admin.orders.v2.adjustments', $order), [
            'revision' => $order->fresh()->revision, 'direction' => $direction, 'amount' => $amount, 'reason' => 'Botol diganti ukuran',
        ]);
    }

    private function handedOverWithOpenIssue(): OnlineOrder
    {
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $order = $this->paidV2Order('pickup');
        $order = $ops->openIssue($order, $order->revision, $actor, 'other', 'Customer komplain botol bocor');
        $order = $ops->pack($order, $order->revision, $actor, $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());

        return $ops->handover($order, $order->revision, $actor, 'customer');
    }

    public function test_no_surcharge_once_handed_over_but_a_discount_still_works(): void
    {
        $order = $this->handedOverWithOpenIssue();
        $this->assertSame(['active', 'handed_over', 'paid'], [$order->lifecycle, $order->handover_status, $order->payment_status]);

        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk();
        $page->assertSee('data-surcharge-locked', false)->assertSee(OnlineOrderAdjustments::SURCHARGE_LOCKED)->assertDontSee('<option value="surcharge"', false);

        $this->adjust($order, 'surcharge', '50.000')->assertSessionHas('order_notice.type', 'error')->assertSessionHas('order_notice.message', OnlineOrderAdjustments::SURCHARGE_LOCKED);
        $this->assertSame(0, $order->adjustments()->count());
        $this->assertSame('paid', $order->fresh()->payment_status);

        $this->adjust($order, 'discount', '20.000')->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['active', 'paid'], [$order->fresh()->lifecycle, $order->fresh()->payment_status]);
    }

    public function test_no_surcharge_while_a_biteship_driver_is_booked(): void
    {
        $order = $this->paidV2Order('local_delivery');
        $order->forceFill(['courier_booking' => ['state' => 'active']])->save();
        $this->assertTrue($order->fresh()->biteshipBusy());

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee(OnlineOrderAdjustments::SURCHARGE_LOCKED)->assertDontSee('<option value="surcharge"', false);
        $this->adjust($order, 'surcharge', '50.000')->assertSessionHas('order_notice.message', OnlineOrderAdjustments::SURCHARGE_LOCKED);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertThrows(fn () => app(OnlineOrderAdjustments::class)->request($order->fresh(), $order->fresh()->revision, $this->staff, '50000', 'Botol diganti ukuran'), InvalidOrderTransition::class, OnlineOrderAdjustments::SURCHARGE_LOCKED);
    }

    public function test_a_surcharge_still_works_while_the_order_is_being_prepared(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('<option value="surcharge"', false)->assertDontSee('data-surcharge-locked', false);

        $this->adjust($order, 'surcharge', '50.000')->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['active', 'unpaid'], [$order->fresh()->lifecycle, $order->fresh()->payment_status]);
    }

    public function test_an_old_pending_surcharge_cannot_be_approved_after_handover(): void
    {
        $order = $this->handedOverWithOpenIssue();
        $pending = $order->adjustments()->create(['amount' => '50000.00', 'reason' => 'Tambahan lama', 'requested_by' => $this->staff->id, 'status' => 'pending']);
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();

        $this->assertThrows(fn () => app(OnlineOrderAdjustments::class)->approve($order->fresh(), $order->fresh()->revision, $owner, $pending->id), InvalidOrderTransition::class, OnlineOrderAdjustments::SURCHARGE_LOCKED);
        $this->assertSame(['pending', 'paid'], [$pending->fresh()->status, $order->fresh()->payment_status]);
    }
}
