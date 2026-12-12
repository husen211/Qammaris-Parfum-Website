<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderChangeRequests;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Exceptions\InvalidOrderTransition;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\OrderActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * #250: once the goods are handed over or a Biteship driver is booked the bill may not go up (OnlineOrder::chargesLocked()).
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
        $page->assertSee('data-surcharge-locked', false)->assertSee(OnlineOrder::CHARGES_LOCKED)->assertDontSee('<option value="surcharge"', false);

        $this->adjust($order, 'surcharge', '50.000')->assertSessionHas('order_notice.type', 'error')->assertSessionHas('order_notice.message', OnlineOrder::CHARGES_LOCKED);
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

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee(OnlineOrder::CHARGES_LOCKED)->assertDontSee('<option value="surcharge"', false);
        $this->adjust($order, 'surcharge', '50.000')->assertSessionHas('order_notice.message', OnlineOrder::CHARGES_LOCKED);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertThrows(fn () => app(OnlineOrderAdjustments::class)->request($order->fresh(), $order->fresh()->revision, $this->staff, '50000', 'Botol diganti ukuran'), InvalidOrderTransition::class, OnlineOrder::CHARGES_LOCKED);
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

        $this->actingAs($owner)->get(route('admin.orders.show', $order))->assertSee('data-surcharge-locked', false)
            ->assertDontSee(route('admin.orders.v2.adjustments.decide', [$order, $pending->id, 'approve']))->assertSee(route('admin.orders.v2.adjustments.decide', [$order, $pending->id, 'reject']));
        $this->assertThrows(fn () => app(OnlineOrderAdjustments::class)->approve($order->fresh(), $order->fresh()->revision, $owner, $pending->id), InvalidOrderTransition::class, OnlineOrder::CHARGES_LOCKED);
        $this->assertSame(['pending', 'paid'], [$pending->fresh()->status, $order->fresh()->payment_status]);
    }

    public function test_super_admin_cannot_add_a_paperbag_after_handover(): void
    {
        $order = $this->handedOverWithOpenIssue();
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();

        $this->actingAs($owner)->get(route('admin.orders.show', $order))->assertSee('data-paperbag-locked', false)->assertSee('value="paperbag"  disabled', false);
        $this->assertThrows(fn () => app(OnlineOrderDetails::class)->updateByAdmin($order->fresh(), $order->fresh()->revision, $owner, ['packaging' => 'paperbag']), InvalidOrderTransition::class, OnlineOrder::CHARGES_LOCKED);
        $this->assertSame(['no_paperbag', '0.00', 'paid'], [$order->fresh()->packaging, $order->fresh()->packaging_fee, $order->fresh()->payment_status]);
    }

    public function test_a_paperbag_switch_counts_in_the_same_change(): void
    {
        // Before handover a Super Admin may still add a paperbag, and the order shows what is left to pay at once.
        $order = $this->paidV2Order('pickup');
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $owner, ['packaging' => 'paperbag']);
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_ongkir_cannot_go_up_after_handover(): void
    {
        $order = $this->handedOverWithOpenIssue();
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();

        $this->actingAs($owner)->post(route('admin.orders.v2.shipping', $order), ['revision' => $order->revision, 'shipping_fee' => '20.000', 'shipping_payer' => 'added_to_transfer'])
            ->assertSessionHas('order_notice.message', OnlineOrder::CHARGES_LOCKED);
        $this->assertSame(['paid', null], [$order->fresh()->payment_status, $order->fresh()->shipping_fee]);
    }

    public function test_a_paperbag_request_waits_while_a_driver_is_booked(): void
    {
        $order = $this->paidV2Order('local_delivery');
        $order->forceFill(['courier_booking' => ['state' => 'active']])->save();
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $paperbag = $order->changeRequests()->create(['changes' => ['packaging' => 'paperbag'], 'source' => 'customer']);

        $this->actingAs($owner)->get(route('admin.orders.show', $order))->assertSee('data-change-locked', false)
            ->assertDontSee(route('admin.orders.v2.change-requests.decide', [$order, $paperbag->id, 'approve']));
        $this->assertThrows(fn () => app(OnlineOrderChangeRequests::class)->approve($order->fresh(), $order->fresh()->revision, $owner, $paperbag->id), InvalidOrderTransition::class, OnlineOrder::CHARGES_LOCKED);
        $this->assertSame(['pending', 'no_paperbag', 'paid'], [$paperbag->fresh()->status, $order->fresh()->packaging, $order->fresh()->payment_status]);

        // A change that does not raise the bill still goes through.
        $paperbag->update(['status' => 'rejected']);
        $note = $order->changeRequests()->create(['changes' => ['customer_note' => 'Titip ke satpam'], 'source' => 'customer']);
        $order = app(OnlineOrderChangeRequests::class)->approve($order->fresh(), $order->fresh()->revision, $owner, $note->id);
        $this->assertSame('Titip ke satpam', $order->customer_note);
    }

    public function test_all_goods_damaged_full_discount_returned_then_selesai(): void
    {
        $order = $this->handedOverWithOpenIssue();
        $total = (int) round((float) $order->customerTotal());

        $this->adjust($order, 'discount', (string) $total)->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['0.00', 'paid'], [$order->fresh()->customerTotal(), $order->fresh()->payment_status]);
        $this->actingAs($this->staff)->post(route('admin.orders.v2.overpayment', $order), ['revision' => $order->fresh()->revision, 'refund_method' => 'transfer'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['active', 'paid'], [$order->fresh()->lifecycle, $order->fresh()->payment_status]);

        $ops = app(OnlineOrderFulfillment::class);
        $order = $ops->resolveIssue($order->fresh(), (string) $order->issues()->value('public_id'), $order->fresh()->revision, OrderActor::user($this->staff), 'Semua botol diganti uang');
        $this->assertSame(['completed', 'paid'], [$order->lifecycle, $order->payment_status]);
    }

    public function test_an_order_that_never_took_money_is_not_settled_by_a_zero_total(): void
    {
        $order = $this->v2Order('pickup');
        $total = (int) round((float) $order->customerTotal());
        $this->adjust($order, 'discount', (string) $total)->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['0.00', 'unpaid'], [$order->fresh()->customerTotal(), $order->fresh()->payment_status]);
    }

    public function test_the_paperbag_lock_is_only_shown_on_v2_orders(): void
    {
        $this->v2Order('pickup');
        config(['orders.v2_enabled' => false]);
        [$legacy] = app(CreateOnlineOrder::class)->handle($this->orderOwner, $this->orderLines, [
            'customer_name' => 'E2E Siti Rahma', 'customer_phone' => '081234567890', 'fulfillment' => 'pickup',
            'address' => null, 'postcode' => null, 'packaging' => 'no_paperbag', 'customer_note' => null,
        ]);
        $legacy->forceFill(['courier_booking' => ['state' => 'active']])->save();
        $this->assertFalse($legacy->fresh()->isV2());

        $this->actingAs($this->orderOwner)->get(route('admin.orders.show', $legacy))->assertOk()->assertDontSee('data-paperbag-locked', false);
    }
}
