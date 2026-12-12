<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOnlineOrder;
use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RecordOnlineOrderMoney;
use App\Exceptions\OnlineOrderRejected;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\OnlineOrderMessages;
use App\Support\OrderActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/**
 * MEMBER-02 step 4 (Owner 2026-12-13, App plan 0040): on an order staff made from a WhatsApp chat, staff use the member's
 * Qammaris App points and vouchers. The App checks and records every use; the Website keeps its answer as one locked
 * discount and never counts a balance itself.
 */
class StaffOrderMemberRedemptionTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SignsOrderApiRequests;

    /** Synthetic number and its App form. */
    private const PHONE = '0800 0000 0101';

    private const MEMBER = '6280000000101';

    private const STAMP = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0001';

    private const TIER = '0b9f6f0e-5d1c-4c7a-9a43-3f0f2c1d0002';

    private User $staff;

    /** What the fake App holds for the order: points and voucher ids. */
    private array $held = ['points' => 0, 'vouchers' => []];

    private int $balance = 200;

    /** Next answer for PUT/DELETE: null = normal, 'timeout', or an App error code (409). */
    private ?string $fail = null;

    private bool $member = true;

    private bool $walletDown = false;

    /** @var list<array{method: string, url: string, body: array}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->enableOrderApi();
        config([
            'orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.member_redeem.enabled' => true, 'orders.member_benefits.enabled' => false,
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER, 'name' => 'UJI Staf Order'])->fresh();
        Http::fake(fn (HttpRequest $request) => $this->app($request));
    }

    public function test_staff_see_the_members_points_and_vouchers_and_use_them(): void
    {
        // Alpha 2 × 150.000 + Beta 1 × 100.000 = Rp400.000.
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSeeInOrder(['Poin &amp; voucher member', 'UJI Member Sintetis · Gold', 'Saldo', '200 poin', 'Rp 50.000', 'Hadiah stamp · Rp 100.000', 'Min. Rp 300.000', 'Voucher Platinum · Rp 50.000', 'Pakai'], false);
        $this->assertSame(['phone' => self::MEMBER, 'order_id' => $order->public_id], $this->calls[0]['body'], 'the number goes in the body, with the order');

        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, '_section' => 'poin-member', 'points' => 120, 'voucher_ids' => [self::TIER]])
            ->assertRedirect(route('admin.orders.show', $order).'#poin-member')->assertSessionHas('order_notice.type', 'success');

        $put = collect($this->calls)->firstWhere('method', 'PUT');
        $this->assertStringEndsWith('/orders/'.$order->public_id.'/member-redemption', $put['url']);
        $this->assertSame(['order_number' => $order->code, 'phone' => self::MEMBER, 'goods_total' => 400000, 'points' => 120, 'voucher_ids' => [self::TIER], 'actor_name' => 'UJI Staf Order'], $put['body']);
        $order->refresh();
        $row = $order->memberRedemption();
        $this->assertSame(['-80000.00', 'Poin & voucher member', 'approved'], [$row->amount, $row->reason, $row->status]);
        $this->assertSame([120, 30000, 50000, 80000], [$row->details['points'], $row->details['points_discount'], $row->details['voucher_discount'], $row->details['discount']]);
        $this->assertSame('320000.00', $order->customerTotal());
        $this->assertNull($order->member_redemption_pending);
        $this->assertSame('Rp -80.000 · 120 poin · Voucher Platinum', $order->events()->where('kind', 'member_redemption_applied')->value('note'));

        // The page shows it on its own line and keeps the form filled with what is used; Ubah pesanan waits for Lepas.
        $this->get(route('admin.orders.show', $order))->assertOk()
            ->assertSeeInOrder(['Poin &amp; voucher member', 'Rp -80.000', 'Total', 'Rp 320.000'], false)
            ->assertSee(MemberRedemptions::LOCKS_CHANGES)->assertDontSee('data-change-order>', false)
            ->assertSee('value="120"', false);
        $this->assertStringContainsString("Poin & voucher member: -Rp 80.000\n*Total pembayaran: Rp 320.000*", app(OnlineOrderMessages::class)->paymentInstructions($order->fresh()));

        // The App's order feed: the discount is in `adjustments`, and what was used is named (r4.8).
        $served = $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
        $this->assertSame([-80000, 320000], [$served->totals->adjustments, $served->totals->total]);
        $this->assertSame(['points' => 120, 'points_discount' => 30000, 'voucher_ids' => [self::TIER], 'voucher_discount' => 50000, 'discount' => 80000], (array) $served->totals->member_redemption);

        // Changing what is used replaces it (the App gets the whole new state).
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40, 'voucher_ids' => [self::STAMP]])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['-110000.00', 40], [$order->refresh()->memberRedemption()->amount, $order->memberRedemption()->details['points']]);
        $this->assertSame(1, $order->adjustments()->count());

        // Lepas: everything goes back, the total too.
        $this->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->revision])->assertSessionHas('order_notice.message', 'Poin & voucher dikembalikan ke member.');
        $this->assertSame('DELETE', collect($this->calls)->last()['method']);
        $order->refresh();
        $this->assertNull($order->memberRedemption());
        $this->assertSame('400000.00', $order->customerTotal());
        $this->assertSame(0, $order->adjustments()->count());
        $this->assertTrue($order->events()->where('kind', 'member_redemption_released')->exists());
        $this->assertNull($this->served($order)->totals->member_redemption);
    }

    public function test_points_count_on_the_goods_after_other_discounts_and_never_on_ongkir_or_paperbag(): void
    {
        $order = $this->memberOrder(['packaging' => 'paperbag']);
        $order = app(OnlineOrderAdjustments::class)->request($order, $order->revision, $this->staff, '-50000', 'Potongan uji sintetis');
        $order = app(OnlineOrderAdjustments::class)->request($order, $order->revision, $this->staff, '20000', 'Tambahan uji sintetis');
        $this->assertSame(370000, MemberRedemptions::goodsTotal($order), 'Rp400.000 less the net Rp30.000 discount; the surcharge only offsets it');
        $order = app(OnlineOrderAdjustments::class)->request($order->fresh(), $order->fresh()->revision, $this->staff, '40000', 'Tambahan uji sintetis 2');
        $this->assertSame(400000, MemberRedemptions::goodsTotal($order->fresh()), 'a net surcharge never raises the base');
    }

    public function test_an_app_refusal_changes_nothing(): void
    {
        $order = $this->memberOrder();
        $this->fail = 'POINTS_INSUFFICIENT';
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, '_section' => 'poin-member', 'points' => 999])
            ->assertSessionHas('order_notice.message', 'Poin member tidak cukup.');
        $order->refresh();
        $this->assertNull($order->memberRedemption());
        $this->assertNull($order->member_redemption_pending);
        $this->assertSame('400000.00', $order->customerTotal());
        // The typed number is kept in the form for another try.
        $this->get(route('admin.orders.show', $order))->assertSee('value="999"', false)->assertSee('Poin member tidak cukup.');
    }

    public function test_without_an_answer_payment_waits_until_the_app_answers(): void
    {
        $order = $this->memberOrder();
        $this->fail = 'timeout';
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 100])
            ->assertSessionHas('order_notice.message', MemberRedemptions::UNSURE);
        $order->refresh();
        $this->assertTrue($order->member_redemption_pending['unsure']);
        $this->assertNull($order->memberRedemption());
        // Right after: the result says it once; on the next visit a standing line keeps saying it.
        $this->get(route('admin.orders.show', $order))->assertSee(MemberRedemptions::UNSURE)->assertDontSee('data-member-unsure', false)->assertSee('data-member-release', false);
        $this->get(route('admin.orders.show', $order))->assertSee('Belum pasti tercatat di Qammaris App.')->assertSee('data-member-release', false);

        // No payment and no packing until the App's state is known.
        try {
            app(RecordOnlineOrderMoney::class)->recordPayment($order, $order->revision, $this->staff, '400000', 'transfer', 'proof_in_chat');
            $this->fail('payment recorded');
        } catch (OnlineOrderRejected $rejected) {
            $this->assertSame(MemberRedemptions::PENDING, $rejected->getMessage());
        }
        // A refusal after an unanswered request leaves it unsure: the first one may still have gone through.
        $this->fail = 'VOUCHER_UNAVAILABLE';
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->refresh()->revision, 'points' => 100, 'voucher_ids' => [self::STAMP]]);
        $this->assertTrue($order->refresh()->member_redemption_pending['unsure']);

        // Pakai again with an answer: the App's state is now known and stored.
        $this->fail = null;
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 100])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertNull($order->member_redemption_pending);
        $this->assertSame('-25000.00', $order->memberRedemption()->amount);
        $this->payInFull($order, $this->staff);
        $this->assertSame('paid', $order->refresh()->payment_status);
    }

    public function test_lepas_after_an_unanswered_request_clears_it(): void
    {
        $order = $this->memberOrder();
        $this->fail = 'timeout';
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 100]);
        $this->fail = null;
        $this->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->refresh()->revision])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertNull($order->member_redemption_pending);
        $this->assertSame([0, []], [$this->held['points'], $this->held['vouchers']]);
    }

    public function test_packing_waits_for_an_unanswered_request(): void
    {
        $order = $this->payInFull($this->memberOrder(), $this->staff);
        $order->forceFill(['member_redemption_pending' => ['action' => 'apply', 'points' => 1, 'voucher_ids' => [], 'token' => 'x', 'unsure' => true]])->save();
        $this->expectExceptionMessage(MemberRedemptions::PENDING);
        app(OnlineOrderFulfillment::class)->pack($order, $order->revision, OrderActor::user($this->staff), $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
    }

    public function test_only_open_unpaid_staff_orders_with_a_staff_entered_number_take_points(): void
    {
        $this->actingAs($this->staff);

        // A paid order: no box for new points.
        $paid = $this->payInFull($this->memberOrder(), $this->staff);
        $this->get(route('admin.orders.show', $paid))->assertDontSee('data-member-redemption', false);
        $this->post(route('admin.orders.v2.member-redemption', $paid), ['revision' => $paid->revision, 'points' => 10])->assertSessionHas('order_notice.message', 'Pesanan sudah ada pembayaran.');

        // A number the customer typed on the link is not proof whose points they are.
        $typed = $this->memberOrder();
        $typed->events()->create(['kind' => 'customer_number_set', 'stage' => $typed->stage, 'actor_type' => 'customer', 'note' => 'Nomor HP diisi customer di link pesanan']);
        $this->post(route('admin.orders.v2.member-redemption', $typed), ['revision' => $typed->revision, 'points' => 10])->assertSessionHas('order_notice.type', 'error');

        // A website checkout order (no staff) never shows the box.
        $website = $this->memberOrder();
        $website->forceFill(['created_by' => null])->save();
        $this->get(route('admin.orders.show', $website))->assertDontSee('data-member-redemption', false);

        // The switch off: nothing is asked of the App.
        config(['orders.member_redeem.enabled' => false]);
        $this->calls = [];
        $order = $this->memberOrder();
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-member-redemption', false);
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 10])->assertSessionHas('order_notice.type', 'error');
        $this->assertSame([], $this->calls);
        $this->assertNull($order->refresh()->member_redemption_pending);
    }

    public function test_after_payment_only_lepas_remains_and_packing_ends_it(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $order = $this->payInFull($order->refresh(), $this->staff);
        $this->calls = [];
        $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('data-member-release', false)->assertDontSee('name="points"', false)
            ->assertSee('Total pesanan naik.');
        $this->assertSame([], $this->calls, 'no balance is read once points can no longer be added');

        $order->forceFill(['preparation_status' => 'packed'])->save();
        $this->get(route('admin.orders.show', $order))->assertSee('data-member-applied', false)->assertDontSee('data-member-release', false);
        $this->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->revision])->assertSessionHas('order_notice.message', 'Barang sudah dipacking.');
        $this->assertSame('-20000.00', $order->refresh()->memberRedemption()->amount);
    }

    public function test_with_the_switch_off_points_already_used_can_still_go_back(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        config(['orders.member_redeem.enabled' => false]);
        $this->calls = [];
        $this->get(route('admin.orders.show', $order))->assertSee('data-member-applied', false)->assertSee('data-member-release', false)->assertDontSee('name="points"', false);
        $this->assertSame([], $this->calls, 'no balance is read with the switch off');
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->refresh()->revision, 'points' => 10])->assertSessionHas('order_notice.message', 'Fitur poin member belum aktif.');
        $this->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->refresh()->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertNull($order->refresh()->memberRedemption());
        $this->assertTrue(ChangeOnlineOrder::changeable($order));
    }

    public function test_a_new_number_after_points_were_used_only_offers_lepas(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order->refresh(), $order->revision, $this->staff, ['customer_phone' => '0800 0000 0202']);
        $this->calls = [];
        $this->get(route('admin.orders.show', $order))->assertSee('Nomor berubah. Lepas dulu.')->assertSee('data-member-release', false)->assertDontSee('name="points"', false);
        $this->assertSame([], $this->calls);
    }

    public function test_a_non_member_and_an_app_that_does_not_answer(): void
    {
        $order = $this->memberOrder();
        $this->member = false;
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('Belum member.')->assertDontSee('name="points"', false);
        $this->member = true;
        $this->walletDown = true;
        $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('Qammaris App tidak menjawab. Muat ulang.');
    }

    public function test_a_stale_page_asks_nothing_of_the_app(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision - 1, 'points' => 10])
            ->assertSessionHas('order_notice.type', 'conflict');
        $this->assertFalse(collect($this->calls)->contains('method', 'PUT'));
        $this->assertNull($order->refresh()->member_redemption_pending);
    }

    public function test_a_cancelled_order_keeps_its_line_and_the_app_gives_back_on_its_own(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $this->calls = [];
        $order = app(OnlineOrderFulfillment::class)->cancel($order->refresh(), $order->revision, OrderActor::user($this->staff), 'Customer batal uji');
        $this->assertSame('cancelled', $order->lifecycle);
        $this->assertSame([], $this->calls, 'the App releases when it reads the cancelled order');
        $this->assertSame('cancelled', $this->served($order)->lifecycle);
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-member-release', false);
    }

    private function memberOrder(array $details = []): OnlineOrder
    {
        return $this->v2Order('pickup', ['customer_name' => 'UJI Member Sintetis', 'customer_phone' => self::PHONE] + $details);
    }

    private function served(OnlineOrder $order): object
    {
        return $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
    }

    /** A small stand-in for the App's wallet and redemption endpoints (App plan 0040). */
    private function app(HttpRequest $request)
    {
        $body = json_decode($request->body() ?: '[]', true) ?? [];
        $this->calls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $body];
        $vouchers = [
            self::STAMP => ['kind' => 'stamp', 'label' => 'Hadiah stamp', 'value' => 100000, 'min_spend' => 300000, 'expires_on' => '2027-01-31'],
            self::TIER => ['kind' => 'tier', 'label' => 'Voucher Platinum', 'value' => 50000, 'min_spend' => 300000, 'expires_on' => '2027-02-10'],
        ];
        if (str_ends_with($request->url(), '/members/wallet')) {
            if ($this->walletDown) {
                return Http::response('', 503);
            }

            return Http::response(['data' => $this->member ? [
                'member' => true, 'name' => 'UJI Member Sintetis', 'tier' => 'gold',
                'points' => ['balance' => $this->balance, 'applied' => $this->held['points'], 'rupiah_per_point' => 250],
                'vouchers' => collect($vouchers)->map(fn ($voucher, $id) => ['id' => $id] + $voucher + ['applied' => in_array($id, $this->held['vouchers'], true)])->values()->all(),
            ] : ['member' => false]]);
        }
        if (str_ends_with($request->url(), '/member-redemption')) {
            if ($this->fail === 'timeout') {
                // The App applies it, but the answer never arrives.
                if ($request->method() === 'PUT') {
                    $this->held = ['points' => $body['points'], 'vouchers' => $body['voucher_ids']];
                }
                throw new ConnectionException('timed out');
            }
            if ($this->fail !== null) {
                return Http::response(['error' => ['code' => $this->fail, 'message' => 'x']], 409);
            }
            if ($request->method() === 'DELETE') {
                $released = $this->held['points'] > 0 || $this->held['vouchers'] !== [];
                $this->balance += $this->held['points'];
                $this->held = ['points' => 0, 'vouchers' => []];

                return Http::response(['data' => ['released' => $released, 'balance_after' => $this->balance]]);
            }
            $this->balance += $this->held['points'] - $body['points'];
            $this->held = ['points' => $body['points'], 'vouchers' => $body['voucher_ids']];
            $used = collect($body['voucher_ids'])->map(fn ($id) => ['id' => $id, 'kind' => $vouchers[$id]['kind'], 'label' => $vouchers[$id]['label'], 'discount' => $vouchers[$id]['value']])->values()->all();
            $voucherDiscount = (int) collect($used)->sum('discount');

            return Http::response(['data' => [
                'points' => $body['points'], 'points_discount' => $body['points'] * 250, 'vouchers' => $used, 'voucher_discount' => $voucherDiscount,
                'discount' => $body['points'] * 250 + $voucherDiscount, 'balance_after' => $this->balance,
            ]]);
        }

        return Http::response('', 503);
    }
}
