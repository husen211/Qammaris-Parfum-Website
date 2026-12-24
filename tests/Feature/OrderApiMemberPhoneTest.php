<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderDetails;
use App\Models\OnlineOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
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

    public function test_the_order_names_its_number_the_way_the_app_knows_members(): void
    {
        $order = $this->v2Order('pickup', ['customer_phone' => self::PHONE]);

        $data = $this->served($order);
        $this->assertSame(self::MEMBER, $data->member->phone);
        $this->assertSame(self::PHONE, $data->fulfillment->recipient->phone, 'the recipient number stays as typed');
        $this->assertNull($data->totals->shipping_benefit);

        // Typed with the country code: the same member.
        $order->forceFill(['customer_phone' => '+62 800-0000-0101'])->save();
        $this->assertSame(self::MEMBER, $this->served($order)->member->phone);
        // Not a usable number: the recipient is served, nobody is counted.
        $order->forceFill(['customer_phone' => '12345'])->save();
        $this->assertSame(['12345', null], [$this->served($order)->fulfillment->recipient->phone, $this->served($order)->member->phone]);

        // No number yet: nothing to count for.
        $this->assertNull($this->served($this->v2Order(null))->member->phone);
        // The summaries of GET /orders carry no number.
        $other = $this->v2Order('pickup', ['customer_phone' => self::OTHER]);
        $list = $this->orderApi('GET', '/orders')->assertOk()->getContent();
        $this->assertStringContainsString($other->public_id, $list);
        $this->assertStringNotContainsString('80000000202', $list);
    }

    public function test_it_follows_the_buyer_and_a_number_nobody_vouched_for_follows_the_recipient(): void
    {
        // MEMBER-03: staff took the number from the chat, so it stays the buyer's when the link names another recipient.
        $order = $this->v2Order('local_delivery', ['customer_phone' => self::PHONE, 'location_url' => self::PIN]);
        $this->submitOnLink($order, '0800 5555 0202');
        $data = $this->served($order->refresh());
        $this->assertSame(['080055550202', self::MEMBER], [$data->fulfillment->recipient->phone, $data->member->phone]);

        $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->orderOwner, ['customer_phone' => self::PHONE]);
        $this->assertSame(self::MEMBER, $this->served($order)->member->phone);

        // Typed by the customer first: changing the recipient's number changes whose order it is.
        $blank = $this->v2Order(null);
        $this->submitOnLink($blank, self::OTHER);
        $this->assertSame('6280000000202', $this->served($blank->refresh())->member->phone);
        $blank = app(OnlineOrderDetails::class)->updateByAdmin($blank, $blank->revision, $this->orderOwner, ['customer_phone' => self::PHONE]);
        $this->assertSame(self::MEMBER, $this->served($blank)->member->phone);
    }

    public function test_a_completed_order_keeps_its_number_after_the_recipient_is_hidden_and_a_cancelled_one_does_not(): void
    {
        // Owner 2026-12-10: past Website orders count for the tier, so the App must still read whose they were.
        $order = $this->v2Order('pickup', ['customer_phone' => self::PHONE]);
        $order->forceFill(['lifecycle' => 'completed', 'stage' => OnlineOrder::STAGE_COMPLETED, 'closed_at' => now()->subDays(29)])->save();
        $this->assertSame(self::MEMBER, $this->served($order)->member->phone);

        $order->forceFill(['closed_at' => now()->subDays(400)])->save();
        $data = $this->served($order);
        $this->assertNull($data->fulfillment->recipient, 'name, address and the number as typed are still hidden');
        $this->assertSame(self::MEMBER, $data->member->phone);
        $this->assertStringNotContainsString('UJI', json_encode($data));
        // The App skips orders already recorded in Majoo, so that answer stays on an old order too.
        $this->assertFalse($data->payment->recorded_in_majoo);

        // Nothing is counted for a cancelled order, so its number goes with the recipient.
        $cancelled = $this->v2Order('pickup', ['customer_phone' => self::OTHER]);
        $cancelled->forceFill(['lifecycle' => 'cancelled', 'stage' => OnlineOrder::STAGE_CANCELLED, 'closed_at' => now()->subDays(29)])->save();
        $this->assertSame('6280000000202', $this->served($cancelled)->member->phone);
        $cancelled->forceFill(['closed_at' => now()->subDays(31)])->save();
        $this->assertSame([null, null], [$this->served($cancelled)->fulfillment->recipient, $this->served($cancelled)->member->phone]);

        // Removing the customer's data removes the number from the order itself, whatever its age.
        $order->forceFill(['customer_name' => 'Pelanggan dihapus', 'customer_phone' => null])->save();
        $this->assertNull($this->served($order)->member->phone);
        // The summaries of GET /orders still carry no number.
        $this->assertStringNotContainsString('80000000', $this->orderApi('GET', '/orders?lifecycle=completed')->assertOk()->getContent());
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
        // Every tier the Website accepts from the App is one the contract names.
        $compiled = json_decode(file_get_contents(resource_path('order-api/openapi-v1.json')), true);
        $this->assertSame(array_keys(config('orders.member_benefits.tiers')), $compiled['components']['schemas']['ShippingBenefit']['properties']['tier']['enum']);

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
