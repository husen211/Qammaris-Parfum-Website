<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RecordOnlineOrderMoney;
use App\Exceptions\OnlineOrderRejected;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderPayment;
use App\Models\User;
use App\Support\OrderActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * Pre-release audit 2026-12-12. WEB-02: cancelling a paid order with "dikembalikan 0" is accepted and writes no refund
 * entry. WEB-03: a refund decision is only for an order that has ended or been handed over; on an order still being
 * prepared it would take the order out of Lunas and block packing and handover for good.
 */
class OrderRefundGuardTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
    }

    public function test_cancel_after_payment_accepts_zero_and_records_no_refund(): void
    {
        foreach (['0', 'Rp 0'] as $typed) {
            $order = $this->paidV2Order('pickup');
            $this->actingAs($this->owner)->get(route('admin.orders.show', $order))->assertSee('Tulis 0 bila tidak dikembalikan');

            $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, 'reason' => 'Customer batal, DP ditahan', 'refund_due' => $typed])
                ->assertSessionHas('order_notice.type', 'success');

            $order->refresh();
            $this->assertSame(['cancelled', '0.00', 'not_required', 'paid'], [$order->lifecycle, $order->refund_due_amount, $order->refund_status, $order->payment_status], $typed);
            $this->assertSame(0, $order->payments()->where('type', OnlineOrderPayment::TYPE_REFUND)->count(), 'Nothing returned, so no refund entry');
            $this->assertSame(1, $order->payments()->count());
            $this->assertStringContainsString('refund Rp 0', $order->events()->where('kind', 'cancelled')->value('note'));
            $this->get(route('admin.orders.show', $order))->assertSee('Tidak ada refund')->assertDontSee('Sisa refund');
        }
    }

    public function test_cancel_still_needs_an_amount_within_what_was_paid(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->actingAs($this->owner);
        foreach (['', '500000', 'abc', '-1'] as $typed) {
            $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->fresh()->revision, 'reason' => 'Customer batal pesan', 'refund_due' => $typed])
                ->assertSessionHas('order_notice.type', 'error');
            $this->assertSame(['active', null], [$order->fresh()->lifecycle, $order->fresh()->refund_due_amount], "'{$typed}' is refused");
        }
    }

    public function test_other_amounts_still_refuse_zero(): void
    {
        $order = $this->v2Order('pickup');
        $this->actingAs($this->owner)->post(route('admin.orders.v2.payments', $order), ['revision' => $order->revision, 'amount' => '0', 'payment_method' => 'transfer', 'recorded_in_majoo' => '1', 'confirmation_source' => 'proof_in_chat'])
            ->assertSessionHas('order_notice.type', 'error');
        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->fresh()->revision, 'direction' => 'discount', 'amount' => '0', 'reason' => 'Potongan nol'])
            ->assertSessionHas('order_notice.type', 'error');
        $this->assertSame([0, 0], [$order->payments()->count(), $order->adjustments()->count()]);
    }

    public function test_refund_decision_is_refused_while_the_order_is_still_being_prepared(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->assertSame(['active', 'paid', 'pending'], [$order->lifecycle, $order->payment_status, $order->handover_status]);

        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()->assertSee('Refund dan rekonsiliasi');
        $page->assertSee(RecordOnlineOrderMoney::ORDER_STILL_RUNNING)->assertDontSee(route('admin.orders.money.refund-decision', $order))->assertDontSee('Simpan keputusan refund');

        // The audit case: Rp10.000 off an active Rp400.000 order through the refund decision.
        $this->post(route('admin.orders.money.refund-decision', $order), ['revision' => $order->revision, 'refund_due' => '10.000', 'reason' => 'Potongan setelah bayar'])
            ->assertSessionHas('order_notice.message', RecordOnlineOrderMoney::ORDER_STILL_RUNNING);
        $this->assertThrows(fn () => app(RecordOnlineOrderMoney::class)->decideRefund($order->fresh(), $order->fresh()->revision, $this->owner, '0', 'Tidak ada refund'), OnlineOrderRejected::class);

        $order->refresh();
        $this->assertSame([null, null, 'paid'], [$order->refund_due_amount, $order->refund_status, $order->payment_status]);
        $this->assertSame(0, $order->events()->whereIn('kind', ['refund_decided', 'refund_corrected'])->count());

        // Packing and handover go on as usual.
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $order = $ops->pack($order, $order->revision, $actor, $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
        $order = $ops->handover($order, $order->revision, $actor, 'customer');
        $this->assertSame(['completed', 'paid'], [$order->lifecycle, $order->payment_status]);
    }

    public function test_cancelled_orders_still_take_a_refund_decision_and_payout(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->actingAs($this->owner)->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, 'reason' => 'Stok habis semua', 'refund_due' => '0']);
        $this->assertSame('not_required', $order->refresh()->refund_status);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('Koreksi nominal refund')->assertDontSee(RecordOnlineOrderMoney::ORDER_STILL_RUNNING);
        $this->post(route('admin.orders.money.refund-decision', $order), ['revision' => $order->revision, 'refund_due' => '400.000', 'reason' => 'Ternyata dikembalikan penuh'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['400000.00', 'pending', 'refund_pending'], [$order->refresh()->refund_due_amount, $order->refund_status, $order->payment_status]);
        $this->assertSame('refund_corrected', $order->events()->reorder('id', 'desc')->value('kind'));

        $this->post(route('admin.orders.money.refunds', $order), ['revision' => $order->revision, 'amount' => '400000', 'refund_method' => 'transfer', 'reference' => 'TRF-1'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['refunded', 'refunded'], [$order->refresh()->refund_status, $order->payment_status]);
    }

    public function test_completed_and_handed_over_orders_still_take_a_refund_decision(): void
    {
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $money = app(RecordOnlineOrderMoney::class);
        $handOver = function (OnlineOrder $order) use ($ops, $actor): OnlineOrder {
            $order = $ops->pack($order, $order->revision, $actor, $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());

            return $ops->handover($order, $order->revision, $actor, 'customer');
        };

        // Selesai: e.g. one bottle arrived broken and the store returns part of the money.
        $completed = $handOver($this->paidV2Order('pickup'));
        $this->assertSame('completed', $completed->lifecycle);
        $completed = $money->decideRefund($completed, $completed->revision, $this->staff, '50000', 'Satu botol pecah');
        $this->assertSame(['completed', 'pending', 'refund_pending'], [$completed->lifecycle, $completed->refund_status, $completed->payment_status]);

        // Handed over with an open issue (so not yet Selesai): the goods have left, nothing is blocked any more.
        $open = $this->paidV2Order('pickup');
        $open = $ops->openIssue($open, $open->revision, $actor, 'other', 'Customer komplain botol bocor');
        $open = $handOver($open);
        $this->assertSame(['active', 'handed_over'], [$open->lifecycle, $open->handover_status]);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $open))->assertSee('Simpan keputusan refund');
        $open = $money->decideRefund($open, $open->revision, $this->staff, '50000', 'Botol bocor');
        $this->assertSame(['pending', 'refund_pending'], [$open->refund_status, $open->payment_status]);
    }
}
