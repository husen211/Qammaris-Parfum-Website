<?php

namespace Tests\Feature;

use App\Actions\Orders\RecordOnlineOrderMoney;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** ORD-15 (Owner 2026-11-11): an order left unpaid for 48 hours after it could be paid is cancelled automatically. */
class UnpaidOrderExpiryTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['orders.simple_ux' => true, 'orders.unpaid_cancel_hours' => 48]);
    }

    public function test_an_unpaid_order_gets_a_deadline_and_is_cancelled_after_48_hours(): void
    {
        $order = $this->payableOrder();
        $this->sweep();
        $order->refresh();
        $this->assertTrue($order->payment_due_at->between(now()->addHours(47)->addMinutes(59), now()->addHours(48)->addMinute()));
        $revision = $order->revision;

        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()
            ->assertSee('data-payment-deadline', false)->assertSee('Bayar sebelum')->assertSee('WITA')->assertSee('pesanan dibatalkan otomatis');
        $staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $this->actingAs($staff)->get(route('admin.orders.show', $order))->assertSee('data-admin-payment-deadline', false)->assertSee('Batal otomatis bila belum dibayar sampai');

        $this->travel(47)->hours();
        $this->sweep();
        $this->assertSame(['active', $revision], [$order->fresh()->lifecycle, $order->fresh()->revision]);

        $this->travel(2)->hours();
        $this->sweep();
        $order->refresh();
        $this->assertSame(['cancelled', 'Belum dibayar dalam 48 jam'], [$order->lifecycle, $order->cancel_reason]);
        $event = $order->events()->reorder('id', 'desc')->first();
        $this->assertSame(['cancelled', 'system', 'system', 'Sistem (otomatis)'], [$event->kind, $event->actor_type, $event->source, $event->actorLabel()]);
        $this->assertStringContainsString('Dibatalkan otomatis: belum dibayar dalam 48 jam', $event->note);
    }

    public function test_money_a_keep_or_an_unfinished_total_keeps_the_order(): void
    {
        $partly = $this->payableOrder();
        app(RecordOnlineOrderMoney::class)->recordPayment($partly, $partly->revision, $this->orderOwner, '10000', 'transfer', 'proof_in_chat');
        $kept = $this->payableOrder();
        $kept->forceFill(['keep_status' => 'active', 'keep_until' => now()->addDays(5)])->saveQuietly();
        // Ongkir not set yet: the total is not final, so it cannot be paid and has no deadline.
        $waiting = $this->v2Order('local_delivery');

        $this->sweep();
        $this->assertSame([null, null, null], [$partly->fresh()->payment_due_at, $kept->fresh()->payment_due_at, $waiting->fresh()->payment_due_at]);

        $this->travel(3)->days();
        $this->sweep();
        $this->assertSame(['active', 'active', 'active'], [$partly->fresh()->lifecycle, $kept->fresh()->lifecycle, $waiting->fresh()->lifecycle]);
    }

    public function test_paying_in_time_keeps_the_order_and_a_late_payment_under_the_lock_wins(): void
    {
        $paid = $this->payableOrder();
        $this->sweep();
        $this->travel(20)->hours();
        $this->payInFull($paid, $this->orderOwner);
        $this->travel(40)->hours();
        $this->sweep();
        $this->assertSame(['active', 'paid'], [$paid->fresh()->lifecycle, $paid->fresh()->payment_status]);
    }

    public function test_switched_off_with_zero_hours(): void
    {
        config(['orders.unpaid_cancel_hours' => 0]);
        $order = $this->payableOrder();
        $this->sweep();
        $this->travel(5)->days();
        $this->sweep();
        $this->assertSame(['active', null], [$order->fresh()->lifecycle, $order->fresh()->payment_due_at]);
    }

    public function test_unpayable_drafts_past_one_batch_do_not_stop_new_orders_getting_a_deadline(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->websiteDraft();
        }
        $order = $this->payableOrder();
        $this->artisan('qammaris:orders:expire-unpaid', ['--chunk' => 2])->assertSuccessful();
        $this->assertNotNull($order->fresh()->payment_due_at);
    }

    public function test_a_website_draft_left_untouched_for_seven_days_is_cancelled(): void
    {
        config(['orders.abandoned_draft_days' => 7]);
        $draft = $this->websiteDraft();
        $staffDraft = $this->v2Order('local_delivery');
        $staffDraft->forceFill(['lifecycle' => 'draft'])->saveQuietly();
        $touched = $this->websiteDraft();
        $paidSome = $this->websiteDraft();

        $this->travel(6)->days();
        $touched->events()->create(['kind' => 'customer_changed', 'stage' => $touched->stage, 'actor_type' => 'customer', 'source' => 'customer', 'note' => 'Ubah alamat']);
        // Money that came in before staff confirmed (a payable draft) is never thrown away by the sweep.
        $paidSome->payments()->create(['type' => OnlineOrderPayment::TYPE_PAYMENT, 'amount' => '10000.00', 'method' => 'transfer', 'recorded_by' => $this->orderOwner->id]);
        $this->sweep();
        $this->assertSame('draft', $draft->fresh()->lifecycle);

        $this->travel(2)->days();
        $this->sweep();
        $draft->refresh();
        $this->assertSame(['cancelled', 'Tidak ada kelanjutan dalam 7 hari'], [$draft->lifecycle, $draft->cancel_reason]);
        $event = $draft->events()->reorder('id', 'desc')->first();
        $this->assertSame(['cancelled', 'system'], [$event->kind, $event->actor_type]);
        $this->assertSame(['draft', 'draft', 'draft'], [$staffDraft->fresh()->lifecycle, $touched->fresh()->lifecycle, $paidSome->fresh()->lifecycle]);

        $this->travel(6)->days();
        $this->sweep();
        $this->assertSame(['cancelled', 'draft'], [$touched->fresh()->lifecycle, $paidSome->fresh()->lifecycle]);
    }

    public function test_abandoned_drafts_are_cancelled_even_with_the_48_hour_switch_off(): void
    {
        config(['orders.unpaid_cancel_hours' => 0, 'orders.abandoned_draft_days' => 7]);
        $draft = $this->websiteDraft();
        $payable = $this->payableOrder();
        $this->travel(8)->days();
        $this->sweep();
        $this->assertSame('cancelled', $draft->fresh()->lifecycle);
        $this->assertSame(['active', null], [$payable->fresh()->lifecycle, $payable->fresh()->payment_due_at]);
    }

    public function test_abandoned_drafts_are_kept_when_switched_off(): void
    {
        config(['orders.abandoned_draft_days' => 0]);
        $draft = $this->websiteDraft();
        $this->travel(30)->days();
        $this->sweep();
        $this->assertSame('draft', $draft->fresh()->lifecycle);
    }

    /** A Website draft still waiting for ongkir: it cannot be paid, so it never gets a payment deadline. */
    private function websiteDraft(): OnlineOrder
    {
        $order = $this->v2Order('local_delivery');
        $order->forceFill(['lifecycle' => 'draft', 'source' => 'website'])->saveQuietly();
        $order = $order->fresh(['items']);
        $this->assertFalse($order->customerCanPay());

        return $order;
    }

    private function payableOrder(): OnlineOrder
    {
        $order = $this->v2Order('local_delivery');
        $order->forceFill(['shipping_fee' => '15000.00', 'shipping_payer' => 'added_to_transfer'])->saveQuietly();
        $order = $order->fresh(['items']);
        $this->assertTrue($order->customerCanPay());

        return $order;
    }

    private function sweep(): void
    {
        $this->artisan('qammaris:orders:expire-unpaid')->assertSuccessful();
    }
}
