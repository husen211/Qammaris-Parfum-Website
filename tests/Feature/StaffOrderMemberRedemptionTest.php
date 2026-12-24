<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOnlineOrder;
use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RecordOnlineOrderMoney;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\OnlineOrderRejected;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderAdjustment;
use App\Models\User;
use App\Support\OnlineOrderLabels;
use App\Support\OnlineOrderMessages;
use App\Support\OrderActor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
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

    /**
     * Next answer for PUT/DELETE: null = normal; 'timeout', 'bad_gateway' or 'malformed' (the App applied it, the answer
     * is lost or broken); 'switched_off' (the App's own 503, nothing applied); or an App error code (409).
     */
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
        $this->assertSame('-Rp 80.000 · 120 poin · Voucher Platinum', $order->events()->where('kind', 'member_redeem_applied')->value('note'));

        // The page shows it on its own line and keeps the form filled with what is used; other goods wait for Lepas.
        $this->get(route('admin.orders.show', $order))->assertOk()
            ->assertSeeInOrder(['Poin &amp; voucher member', '-Rp 80.000', 'Total', 'Rp 320.000'], false)
            ->assertSee('data-change-order>', false)->assertSee('value="120"', false);
        $this->get(route('admin.orders.v2.edit', $order))->assertOk()->assertSee(MemberRedemptions::LOCKS_CHANGES);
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
        $this->assertSame('Poin & voucher dikembalikan ke member · 40 poin · Hadiah stamp (Rp 110.000)', $order->events()->where('kind', 'member_redeem_released')->value('note'));
        $this->assertNull($this->served($order)->totals->member_redemption);
    }

    /** Production MariaDB refuses a longer kind and rolls the whole save back (QAM-0077, 2026-12-15); SQLite here does not. */
    public function test_every_order_event_kind_fits_its_column(): void
    {
        $kinds = array_keys((new \ReflectionClassConstant(OnlineOrderLabels::class, 'EVENTS'))->getValue());
        $this->assertContains('member_redeem_applied', $kinds);
        $this->assertContains('member_redeem_released', $kinds);
        $this->assertSame([], array_values(array_filter($kinds, fn (string $kind) => strlen($kind) > 24)));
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
        $this->get(route('admin.orders.show', $order))->assertSee(MemberRedemptions::PENDING)->assertSee('data-member-release', false);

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

    public function test_only_open_orders_whose_number_staff_know_take_points(): void
    {
        $this->actingAs($this->staff);

        // Already paid (QC 2026-12-13): points still go on until packing; the extra money is returned like after a Potongan.
        $paid = $this->payInFull($this->memberOrder(), $this->staff);
        $this->get(route('admin.orders.show', $paid))->assertSee('name="points"', false);
        $this->post(route('admin.orders.v2.member-redemption', $paid), ['revision' => $paid->revision, 'points' => 40])->assertSessionHas('order_notice.type', 'success');
        $paid->refresh();
        $this->assertSame(10000, OnlineOrderAdjustments::overpaidCents($paid) / 100);
        $this->assertStringContainsString('lebih bayar Rp 10.000', $paid->events()->where('kind', 'member_redeem_applied')->latest('id')->value('note'));
        $this->get(route('admin.orders.show', $paid))->assertSee('Customer lebih bayar');

        // A number the customer typed on the link is not proof whose points they are.
        $typed = $this->memberOrder();
        $typed->events()->create(['kind' => 'customer_number_set', 'stage' => $typed->stage, 'actor_type' => 'customer', 'note' => 'Nomor HP diisi customer di link pesanan']);
        $this->post(route('admin.orders.v2.member-redemption', $typed), ['revision' => $typed->revision, 'points' => 10])->assertSessionHas('order_notice.type', 'error');

        // MEMBER-03: nor is one typed at the website checkout (OrderBuyerTest matches it with the chat).
        $website = $this->memberOrder();
        $website->forceFill(['created_by' => null])->save();
        $this->get(route('admin.orders.show', $website))->assertDontSee('data-member-redemption', false);
        $this->post(route('admin.orders.v2.member-redemption', $website), ['revision' => $website->revision, 'points' => 10])->assertSessionHas('order_notice.message', MemberRedemptions::NUMBER_UNPROVEN);

        // The switch off: nothing is asked of the App.
        config(['orders.member_redeem.enabled' => false]);
        $this->calls = [];
        $order = $this->memberOrder();
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-member-redemption', false);
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 10])->assertSessionHas('order_notice.type', 'error');
        $this->assertSame([], $this->calls);
        $this->assertNull($order->refresh()->member_redemption_pending);
    }

    public function test_after_payment_points_can_change_until_packing_ends_it(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $order = $this->payInFull($order->refresh(), $this->staff);
        // "Lepas, ubah, pakai lagi" works after the payment too.
        $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('name="points"', false)->assertSee('value="80"', false)->assertDontSee('data-member-applied', false);
        $this->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->refresh()->revision])->assertSessionHas('order_notice.type', 'success');
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->refresh()->revision, 'points' => 80])->assertSessionHas('order_notice.type', 'success');

        $this->calls = [];
        $order->refresh()->forceFill(['preparation_status' => 'packed'])->save();
        $this->get(route('admin.orders.show', $order))->assertDontSee('name="points"', false);
        $this->assertSame([], $this->calls, 'no balance is read once points can no longer change');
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

    public function test_a_new_number_after_points_were_used_keeps_the_member_as_the_buyer(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        // MEMBER-03: whoever staff type as the recipient, the points stay with the member who gave them, who is still the buyer.
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order->refresh(), $order->revision, $this->staff, ['customer_phone' => '0800 0000 0202']);
        $this->assertSame([self::MEMBER, 'UJI Member Sintetis', '0800 0000 0202'], [$order->buyer_phone, $order->buyer_name, $order->customer_phone]);
        $this->assertSame(self::MEMBER, $this->served($order)->member->phone);
        $this->get(route('admin.orders.show', $order))->assertDontSee('Nomor berubah.')->assertSee('name="points"', false);

        // An order from before MEMBER-03 can already have another number next to those points: only Lepas is offered.
        $order->forceFill(['buyer_name' => null, 'buyer_phone' => null])->saveQuietly();
        $this->calls = [];
        // Tandai Lunas says so as well, and still goes through: a note, never a refusal.
        $this->get(route('admin.orders.show', $order))->assertSee('Nomor berubah. Lepas dulu.')->assertSee('data-member-release', false)->assertDontSee('name="points"', false)
            ->assertSee('Nomor berubah. Poin &amp; voucher di pesanan ini milik nomor lama.', false);
        $this->assertSame([], $this->calls);
        $this->post(route('admin.orders.v2.payments', $order), ['revision' => $order->revision, 'amount' => (string) (int) $order->customerTotal(), 'payment_method' => 'transfer', 'recorded_in_majoo' => '1'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('paid', $order->refresh()->payment_status);
        // Recording that member as the buyer puts it right, also once the points are locked; nobody else can take them.
        $order->forceFill(['preparation_status' => 'packed'])->saveQuietly();
        $buyer = fn (string $phone) => ['revision' => $order->refresh()->revision, '_section' => 'pemesan', 'buyer_name' => 'UJI Member Sintetis', 'buyer_phone' => $phone];
        $this->post(route('admin.orders.v2.buyer', $order), $buyer('080055550303'))->assertSessionHas('order_notice.message', MemberRedemptions::LOCKS_BUYER_FOR_GOOD);
        $this->post(route('admin.orders.v2.buyer', $order), $buyer(self::PHONE))->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(self::MEMBER, $order->refresh()->buyer_phone);
        $this->get(route('admin.orders.show', $order))->assertDontSee('Nomor berubah.');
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

    public function test_price_adjustments_wait_until_points_go_back(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $this->get(route('admin.orders.show', $order))->assertSee(MemberRedemptions::LOCKS_ADJUSTMENTS)->assertDontSee('Terapkan penyesuaian');
        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->refresh()->revision, '_section' => 'harga', 'direction' => 'discount', 'amount' => '10000', 'reason' => 'Potongan uji sintetis'])
            ->assertSessionHas('order_notice.message', MemberRedemptions::LOCKS_ADJUSTMENTS);
        $this->assertSame(1, $order->refresh()->adjustments()->count());

        // An older pending request cannot be approved while points are on either.
        $pending = $order->adjustments()->create(['amount' => '-5000.00', 'reason' => 'Permintaan lama uji', 'requested_by' => $this->staff->id, 'status' => 'pending']);
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        try {
            app(OnlineOrderAdjustments::class)->approve($order->refresh(), $order->revision, $admin, $pending->id);
            $this->fail('approved while points are on the order');
        } catch (InvalidOrderTransition $refused) {
            $this->assertSame(MemberRedemptions::LOCKS_ADJUSTMENTS, $refused->getMessage());
        }
        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertSee('Permintaan lama uji')->assertDontSee('>Setujui</button>', false);
        $this->actingAs($this->staff);

        $this->post(route('admin.orders.v2.member-redemption.release', $order), ['revision' => $order->refresh()->revision]);
        $this->post(route('admin.orders.v2.adjustments', $order), ['revision' => $order->refresh()->revision, '_section' => 'harga', 'direction' => 'discount', 'amount' => '10000', 'reason' => 'Potongan uji sintetis'])
            ->assertSessionHas('order_notice.type', 'success');
    }

    public function test_ongkir_still_changes_other_goods_wait_and_a_packed_order_takes_a_potongan(): void
    {
        $this->actingAs($this->staff);
        $order = $this->memberOrder();
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $order->refresh()->load('items');
        $lines = $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'variant_id' => $item->variant_id, 'quantity' => $item->quantity])->all();
        $more = $lines;
        $more[0]['quantity']++;

        // Other goods: Lepas first (the App checked the points on these goods).
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->revision, 'fulfillment' => 'pickup', 'items' => $more])
            ->assertSessionHas('change_error', MemberRedemptions::LOCKS_CHANGES);
        $this->assertSame(array_column($lines, 'quantity'), $order->refresh()->items->pluck('quantity')->all());

        // Delivery and ongkir are outside the points base.
        $this->post(route('admin.orders.v2.change', $order), [
            'revision' => $order->revision, 'items' => $lines, 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 1, Palu',
            'location_url' => '-0.9012345, 119.8701234', 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer',
        ])->assertSessionHas('order_change.message');
        $order->refresh();
        $this->assertSame(['local_delivery', '-20000.00'], [$order->fulfillment, $order->memberRedemption()->amount]);

        // Packed: the App counts the points as sold. A Potongan (damaged goods) works as before; other goods need a cancel.
        $packed = $this->payInFull($this->memberOrder(), $this->staff);
        $this->post(route('admin.orders.v2.member-redemption', $packed), ['revision' => $packed->revision, 'points' => 40]);
        $packed = app(OnlineOrderFulfillment::class)->pack($packed->refresh(), $packed->revision, OrderActor::user($this->staff), $packed->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
        $this->get(route('admin.orders.show', $packed))->assertSee('Terapkan penyesuaian')->assertDontSee(MemberRedemptions::LOCKS_ADJUSTMENTS);
        $this->post(route('admin.orders.v2.adjustments', $packed), ['revision' => $packed->revision, '_section' => 'harga', 'direction' => 'discount', 'amount' => '10000', 'reason' => 'Botol retak uji sintetis'])
            ->assertSessionHas('order_notice.type', 'success');
        $packedLines = $packed->refresh()->items->map(fn ($item) => ['line_id' => $item->line_id, 'variant_id' => $item->variant_id, 'quantity' => $item->quantity + 1])->all();
        $this->get(route('admin.orders.v2.edit', $packed))->assertSee(MemberRedemptions::LOCKED_AFTER_PACKING);
        $this->post(route('admin.orders.v2.change', $packed), ['revision' => $packed->revision, 'fulfillment' => 'pickup', 'items' => $packedLines])
            ->assertSessionHas('change_error', MemberRedemptions::LOCKED_AFTER_PACKING);
        $this->assertSame('packed', $packed->refresh()->preparation_status);
    }

    public function test_a_request_left_on_the_order_counts_as_unsure(): void
    {
        $order = $this->memberOrder();
        // The App applied it but saving the answer failed: the request stays on the order, not marked unsure.
        $failSave = true;
        OnlineOrderAdjustment::creating(function () use (&$failSave): void {
            if ($failSave) {
                throw new QueryException('mysql', 'insert', [], new RuntimeException('synthetic'));
            }
        });
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80])
            ->assertSessionHas('order_notice.message', MemberRedemptions::UNSURE);
        $failSave = false;
        $order->refresh();
        $this->assertSame([80, false], [$order->member_redemption_pending['points'], $order->member_redemption_pending['unsure']]);
        $this->assertSame(80, $this->held['points']);
        $this->get(route('admin.orders.show', $order))->assertSee(MemberRedemptions::UNSURE);
        $this->get(route('admin.orders.show', $order))->assertSee(MemberRedemptions::PENDING);

        // A refusal now must not clear it: the App still holds the 80 points.
        $this->fail = 'POINTS_INSUFFICIENT';
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 900])->assertSessionHas('order_notice.message', 'Poin member tidak cukup.');
        $this->assertTrue($order->refresh()->member_redemption_pending['unsure']);

        $this->fail = null;
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80])->assertSessionHas('order_notice.type', 'success');
        $this->assertNull($order->refresh()->member_redemption_pending);
        $this->assertSame('-20000.00', $order->memberRedemption()->amount);
    }

    public function test_without_the_app_key_held_points_say_so(): void
    {
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 80]);
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-member-app-missing', false);
        config(['qammaris_app.api_key' => null]);
        $this->get(route('admin.orders.show', $order))->assertSee('data-member-app-missing', false)->assertDontSee('data-member-release', false);
        $order->refresh()->forceFill(['member_redemption_pending' => ['action' => 'release', 'token' => 'x', 'unsure' => true]])->save();
        $this->get(route('admin.orders.show', $order))->assertSee('Poin &amp; voucher member belum pasti. Qammaris App belum tersambung.', false);
    }

    public function test_a_broken_or_lost_answer_is_unsure_and_the_apps_own_off_switch_is_a_refusal(): void
    {
        $this->actingAs($this->staff);
        foreach (['bad_gateway', 'malformed'] as $failure) {
            $order = $this->memberOrder();
            $this->fail = $failure;
            $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])
                ->assertSessionHas('order_notice.message', MemberRedemptions::UNSURE);
            $this->assertTrue($order->refresh()->member_redemption_pending['unsure'], $failure);
            $this->assertNull($order->memberRedemption());
        }

        $order = $this->memberOrder();
        $this->fail = 'switched_off';
        $this->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])
            ->assertSessionHas('order_notice.message', 'Poin member belum aktif di Qammaris App.');
        $this->assertNull($order->refresh()->member_redemption_pending);
    }

    public function test_a_blank_staff_name_is_sent_as_staf(): void
    {
        $this->staff->forceFill(['name' => '   '])->save();
        $order = $this->memberOrder();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.member-redemption', $order), ['revision' => $order->revision, 'points' => 40])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('Staf', collect($this->calls)->firstWhere('method', 'PUT')['body']['actor_name']);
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

        // An unanswered request on a cancelled order: no warning without a button to act on it.
        $order->forceFill(['member_redemption_pending' => ['action' => 'apply', 'points' => 1, 'voucher_ids' => [], 'token' => 'x', 'unsure' => true]])->save();
        $this->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('data-member-unsure', false);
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
            if (in_array($this->fail, ['timeout', 'bad_gateway', 'malformed'], true)) {
                // The App applies it, but no clear answer arrives.
                $this->held = $request->method() === 'PUT' ? ['points' => $body['points'], 'vouchers' => $body['voucher_ids']] : ['points' => 0, 'vouchers' => []];

                return match ($this->fail) {
                    'timeout' => throw new ConnectionException('timed out'),
                    'bad_gateway' => Http::response('<html>Bad gateway</html>', 502),
                    'malformed' => Http::response(['data' => ['points' => 'banyak']]),
                };
            }
            if ($this->fail === 'switched_off') {
                return Http::response(['error' => ['code' => 'MEMBER_BENEFITS_DISABLED', 'message' => 'x']], 503);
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
