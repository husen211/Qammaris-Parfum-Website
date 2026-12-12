<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RecordOnlineOrderMoney;
use App\Exceptions\OnlineOrderRejected;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderPayment;
use App\Models\User;
use App\Support\OnlineOrderMoney;
use App\Support\OrderActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * Pre-release audit 2026-12-12. WEB-02: cancelling a paid order with "dikembalikan 0" is accepted and writes no refund
 * entry. WEB-03: a refund decision is only for an order that has ended; on a running order it would take the order
 * out of Lunas and block packing, handover and Selesai for good.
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

    public function test_completed_orders_take_a_refund_decision_but_handed_over_with_an_open_issue_waits(): void
    {
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $money = app(RecordOnlineOrderMoney::class);
        $handOver = function (OnlineOrder $order) use ($ops, $actor): OnlineOrder {
            $order = $ops->pack($order, $order->revision, $actor, $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());

            return $ops->handover($order, $order->revision, $actor, 'customer');
        };

        // Selesai: the store returns part of the money afterwards.
        $completed = $handOver($this->paidV2Order('pickup'));
        $this->assertSame('completed', $completed->lifecycle);
        $completed = $money->decideRefund($completed, $completed->revision, $this->staff, '50000', 'Satu botol pecah');
        $this->assertSame(['completed', 'pending', 'refund_pending'], [$completed->lifecycle, $completed->refund_status, $completed->payment_status]);

        // Handed over with an open issue is still running: a refund status there would keep it from ever being Selesai.
        $open = $this->paidV2Order('pickup');
        $open = $ops->openIssue($open, $open->revision, $actor, 'other', 'Customer komplain botol bocor');
        $open = $handOver($open);
        $this->assertSame(['active', 'handed_over', 'paid'], [$open->lifecycle, $open->handover_status, $open->payment_status]);
        $this->actingAs($this->staff)->get(route('admin.orders.show', $open))->assertSee(RecordOnlineOrderMoney::ORDER_STILL_RUNNING)->assertDontSee('Simpan keputusan refund');
        $this->assertThrows(fn () => $money->decideRefund($open->fresh(), $open->fresh()->revision, $this->staff, '50000', 'Botol bocor'), OnlineOrderRejected::class);
        $this->assertNull($open->fresh()->refund_due_amount);

        // Closing the issue completes it; then the refund decision is open.
        $open = $ops->resolveIssue($open->fresh(), (string) $open->issues()->value('public_id'), $open->fresh()->revision, $actor, 'Diganti potongan');
        $this->assertSame(['completed', 'paid'], [$open->lifecycle, $open->payment_status]);
        $open = $money->decideRefund($open, $open->revision, $this->staff, '50000', 'Botol bocor');
        $this->assertSame(['completed', 'pending'], [$open->lifecycle, $open->refund_status]);
    }

    public function test_ended_orders_list_the_ledger_with_reversal_in_keuangan(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->actingAs($this->owner)->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, 'reason' => 'Customer batal pesan', 'refund_due' => '100.000']);
        $this->post(route('admin.orders.money.refunds', $order->refresh()), ['revision' => $order->revision, 'amount' => '100000', 'refund_method' => 'transfer']);
        $refund = $order->payments()->where('type', OnlineOrderPayment::TYPE_REFUND)->sole();

        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $order->refresh()))->assertOk();
        $page->assertSee('aria-label="Catatan pembayaran"', false)->assertSee(route('admin.orders.money.reverse', [$order, $refund->id]))->assertSee('Batalkan entri');
        $this->post(route('admin.orders.money.reverse', [$order, $refund->id]), ['revision' => $order->revision, '_section' => 'keuangan', 'reason' => 'Salah ketik nominal'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->get(route('admin.orders.show', $order))->assertSee('Pembatalan entri')->assertSee('Sisa refund');
        $this->assertSame(['pending', 'refund_pending'], [$order->refresh()->refund_status, $order->payment_status]);
    }

    public function test_a_running_order_decided_before_the_fix_can_only_remove_that_decision(): void
    {
        $order = $this->paidV2Order('pickup');
        $money = app(RecordOnlineOrderMoney::class);
        // A row from before WEB-03: Rp10.000 decided on a running order, which blocked packing.
        $order->forceFill(['refund_due_amount' => '10000.00', 'refund_reason' => 'Potongan setelah bayar', 'refund_decided_by' => $this->staff->id, 'refund_decided_at' => now()]);
        OnlineOrderMoney::apply($order, OnlineOrderMoney::basePaymentFromLedger($order));
        $order->save();
        $this->assertSame(['pending', 'refund_pending'], [$order->refresh()->refund_status, $order->payment_status]);

        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('Hapus keputusan refund')->assertDontSee('Simpan koreksi')->assertDontSee('Catat pengembalian dana');
        $page->assertSee('data-refund-remove', false);
        $this->assertThrows(fn () => $money->decideRefund($order->fresh(), $order->fresh()->revision, $this->staff, '5000', 'Koreksi jadi lima ribu'), OnlineOrderRejected::class);

        $this->post(route('admin.orders.money.refund-decision', $order), ['revision' => $order->revision, '_section' => 'keuangan', 'refund_due' => '0', 'reason' => 'Salah jalur, pakai Penyesuaian harga'])
            ->assertSessionHas('order_notice.type', 'success')->assertSessionHas('order_notice.message', 'Keputusan refund dihapus.');
        $order->refresh();
        $this->assertSame([null, null, null, 'paid'], [$order->refund_due_amount, $order->refund_reason, $order->refund_status, $order->payment_status]);
        $this->assertStringContainsString('Keputusan refund dihapus', $order->events()->reorder('id', 'desc')->value('note'));
        $this->get(route('admin.orders.show', $order))->assertDontSee('Hapus keputusan refund');
        $this->assertThrows(fn () => $money->decideRefund($order->fresh(), $order->fresh()->revision, $this->staff, '0', 'Lagi sekali'), OnlineOrderRejected::class);

        $ops = app(OnlineOrderFulfillment::class);
        $order = $ops->pack($order, $order->revision, OrderActor::user($this->staff), $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
        $this->assertSame('packed', $order->preparation_status);
    }

    public function test_removing_needs_recorded_refunds_reversed_first(): void
    {
        $order = $this->paidV2Order('pickup');
        $money = app(RecordOnlineOrderMoney::class);
        $order->forceFill(['refund_due_amount' => '10000.00', 'refund_reason' => 'Potongan setelah bayar', 'refund_decided_by' => $this->staff->id, 'refund_decided_at' => now()]);
        $order->save();
        $order = $money->recordRefund($order->fresh(), $order->fresh()->revision, $this->staff, '10000', 'transfer');

        $this->assertThrows(fn () => $money->decideRefund($order, $order->revision, $this->staff, '0', 'Salah jalur sekali'), OnlineOrderRejected::class);
        $order = $money->reverse($order, $order->revision, $this->staff, $order->payments()->where('type', OnlineOrderPayment::TYPE_REFUND)->value('id'), 'Belum ditransfer');
        $order = $money->decideRefund($order, $order->revision, $this->staff, '0', 'Salah jalur sekali');
        $this->assertSame([null, 'paid'], [$order->refund_due_amount, $order->payment_status]);
    }

    public function test_cancel_refuses_less_than_what_was_already_returned(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->actingAs($this->owner)->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->revision, 'direction' => 'discount', 'amount' => '10.000', 'reason' => 'Potongan member'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->post(route('admin.orders.v2.overpayment', $order), ['revision' => $order->fresh()->revision, 'refund_method' => 'transfer'])->assertSessionHas('order_notice.type', 'success');
        $this->get(route('admin.orders.show', $order))->assertSee('Sudah dikembalikan Rp 10.000; isi minimal itu.');

        $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->fresh()->revision, 'reason' => 'Customer batal pesan', 'refund_due' => '0'])
            ->assertSessionHas('order_notice.type', 'error');
        $this->assertSame('active', $order->fresh()->lifecycle);
        $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->fresh()->revision, 'reason' => 'Customer batal pesan', 'refund_due' => '10.000'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['cancelled', '10000.00', 'refunded'], [$order->fresh()->lifecycle, $order->fresh()->refund_due_amount, $order->fresh()->refund_status]);
    }

    public function test_a_handed_over_order_stuck_with_a_recorded_refund_recovers_from_keuangan(): void
    {
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $money = app(RecordOnlineOrderMoney::class);
        // Data from before WEB-03: issue opened, handed over, refund decided and paid out, issue closed. Selesai needs paid.
        $order = $this->paidV2Order('pickup');
        $order = $ops->openIssue($order, $order->revision, $actor, 'other', 'Customer komplain botol bocor');
        $order = $ops->pack($order, $order->revision, $actor, $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
        $order = $ops->handover($order, $order->revision, $actor, 'customer');
        $order->forceFill(['refund_due_amount' => '20000.00', 'refund_reason' => 'Botol bocor', 'refund_decided_by' => $this->staff->id, 'refund_decided_at' => now()]);
        OnlineOrderMoney::apply($order, OnlineOrderMoney::basePaymentFromLedger($order));
        $order->save();
        $order = $money->recordRefund($order->fresh(), $order->fresh()->revision, $this->staff, '20000', 'transfer');
        $order = $ops->resolveIssue($order, (string) $order->issues()->value('public_id'), $order->revision, $actor, 'Sudah ditangani');
        $this->assertSame(['active', 'handed_over', 'refunded'], [$order->lifecycle, $order->handover_status, $order->payment_status]);
        $refund = $order->payments()->where('type', OnlineOrderPayment::TYPE_REFUND)->sole();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('aria-label="Catatan pembayaran"', false)->assertSee(route('admin.orders.money.reverse', [$order, $refund->id]))->assertSee('Hapus keputusan refund');
        $this->post(route('admin.orders.money.reverse', [$order, $refund->id]), ['revision' => $order->revision, '_section' => 'keuangan', 'reason' => 'Refund belum ditransfer'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->post(route('admin.orders.money.refund-decision', $order), ['revision' => $order->fresh()->revision, '_section' => 'keuangan', 'refund_due' => '0', 'reason' => 'Salah jalur, pakai Penyesuaian harga'])
            ->assertSessionHas('order_notice.message', 'Keputusan refund dihapus.');
        $order->refresh();
        $this->assertSame(['completed', 'paid', null], [$order->lifecycle, $order->payment_status, $order->refund_due_amount]);
    }

    public function test_a_completed_order_keeps_its_payment_entries_but_a_refund_can_be_undone(): void
    {
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $money = app(RecordOnlineOrderMoney::class);
        $order = $this->paidV2Order('pickup');
        $order = $ops->pack($order, $order->revision, $actor, $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
        $order = $ops->handover($order, $order->revision, $actor, 'customer');
        $order = $money->decideRefund($order, $order->revision, $this->staff, '50000', 'Satu botol pecah');
        $order = $money->recordRefund($order, $order->revision, $this->staff, '50000', 'transfer');
        $payment = $order->payments()->where('type', OnlineOrderPayment::TYPE_PAYMENT)->sole();
        $refund = $order->payments()->where('type', OnlineOrderPayment::TYPE_REFUND)->sole();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))
            ->assertSee(route('admin.orders.money.reverse', [$order, $refund->id]))->assertDontSee(route('admin.orders.money.reverse', [$order, $payment->id]));
        $this->post(route('admin.orders.money.reverse', [$order, $payment->id]), ['revision' => $order->revision, '_section' => 'keuangan', 'reason' => 'Coba batalkan bayar'])
            ->assertSessionHas('order_notice.message', RecordOnlineOrderMoney::COMPLETED_PAYMENT_KEPT);
        $this->assertSame(0, OnlineOrderPayment::where('reverses_id', $payment->id)->count());

        $order = $money->reverse($order->fresh(), $order->fresh()->revision, $this->staff, $refund->id, 'Refund salah catat');
        $this->assertSame(['completed', 'refund_pending'], [$order->lifecycle, $order->payment_status]);
    }

    public function test_an_old_zero_decision_on_a_running_order_shows_no_remove_button(): void
    {
        $order = $this->paidV2Order('pickup');
        $order->forceFill(['refund_due_amount' => '0.00', 'refund_reason' => 'Tidak ada refund', 'refund_decided_by' => $this->staff->id, 'refund_decided_at' => now()]);
        OnlineOrderMoney::apply($order, OnlineOrderMoney::basePaymentFromLedger($order));
        $order->save();
        $this->assertSame('paid', $order->refresh()->payment_status);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee(RecordOnlineOrderMoney::ORDER_STILL_RUNNING)->assertDontSee('Hapus keputusan refund');
    }

    public function test_payment_entries_stay_once_handed_over_or_a_driver_is_booked(): void
    {
        $ops = app(OnlineOrderFulfillment::class);
        $actor = OrderActor::user($this->staff);
        $money = app(RecordOnlineOrderMoney::class);

        // Handed over with an open issue: still active, but the Pembayaran step will not open again.
        $handed = $this->paidV2Order('pickup');
        $handed = $ops->openIssue($handed, $handed->revision, $actor, 'other', 'Customer komplain botol bocor');
        $handed = $ops->pack($handed, $handed->revision, $actor, $handed->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
        $handed = $ops->handover($handed, $handed->revision, $actor, 'customer');
        $this->assertSame(['active', 'handed_over'], [$handed->lifecycle, $handed->handover_status]);
        $payment = $handed->payments()->where('type', OnlineOrderPayment::TYPE_PAYMENT)->sole();
        $this->actingAs($this->staff)->get(route('admin.orders.show', $handed))->assertSee('aria-label="Catatan pembayaran"', false)
            ->assertDontSee(route('admin.orders.money.reverse', [$handed, $payment->id]));
        $this->post(route('admin.orders.money.reverse', [$handed, $payment->id]), ['revision' => $handed->revision, '_section' => 'keuangan', 'reason' => 'Coba batalkan bayar'])
            ->assertSessionHas('order_notice.message', RecordOnlineOrderMoney::HANDED_OVER_PAYMENT_KEPT);
        $this->assertSame('paid', $handed->fresh()->payment_status);

        // A refund entry there can still be undone.
        $handed->forceFill(['refund_due_amount' => '20000.00', 'refund_reason' => 'Botol bocor', 'refund_decided_by' => $this->staff->id, 'refund_decided_at' => now()]);
        OnlineOrderMoney::apply($handed, OnlineOrderMoney::basePaymentFromLedger($handed));
        $handed->save();
        $handed = $money->recordRefund($handed->fresh(), $handed->fresh()->revision, $this->staff, '20000', 'transfer');
        $refund = $handed->payments()->where('type', OnlineOrderPayment::TYPE_REFUND)->sole();
        $handed = $money->reverse($handed, $handed->revision, $this->staff, $refund->id, 'Refund salah catat');
        $this->assertSame(1, OnlineOrderPayment::where('reverses_id', $refund->id)->count());

        // A Biteship driver booked, not yet handed over: same rule.
        $booked = $this->paidV2Order('pickup');
        $booked->forceFill(['courier_booking' => ['state' => 'active']])->save();
        $this->assertTrue($booked->fresh()->biteshipBusy());
        $payment = $booked->payments()->where('type', OnlineOrderPayment::TYPE_PAYMENT)->sole();
        $this->get(route('admin.orders.show', $booked))->assertDontSee(route('admin.orders.money.reverse', [$booked, $payment->id]));
        $this->assertThrows(fn () => $money->reverse($booked->fresh(), $booked->fresh()->revision, $this->staff, $payment->id, 'Salah catat transfer'), OnlineOrderRejected::class, RecordOnlineOrderMoney::HANDED_OVER_PAYMENT_KEPT);

        // Still preparing, no driver: the payment entry can be undone and the Pembayaran step opens again.
        $open = $this->paidV2Order('pickup');
        $payment = $open->payments()->where('type', OnlineOrderPayment::TYPE_PAYMENT)->sole();
        $open = $money->reverse($open, $open->revision, $this->staff, $payment->id, 'Salah catat transfer');
        $this->assertSame(['active', 'unpaid'], [$open->lifecycle, $open->payment_status]);
    }
}
