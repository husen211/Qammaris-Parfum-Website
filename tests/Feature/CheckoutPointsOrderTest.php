<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Actions\Orders\RecordOnlineOrderMoney;
use App\Exceptions\InvalidOrderTransition;
use App\Exceptions\MemberRedemptionUnanswered;
use App\Exceptions\OnlineOrderRejected;
use App\Exceptions\PaymentMethodMissing;
use App\Jobs\SendAdminPush;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderAdjustment;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\OrderActor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\FakesMemberApp;
use Tests\TestCase;

/**
 * MEMBER-03 (Owner 2026-12-24): a customer who proved their number uses their own points and vouchers at the website
 * checkout. The order is stored first and Qammaris App is asked after it, so an order never fails because of points.
 */
class CheckoutPointsOrderTest extends TestCase
{
    use BuildsV2Orders, FakesMemberApp, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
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

    public function test_the_buyers_points_and_vouchers_come_off_a_new_order(): void
    {
        [$order, , $created, $refused] = $this->checkout($this->member(120, [self::TIER], 80000), ['customer_name' => 'UJI Penerima', 'customer_phone' => '080000000202', 'buyer_phone' => self::MEMBER]);

        $this->assertSame([true, null], [$created, $refused]);
        $this->assertSame(['UJI Member Sintetis', self::MEMBER, 'UJI Penerima'], [$order->buyer_name, $order->buyer_phone, $order->customer_name]);
        $this->assertTrue(MemberBenefits::numberProven($order), 'the code proved whose number it is');
        // One request, after the order was stored, in the customer's name.
        $this->assertCount(1, $this->calls);
        $this->assertSame(['order_number' => $order->code, 'phone' => self::MEMBER, 'goods_total' => 400000, 'points' => 120, 'voucher_ids' => [self::TIER], 'actor_name' => 'Customer'], $this->calls[0]['body']);

        $row = $order->memberRedemption();
        $this->assertSame(['-80000.00', 'approved', null, null], [$row->amount, $row->status, $row->requested_by, $row->decided_by]);
        $this->assertNull($order->member_redemption_pending);
        $this->assertSame(['320000.00', 'unpaid', true], [$order->customerTotal(), $order->payment_status, $order->customerCanPay()]);
        $event = $order->events()->where('kind', 'member_redeem_applied')->sole();
        $this->assertSame(['customer', null, '-Rp 80.000 · 120 poin · Voucher Platinum'], [$event->actor_type, $event->actor_user_id, $event->note]);
        Queue::assertPushed(SendAdminPush::class, fn (SendAdminPush $push) => str_contains($push->payload['body'], 'Rp 320.000'));
        Queue::assertPushed(SendAdminPush::class, 1);

        // Staff can change it afterwards like any other member order.
        app(MemberRedemptions::class)->apply($order, $order->revision, $this->staff, 40, []);
        $this->assertSame(['-10000.00', $this->staff->id], [$order->fresh()->memberRedemption()->amount, $order->fresh()->memberRedemption()->decided_by]);
    }

    public function test_a_proven_number_without_points_only_names_the_buyer(): void
    {
        // The buyer receives it: there is no second name to keep.
        [$order] = $this->checkout($this->member(0, [], 0));
        $this->assertSame([null, null, true], [$order->buyer_name, $order->buyer_phone, MemberBenefits::numberProven($order)]);

        [$order] = $this->checkout($this->member(0, [], 0, null), ['customer_phone' => '080000000202', 'buyer_phone' => self::MEMBER]);
        $this->assertSame([null, self::MEMBER, true], [$order->buyer_name, $order->buyer_phone, MemberBenefits::numberProven($order)]);

        // A number that was only typed proves nothing.
        [$order] = $this->checkout(null);
        $this->assertFalse(MemberBenefits::numberProven($order));
        $this->assertSame([], $this->calls);
    }

    public function test_a_refusal_keeps_the_order_at_the_full_price_and_says_why(): void
    {
        foreach ([
            'POINTS_INSUFFICIENT' => ['Poin & voucher tidak terpakai: poin Anda tidak cukup.', 'Poin member tidak cukup.'],
            'VOUCHER_UNAVAILABLE' => ['Poin & voucher tidak terpakai: voucher sudah tidak berlaku.', 'Voucher sudah tidak bisa dipakai. Muat ulang.'],
            'switched_off' => ['Poin & voucher tidak terpakai.', 'Poin member belum aktif di Qammaris App.'],
        ] as $answer => [$customer, $staff]) {
            $this->fail = $answer;
            [$order, , $created, $refused] = $this->checkout($this->member(1600, [], 400000), ['payment_preference' => null]);

            $this->assertSame([true, $customer], [$created, $refused]);
            $this->assertNull($order->member_redemption_pending, 'nothing was used, so nothing has to go back');
            $this->assertSame(['400000.00', 'unpaid', null, true], [$order->customerTotal(), $order->payment_status, $order->payment_preference, $order->customerCanPay()]);
            $event = $order->events()->where('kind', 'member_redeem_refused')->sole();
            $this->assertSame(['customer', $staff], [$event->actor_type, $event->note]);
        }
        $this->assertSame(['PUT', 'PUT', 'PUT'], array_column($this->calls, 'method'));
        Queue::assertPushed(SendAdminPush::class, fn (SendAdminPush $push) => str_contains($push->payload['body'], 'Rp 400.000'));
    }

    public function test_the_app_is_not_asked_once_the_switch_is_off(): void
    {
        config(['orders.member_redeem.enabled' => false]);
        [$order, , , $refused] = $this->checkout($this->member(120, [], 30000));
        $this->assertSame('Poin & voucher tidak terpakai.', $refused);
        $this->assertSame([null, []], [$order->member_redemption_pending, $this->calls]);

        // Never the points of a number that is not the proven one.
        config(['orders.member_redeem.enabled' => true]);
        [$order, , , $refused] = $this->checkout($this->member(120, [], 30000), ['customer_phone' => '080000000202']);
        $this->assertSame(['Poin & voucher tidak terpakai.', '400000.00', []], [$refused, $order->customerTotal(), $this->calls]);
    }

    public function test_without_an_answer_the_order_waits_and_nobody_pays_an_uncertain_total(): void
    {
        [$order, $token, $created, $refused] = $this->unanswered();

        $this->assertSame([true, null], [$created, $refused], 'no answer is not a refusal');
        $order->refresh();
        $pending = $order->member_redemption_pending;
        $this->assertSame(['apply', 120, [self::TIER], true, 'Customer', 'customer'], [$pending['action'], $pending['points'], $pending['voucher_ids'], $pending['unsure'], $pending['by'], $pending['source']]);
        $this->assertSame([false, false], [$order->totalIsCertain(), $order->customerCanPay()]);
        Queue::assertPushed(SendAdminPush::class, 1);

        // Neither the customer's ways to pay nor the 48-hour clock start on a total that can still change.
        $this->post(route('orders.customer.pay', $token), ['payment_preference' => 'transfer'])->assertSessionHas('error', 'Pembayaran untuk pesanan ini belum dibuka atau sudah selesai.');
        $this->post(route('orders.customer.payment-method', $token), ['payment_preference' => 'transfer'])->assertSessionHas('error');
        $order->forceFill(['payment_due_at' => now()->subHour()])->save();
        $this->artisan('qammaris:orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(['draft', null], [$order->refresh()->lifecycle, $order->payment_due_at]);

        // Staff can confirm the order, but not record a payment or pack it yet.
        $order = app(OnlineOrderFulfillment::class)->confirmWebsiteOrder($order, $order->revision, OrderActor::user($this->staff));
        try {
            app(RecordOnlineOrderMoney::class)->recordPayment($order, $order->revision, $this->staff, '400000', 'transfer', 'proof_in_chat');
            $this->fail('No payment on an uncertain total.');
        } catch (OnlineOrderRejected $rejected) {
            $this->assertSame(MemberRedemptions::PENDING, $rejected->getMessage());
        }
    }

    public function test_a_repeated_checkout_sends_nothing_twice(): void
    {
        $key = (string) Str::uuid();
        [$first] = $this->checkout($this->member(120, [], 30000), [], $key);
        [$again, , $created, $refused] = $this->checkout($this->member(120, [], 30000), [], $key);
        $this->assertSame([$first->id, false, null], [$again->id, $created, $refused]);
        $this->assertCount(1, $this->calls);

        // Also while the first one still waits for the App.
        $this->fail = 'timeout';
        $key = (string) Str::uuid();
        $this->checkout($this->member(120, [], 30000), [], $key);
        $this->fail = null;
        [$again, , $created] = $this->checkout($this->member(120, [], 30000), [], $key);
        $this->assertSame([false, true], [$created, $again->member_redemption_pending !== null]);
        $this->assertCount(2, $this->calls);
        Queue::assertPushed(SendAdminPush::class, 2);
    }

    public function test_an_answer_that_cannot_be_stored_never_loses_the_order(): void
    {
        $failure = null;
        OnlineOrderAdjustment::creating(function () use (&$failure): void {
            if ($failure) {
                throw $failure;
            }
        });
        foreach ([[new QueryException('mysql', 'insert', [], new RuntimeException('synthetic')), 0], [new LogicException('synthetic'), 1]] as [$failure, $reported]) {
            $exceptions = Exceptions::fake();
            [$order, , $created, $refused] = $this->checkout($this->member(120, [], 30000));
            $exceptions->assertReportedCount($reported);
            $this->assertSame([true, null], [$created, $refused]);
            $this->assertNotNull($order->fresh()->member_redemption_pending);
            $this->assertFalse($order->fresh()->totalIsCertain());

            // The next try finds the points held by this order at the App and stores them.
            $failure = null;
            app(MemberRedemptions::class)->settleForCustomer($order);
            $this->assertSame(['-30000.00', null], [$order->fresh()->memberRedemption()->amount, $order->fresh()->member_redemption_pending]);
        }
    }

    public function test_a_way_to_pay_is_needed_unless_points_cover_the_whole_final_total(): void
    {
        $without = ['payment_preference' => null];
        foreach ([
            'nothing covers it' => [null, $without],
            'points cover a part' => [$this->member(120, [], 30000), $without],
            'the paperbag is left' => [$this->member(1600, [], 400000), $without + ['packaging' => 'paperbag']],
            'ongkir is still to come' => [$this->member(1600, [], 400000), $without + ['fulfillment' => 'intercity', 'address' => 'Jl. Sintetis 1', 'postcode' => '90111']],
        ] as $case => [$member, $details]) {
            try {
                $this->checkout($member, $details);
                $this->fail($case);
            } catch (PaymentMethodMissing $missing) {
                $this->assertSame('Pilih metode pembayaran.', $missing->getMessage());
            }
        }
        $this->assertSame([0, []], [OnlineOrder::count(), $this->calls]);

        [$order] = $this->checkout($this->member(1600, [], 400000), $without);
        $this->assertSame(['0.00', null, 'paid'], [$order->customerTotal(), $order->payment_preference, $order->payment_status]);
    }

    public function test_asking_again_settles_it(): void
    {
        [$order] = $this->unanswered();
        $this->fail = null;
        [$settled, $refused] = app(MemberRedemptions::class)->settleForCustomer($order);
        $this->assertSame([null, null, '-80000.00', '320000.00'], [$refused, $settled->member_redemption_pending, $settled->memberRedemption()->amount, $settled->customerTotal()]);
        $this->assertSame([120, 1880], [$this->held['points'], $this->balance], 'the points left the member once');

        // Settled: another press, tab or run of the command does nothing.
        $this->calls = [];
        app(MemberRedemptions::class)->settleForCustomer($order);
        app(MemberRedemptions::class)->withdrawForCustomer($order);
        $this->artisan('qammaris:orders:settle-member-points')->assertSuccessful();
        $this->assertSame([], $this->calls);
        $this->assertSame($settled->revision, $order->fresh()->revision);
    }

    public function test_an_unanswered_try_is_written_once(): void
    {
        [$order] = $this->unanswered();
        $revision = $order->fresh()->revision;
        foreach ([1, 2] as $try) {
            try {
                app(MemberRedemptions::class)->settleForCustomer($order);
                $this->fail('The App did not answer.');
            } catch (MemberRedemptionUnanswered) {
                $this->assertSame($revision, $order->fresh()->revision, 'staff forms stay fresh and the App gets no notice every minute');
            }
        }
    }

    public function test_refused_after_an_unanswered_try_everything_goes_back(): void
    {
        [$order] = $this->unanswered();
        $this->calls = [];
        $this->fail = ['PUT' => 'VOUCHER_UNAVAILABLE'];
        [$order, $refused] = app(MemberRedemptions::class)->settleForCustomer($order);

        $this->assertSame('Poin & voucher tidak terpakai: voucher sudah tidak berlaku.', $refused);
        $this->assertSame(['PUT', 'DELETE'], array_column($this->calls, 'method'), 'the App held what it had not answered for');
        $this->assertSame('Customer', $this->calls[1]['body']['actor_name']);
        $this->assertSame([0, []], [$this->held['points'], $this->held['vouchers']]);
        $this->assertSame([null, null, '400000.00', true], [$order->member_redemption_pending, $order->memberRedemption(), $order->customerTotal(), $order->customerCanPay()]);
        $this->assertSame(['created', 'member_redeem_refused'], $order->events()->pluck('kind')->all(), 'one line says why');
    }

    public function test_the_full_price_is_certain_even_when_giving_back_gets_no_answer(): void
    {
        [$order] = $this->unanswered();
        $this->fail = ['PUT' => 'POINTS_INSUFFICIENT', 'DELETE' => 'timeout'];
        try {
            app(MemberRedemptions::class)->settleForCustomer($order);
            $this->fail('The App did not answer.');
        } catch (MemberRedemptionUnanswered) {
        }
        $order->refresh();
        $this->assertSame(['release', 'POINTS_INSUFFICIENT', 'customer'], [$order->member_redemption_pending['action'], $order->member_redemption_pending['refused'], $order->member_redemption_pending['source']]);
        $this->assertSame([true, true, '400000.00'], [$order->totalIsCertain(), $order->customerCanPay(), $order->customerTotal()]);
        $this->assertSame('Poin & voucher tidak terpakai: poin Anda tidak cukup.', MemberRedemptions::customerNotice($order));

        // The customer pays; packing waits until the App took everything back.
        $order = app(OnlineOrderFulfillment::class)->confirmWebsiteOrder($order, $order->revision, OrderActor::user($this->staff));
        $order = $this->payInFull($order, $this->staff);
        $this->assertSame(['paid', null], [$order->payment_status, MemberRedemptions::customerNotice($order)]);
        $this->assertCannotPack($order);

        // A refusal here changes nothing either; the App's answer ends it, with nothing more to say.
        $this->fail = ['DELETE' => 'WEBSITE_SYNC_DISABLED'];
        $this->artisan('qammaris:orders:settle-member-points')->assertSuccessful();
        $this->assertSame('release', $order->refresh()->member_redemption_pending['action']);
        $this->fail = null;
        $this->artisan('qammaris:orders:settle-member-points')->assertSuccessful();
        $this->assertNull($order->refresh()->member_redemption_pending);
        $this->assertSame(1, $order->events()->where('kind', 'like', 'member_redeem_%')->count());
        $this->assertSame('packed', $this->pack($order)->preparation_status);
    }

    public function test_the_customer_can_go_on_without_points(): void
    {
        [$order] = $this->unanswered();
        $this->calls = [];
        $this->fail = null;
        $order = app(MemberRedemptions::class)->withdrawForCustomer($order);
        $this->assertSame(['DELETE'], array_column($this->calls, 'method'));
        $this->assertSame([null, null, '400000.00', true, null], [$order->member_redemption_pending, $order->memberRedemption(), $order->customerTotal(), $order->customerCanPay(), MemberRedemptions::customerNotice($order)]);
        $event = $order->events()->where('kind', 'member_redeem_released')->sole();
        $this->assertSame(['customer', 'Poin & voucher tidak jadi dipakai'], [$event->actor_type, $event->note]);
    }

    public function test_going_on_without_points_is_not_undone_by_another_tab(): void
    {
        [$order] = $this->unanswered();
        $this->calls = [];
        foreach ([1, 2] as $press) {
            try {
                app(MemberRedemptions::class)->withdrawForCustomer($order);
                $this->fail('The App did not answer.');
            } catch (MemberRedemptionUnanswered) {
                $revision ??= $order->fresh()->revision;
                $this->assertSame([true, $revision], [$order->fresh()->customerCanPay(), $order->fresh()->revision]);
            }
        }
        // "Coba lagi" in a tab that still shows the old state repeats what the customer decided last.
        $this->fail = null;
        app(MemberRedemptions::class)->settleForCustomer($order);
        $this->assertSame(['DELETE', 'DELETE', 'DELETE'], array_column($this->calls, 'method'));
        $this->assertSame([null, '400000.00'], [$order->fresh()->member_redemption_pending, $order->fresh()->customerTotal()]);
    }

    public function test_the_switch_going_off_gives_back_what_was_asked_before(): void
    {
        [$order] = $this->unanswered();
        $this->calls = [];
        $this->fail = null;
        config(['orders.member_redeem.enabled' => false]);
        [$order, $refused] = app(MemberRedemptions::class)->settleForCustomer($order);
        $this->assertSame(['Poin & voucher tidak terpakai.', ['DELETE'], null], [$refused, array_column($this->calls, 'method'), $order->member_redemption_pending]);

        // Without the App key nobody can answer, but the customer can pay the full price.
        config(['orders.member_redeem.enabled' => true]);
        [$order] = $this->unanswered();
        config(['qammaris_app.api_key' => null]);
        try {
            app(MemberRedemptions::class)->settleForCustomer($order);
            $this->fail('There is no App to ask.');
        } catch (MemberRedemptionUnanswered) {
            $this->assertSame(['release', true], [$order->fresh()->member_redemption_pending['action'], $order->fresh()->customerCanPay()]);
        }
    }

    public function test_staff_can_take_over_and_then_the_customer_no_longer_can(): void
    {
        [$order] = $this->unanswered();
        try {
            app(MemberRedemptions::class)->apply($order->fresh(), $order->fresh()->revision, $this->staff, 40, []);
            $this->fail('The App did not answer.');
        } catch (MemberRedemptionUnanswered $unanswered) {
            $this->assertSame(MemberRedemptions::UNSURE, $unanswered->getMessage());
        }
        $this->calls = [];
        $this->fail = null;
        app(MemberRedemptions::class)->settleForCustomer($order);
        app(MemberRedemptions::class)->withdrawForCustomer($order);
        $this->artisan('qammaris:orders:settle-member-points')->assertSuccessful();
        $this->assertSame([], $this->calls, 'a request of staff is theirs to repeat');
        $this->assertSame(40, $order->fresh()->member_redemption_pending['points']);

        // Lepas by staff on the customer's own request, with the member's name for it in the history.
        [$order] = $this->unanswered();
        $this->fail = null;
        $order = app(MemberRedemptions::class)->release($order->fresh(), $order->fresh()->revision, $this->staff);
        $this->assertSame([null, '400000.00'], [$order->member_redemption_pending, $order->customerTotal()]);
        $this->assertSame([$this->staff->id, 'Poin & voucher tidak jadi dipakai'], array_values($order->events()->where('kind', 'member_redeem_released')->sole()->only(['actor_user_id', 'note'])));
    }

    public function test_the_command_repeats_customers_requests_until_the_app_stops_answering(): void
    {
        $waiting = [];
        foreach (range(1, 3) as $number) {
            [$waiting[]] = $this->unanswered();
        }
        [$closed] = $this->unanswered();
        app(OnlineOrderFulfillment::class)->cancel($closed->fresh(), $closed->fresh()->revision, OrderActor::user($this->staff), 'Customer batal uji');
        $this->calls = [];

        // The App is still down: one question is enough to know.
        $this->artisan('qammaris:orders:settle-member-points')->expectsOutputToContain('Settled 0 of 3')->assertSuccessful();
        $this->assertCount(1, $this->calls);

        $this->fail = null;
        $this->artisan('qammaris:orders:settle-member-points', ['--limit' => 2])->expectsOutputToContain('Settled 2 of 2')->assertSuccessful();
        $this->artisan('qammaris:orders:settle-member-points')->expectsOutputToContain('Settled 1 of 1')->assertSuccessful();
        foreach ($waiting as $order) {
            $this->assertSame([null, '320000.00'], [$order->fresh()->member_redemption_pending, $order->fresh()->customerTotal()]);
        }
        $this->assertNotNull($closed->fresh()->member_redemption_pending, 'the App gives back a cancelled order\'s points by itself');
    }

    /** @return array{0: OnlineOrder, 1: string, 2: bool, 3: ?string} an order whose points the App took without saying so */
    private function unanswered(): array
    {
        $this->fail = 'timeout';

        return $this->checkout($this->member(120, [self::TIER], 80000));
    }

    /** @param  list<string>  $vouchers */
    private function member(int $points, array $vouchers, int $discount, ?string $name = 'UJI Member Sintetis'): array
    {
        return ['phone' => self::MEMBER, 'name' => $name, 'points' => $points, 'voucher_ids' => $vouchers, 'discount' => $discount];
    }

    private function checkout(?array $member, array $details = [], ?string $key = null): array
    {
        $lines = ProductVariant::findMany(array_keys($this->orderLines()))
            ->mapWithKeys(fn (ProductVariant $variant) => [$variant->id => ['quantity' => $this->orderLines[$variant->id], 'price' => (string) $variant->price, 'stock_checked' => true]])->all();

        return app(CreateOnlineOrder::class)->fromWebsiteCheckout($lines, $details + [
            'customer_name' => 'UJI Member Sintetis', 'customer_phone' => self::PHONE, 'buyer_phone' => null, 'fulfillment' => 'pickup',
            'packaging' => 'no_paperbag', 'payment_preference' => 'transfer', 'member' => $member,
        ], $key ?? (string) Str::uuid());
    }

    private function pack(OnlineOrder $order): OnlineOrder
    {
        return app(OnlineOrderFulfillment::class)->pack($order, $order->revision, OrderActor::user($this->staff), $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all());
    }

    private function assertCannotPack(OnlineOrder $order): void
    {
        try {
            $this->pack($order);
            $this->fail('Packing waits for the App.');
        } catch (InvalidOrderTransition $refused) {
            $this->assertSame(MemberRedemptions::PENDING, $refused->getMessage());
        }
    }
}
