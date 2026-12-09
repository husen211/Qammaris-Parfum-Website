<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderChangeRequests;
use App\Actions\Orders\OnlineOrderDetails;
use App\Models\OnlineOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/**
 * Contract r4.7 (Owner 2026-12-09, member tiers): the order names the number it counts for as a member, and the
 * ongkir a member tier waived. The App adds a paid order's goods to that member's spend.
 */
class OrderApiMemberPhoneTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SignsOrderApiRequests;

    /** Synthetic numbers. */
    private const PHONE = '0800 0000 0101';

    private const MEMBER = '6280000000101';

    private const OTHER = '0800 0000 0202';

    private const PIN = 'https://www.google.com/maps?q=-0.9012345,119.8701234';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->enableOrderApi();
        // The member number does not wait for the free-ongkir switch.
        config([
            'orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.member_benefits.enabled' => false,
            'orders.shipping_quotes.enabled' => true, 'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com',
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), '/members/benefits')) {
                return Http::response(['data' => ['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 300000]]]);
            }
            if (str_contains($request->url(), '/v1/rates/couriers')) {
                return Http::response(['success' => true, 'pricing' => [
                    ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 20500, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'hours'],
                ]]);
            }

            return Http::response('', 503);
        });
    }

    public function test_the_first_number_an_order_gets_is_the_number_it_counts_for(): void
    {
        $order = $this->v2Order('pickup', ['customer_phone' => self::PHONE]);
        $this->assertSame(self::MEMBER, $order->member_phone);

        $data = $this->served($order);
        $this->assertSame(self::MEMBER, $data->member->phone);
        $this->assertSame(self::PHONE, $data->fulfillment->recipient->phone, 'the recipient number stays as typed');
        $this->assertNull($data->totals->shipping_benefit);

        // No number yet: nothing to count for.
        $blank = $this->v2Order(null);
        $this->assertNull($blank->member_phone);
        $this->assertNull($this->served($blank)->member->phone);
        // The summaries of GET /orders carry no number.
        $this->assertStringNotContainsString(self::MEMBER, $this->orderApi('GET', '/orders')->assertOk()->getContent());
    }

    public function test_a_number_the_customer_changes_on_the_order_link_does_not_move_it(): void
    {
        $order = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE, 'location_url' => self::PIN]);
        $this->submitOnLink($order, self::OTHER);

        $data = $this->served($order->refresh());
        $this->assertSame(['080000000202', self::MEMBER], [$data->fulfillment->recipient->phone, $data->member->phone]);

        // An order from before the column: the API answers with the order's number, and the number it had stays
        // when the customer changes it.
        $older = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE, 'location_url' => self::PIN]);
        DB::table('online_orders')->where('id', $older->id)->update(['member_phone' => null]);
        $this->assertSame(self::MEMBER, $this->served($older->refresh())->member->phone);
        $this->submitOnLink($older, self::OTHER);
        $this->assertSame([self::MEMBER, self::MEMBER], [$older->refresh()->member_phone, $this->served($older)->member->phone]);

        // An order without a number counts for the first one typed on its link.
        $blank = $this->v2Order(null);
        $this->submitOnLink($blank, self::OTHER);
        $this->assertSame('6280000000202', $this->served($blank->refresh())->member->phone);
    }

    public function test_a_number_staff_set_or_approve_moves_it(): void
    {
        $order = $this->v2Order('pickup', ['customer_phone' => self::PHONE]);
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->orderOwner, ['customer_phone' => self::OTHER]);
        $this->assertSame('6280000000202', $this->served($order)->member->phone);

        // A change the customer asked for counts once staff approve it.
        $requests = app(OnlineOrderChangeRequests::class);
        $order = $requests->submit($order, ['customer_phone' => self::PHONE]);
        $this->assertSame('6280000000202', $this->served($order)->member->phone, 'not before it is approved');
        $order = $requests->approve($order, $order->revision, $this->orderOwner, $order->changeRequests()->sole()->id);
        $this->assertSame([self::PHONE, self::MEMBER], [$order->customer_phone, $this->served($order)->member->phone]);
    }

    public function test_the_number_goes_when_the_recipient_goes(): void
    {
        $order = $this->v2Order('pickup', ['customer_phone' => self::PHONE]);
        $order->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()->subDays(29)])->save();
        $this->assertSame(self::MEMBER, $this->served($order)->member->phone);

        $order->forceFill(['closed_at' => now()->subDays(31)])->save();
        $data = $this->served($order);
        $this->assertNull($data->fulfillment->recipient);
        $this->assertNull($data->member->phone);
    }

    public function test_the_ongkir_a_tier_waived_is_named_while_it_is_the_orders_ongkir(): void
    {
        config(['orders.member_benefits.enabled' => true]);
        // Alpha 2 × 150.000 + Beta 1 × 100.000 = Rp400.000, a Gold member (minimum Rp300.000).
        $order = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE, 'location_url' => self::PIN]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $this->actingAs($staff)->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision]);
        $this->post(route('admin.orders.v2.shipping.quote', $order), ['revision' => $order->revision, 'option' => session('staff_shipping_quotes.options.0.id')])
            ->assertSessionHas('order_notice.type', 'success');

        $totals = $this->served($order->refresh())->totals;
        $this->assertSame([0, 400000], [$totals->shipping_charge, $totals->total]);
        $this->assertSame(['kind' => 'member_free_shipping', 'tier' => 'gold', 'waived' => 17000], (array) $totals->shipping_benefit, 'no label, minimum or number hash leaves');

        // The pin moves, so the price is dropped: nothing is waived any more.
        $quote = $order->shipping_quote;
        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->orderOwner, ['location_url' => 'https://www.google.com/maps?q=-0.8912345,119.8601234']);
        $this->assertNull($order->shipping_fee);
        $this->assertNull($this->served($order)->totals->shipping_benefit);

        // The checkout's benefit is named the same way.
        $quote['benefit']['kind'] = 'member_free_local_shipping';
        $order->forceFill(['shipping_quote' => $quote, 'shipping_fee' => 0, 'shipping_payer' => 'added_to_transfer'])->save();
        $this->assertSame('member_free_local_shipping', $this->served($order)->totals->shipping_benefit->kind);
    }

    private function served(OnlineOrder $order): object
    {
        return $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
    }

    /** The customer sends the order link's form with this number and a GoSend price. */
    private function submitOnLink(OnlineOrder $order, string $phone): void
    {
        $token = $order->customer_token_encrypted;
        $option = $this->postJson(route('orders.customer.shipping', $token), ['mode' => 'instant', 'latitude' => -0.8951234, 'longitude' => 119.8561234])->assertOk()->json('options.0.id');
        $this->post(route('orders.customer.submit', $token), ['customer_name' => 'UJI Sintetis', 'customer_phone' => $phone, 'customer_address' => 'Jl. Sintetis No. 1, patokan uji',
            'packaging' => 'no_paperbag', 'payment_preference' => 'qris', 'delivery_area_id' => '', 'delivery' => 'local_delivery', 'shipping_option' => $option])->assertSessionHasNoErrors();
    }
}
