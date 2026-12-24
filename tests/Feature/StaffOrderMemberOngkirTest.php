<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOnlineOrder;
use App\Actions\Orders\MemberBenefits;
use App\Actions\Orders\OnlineOrderAdjustments;
use App\Actions\Orders\OnlineOrderDetails;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * MEMBER-01 step 4 (Owner 2026-12-09): an order staff make from chat is free of ongkir once the number on it is a
 * member whose tier has free ongkir, with every courier and also outside Kota Palu.
 */
class StaffOrderMemberOngkirTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    /** Synthetic number. */
    private const PHONE = '0800 0000 0101';

    private const PIN = 'https://www.google.com/maps?q=-0.9012345,119.8701234';

    private User $staff;

    /** The App's answer; null = the App is down. */
    private ?array $member = null;

    /** Numbers the App does not know as a member (62…). */
    private array $strangers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config([
            'orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.member_benefits.enabled' => true,
            'orders.shipping_quotes.enabled' => true, 'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com',
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $this->member = $this->answer('gold');
        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), '/members/benefits')) {
                return match (true) {
                    $this->member === null => Http::response('', 503),
                    in_array($request['phone'], $this->strangers, true) => Http::response(['data' => ['member' => false, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]]]),
                    default => Http::response($this->member),
                };
            }
            if (str_contains($request->url(), '/v1/rates/couriers')) {
                return Http::response(['success' => true, 'pricing' => $request['couriers'] === 'jnt' ? [
                    ['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 40000, 'shipment_duration_range' => '2 - 3', 'shipment_duration_unit' => 'days'],
                ] : [
                    ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 20500, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'hours'],
                    ['courier_code' => 'grab', 'courier_service_code' => 'instant', 'price' => 18000, 'shipment_duration_range' => '1 - 3', 'shipment_duration_unit' => 'hours'],
                ]]);
            }

            return Http::response('', 503);
        });
    }

    public function test_a_price_from_biteship_is_free_for_a_members_order_in_town_and_out_of_town(): void
    {
        // Alpha 2 × 150.000 + Beta 1 × 100.000 = Rp400.000, a Gold member (minimum Rp300.000).
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $this->actingAs($this->staff);
        $this->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision, '_section' => 'pembayaran'])
            ->assertSessionHas('order_notice.message', 'Pilih ongkir di bawah.');
        $options = collect(session('staff_shipping_quotes.options'))->keyBy('provider');
        $this->assertSame([20500, 0, 'Benefit Gold'], [$options['gosend']['price'], $options['gosend']['charged'], $options['gosend']['benefit']]);
        $this->assertArrayNotHasKey('phone_hash', $options['gosend'], 'nothing of the number leaves the server');
        $this->withSession(['staff_shipping_quotes' => ['order' => $order->id, 'options' => $options->values()->all()]])
            ->get(route('admin.orders.show', $order))->assertSeeInOrder(['data-ongkir-option', 'GoSend', 'Gratis', 'Benefit Gold'], false);

        $this->post(route('admin.orders.v2.shipping.quote', $order), ['revision' => $order->revision, 'option' => $options['gosend']['id']])
            ->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['0.00', 'added_to_transfer', 'staff', 'gosend'], [$order->shipping_fee, $order->shipping_payer, $order->shipping_quote['chosen_by'], $order->shipping_quote['provider']]);
        // What the member would have paid is kept; the number is not.
        $this->assertSame(['kind' => 'member_free_shipping', 'tier' => 'gold', 'label' => 'Benefit Gold', 'min_spend' => 300000, 'waived' => 17000], $order->shipping_quote['benefit']);
        $this->assertSame('Benefit Gold', $order->shippingBenefitLabel());
        $this->assertSame('400000.00', $order->customerTotal());
        $this->assertSame('Ongkir dihitung otomatis: GoSend · ongkir - → Gratis (Benefit Gold)', $order->events()->reorder('id', 'desc')->value('note'));

        // Out of town with J&T: free as well (Owner 2026-12-09).
        $jnt = $this->memberOrder('intercity');
        $this->post(route('admin.orders.v2.shipping.quotes', $jnt), ['revision' => $jnt->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame([40000, 0, 'Benefit Gold'], [session('staff_shipping_quotes.options.0.price'), session('staff_shipping_quotes.options.0.charged'), session('staff_shipping_quotes.options.0.benefit')]);
        $this->post(route('admin.orders.v2.shipping.quote', $jnt), ['revision' => $jnt->revision, 'option' => session('staff_shipping_quotes.options.0.id')])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['0.00', 28000, 'jnt'], [$jnt->refresh()->shipping_fee, $jnt->shipping_quote['benefit']['waived'], $jnt->shipping_quote['provider']]);
    }

    public function test_the_minimum_counts_the_goods_after_discounts_and_diamond_has_none(): void
    {
        $this->actingAs($this->staff);
        // Rp400.000 less an approved Rp150.000 discount = Rp250.000: below Gold's minimum, so the ongkir is charged.
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $order = app(OnlineOrderAdjustments::class)->request($order, $order->revision, $this->staff, '-150000', 'Potongan uji sintetis');
        $this->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision]);
        $this->assertSame([17000, null], $this->gosend());
        $this->post(route('admin.orders.v2.shipping', $order), ['revision' => $order->revision, 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer']);
        $this->assertSame(['15000.00', 'added_to_transfer'], [$order->refresh()->shipping_fee, $order->shipping_payer]);

        // Diamond: no minimum.
        Cache::flush();
        $this->member = $this->answer('diamond');
        $this->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision]);
        $this->assertSame([0, 'Benefit Diamond'], $this->gosend());

        // Silver, a non-member, and an App that is down: charged as before.
        foreach (['silver' => $this->answer('silver'), 'non-member' => ['data' => ['member' => false, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]]], 'app down' => null] as $case => $answer) {
            Cache::flush();
            $this->member = $answer;
            $this->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision]);
            $this->assertSame([17000, null], $this->gosend(), $case);
        }
    }

    public function test_an_ongkir_staff_typed_for_a_members_order_becomes_the_stores_free_delivery(): void
    {
        $this->actingAs($this->staff);
        $order = $this->memberOrder('local_delivery');
        $this->post(route('admin.orders.v2.shipping', $order), ['revision' => $order->revision, 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer'])
            ->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['15000.00', 'store_free', '400000.00'], [$order->shipping_fee, $order->shipping_payer, $order->customerTotal()]);
        $this->assertStringContainsString('ongkir - → Rp 15.000 · gratis (Benefit Gold)', $order->events()->reorder('id', 'desc')->value('note'));

        // Ongkir the customer pays the driver directly stays as staff set it.
        $direct = $this->memberOrder('local_delivery');
        $this->post(route('admin.orders.v2.shipping', $direct), ['revision' => $direct->revision, 'shipping_fee' => '15.000', 'shipping_payer' => 'cash_to_driver']);
        $this->assertSame('cash_to_driver', $direct->refresh()->shipping_payer);

        // An order from the website checkout keeps the checkout's own rule; an order with a payment keeps its total.
        $checkout = $this->memberOrder('local_delivery');
        $checkout->forceFill(['created_by' => null])->saveQuietly();
        $this->post(route('admin.orders.v2.shipping', $checkout), ['revision' => $checkout->revision, 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer']);
        $this->assertSame('added_to_transfer', $checkout->refresh()->shipping_payer);
        $paid = $this->memberOrder('local_delivery');
        $paid->forceFill(['shipping_fee' => '10000.00', 'shipping_payer' => 'added_to_transfer'])->saveQuietly();
        $paid = $this->payInFull($paid, $this->orderOwner);
        $this->actingAs($this->orderOwner)->post(route('admin.orders.v2.shipping', $paid), ['revision' => $paid->revision, 'shipping_fee' => '12.000', 'shipping_payer' => 'added_to_transfer']);
        $this->assertSame(['12000.00', 'added_to_transfer'], [$paid->refresh()->shipping_fee, $paid->shipping_payer]);

        // Switched off: nothing is asked and nothing changes.
        config(['orders.member_benefits.enabled' => false]);
        $off = $this->memberOrder('local_delivery');
        $this->actingAs($this->staff)->post(route('admin.orders.v2.shipping', $off), ['revision' => $off->revision, 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer']);
        $this->assertSame('added_to_transfer', $off->refresh()->shipping_payer);
    }

    public function test_ubah_pesanan_follows_the_changed_products(): void
    {
        $this->actingAs($this->staff);
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        [$alpha, $beta] = $order->items->sortBy('product_name')->values()->all();
        $all = [['line_id' => $alpha->line_id, 'variant_id' => $alpha->variant_id, 'quantity' => 2], ['line_id' => $beta->line_id, 'variant_id' => $beta->variant_id, 'quantity' => 1]];
        $less = [['line_id' => $alpha->line_id, 'variant_id' => $alpha->variant_id, 'quantity' => 1], ['line_id' => $beta->line_id, 'variant_id' => $beta->variant_id, 'quantity' => 1]];
        $point = ['mode' => 'instant', 'latitude' => -0.9012345, 'longitude' => 119.8701234];

        // Rp250.000 after the change: charged. Rp400.000: free, and the option says why.
        $gosend = fn (array $items) => collect($this->postJson(route('admin.orders.v2.change.quotes', $order), ['items' => $items] + $point)->assertOk()->json('options'))->firstWhere('provider', 'gosend');
        $this->assertSame([17000, null], [$gosend($less)['charged'], $gosend($less)['benefit']]);
        $this->assertSame([0, 'Benefit Gold'], [$gosend($all)['charged'], $gosend($all)['benefit']]);

        // A typed ongkir with the smaller order is charged; with the full order it is the store's free delivery.
        $form = ['fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 1, Palu', 'location_url' => '-0.9012345, 119.8701234', 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer'];
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->revision, 'items' => $less] + $form)->assertSessionHas('order_change');
        $this->assertSame(['15000.00', 'added_to_transfer'], [$order->refresh()->shipping_fee, $order->shipping_payer]);
        // The products change but the ongkir is not set again: it stays, like saving the Ongkir form unchanged.
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->revision, 'items' => $all] + $form)->assertSessionHas('order_change');
        $this->assertSame(['15000.00', 'added_to_transfer'], [$order->refresh()->shipping_fee, $order->shipping_payer]);
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->revision, 'items' => $all] + ['shipping_fee' => '16.000'] + $form)->assertSessionHas('order_change');
        $this->assertSame(['store_free', null, '400000.00'], [$order->refresh()->shipping_payer, $order->shipping_quote, $order->customerTotal()]);
        $this->assertStringContainsString('ongkir gratis (Benefit Gold)', $order->events()->where('kind', 'order_changed')->reorder('id', 'desc')->value('note'));

        // QC review: an order with a payment keeps its total, also with a Biteship price in Ubah pesanan.
        $paid = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $paid->forceFill(['shipping_fee' => '10000.00', 'shipping_payer' => 'added_to_transfer'])->saveQuietly();
        $paid = $this->payInFull($paid, $this->orderOwner)->load('items');
        $lines = $paid->items->map(fn ($item) => ['line_id' => $item->line_id, 'variant_id' => $item->variant_id, 'quantity' => $item->quantity])->all();
        $option = collect($this->postJson(route('admin.orders.v2.change.quotes', $paid), ['items' => $lines] + $point)->assertOk()->json('options'))->firstWhere('provider', 'gosend');
        $this->assertSame([17000, null], [$option['charged'], $option['benefit']]);
    }

    public function test_the_order_link_prices_an_order_free_only_for_the_member_who_ordered(): void
    {
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $token = $order->customer_token_encrypted;
        $quote = fn (string $token) => collect($this->postJson(route('orders.customer.shipping', $token), ['mode' => 'instant', 'latitude' => -0.8951234, 'longitude' => 119.8561234])
            ->assertOk()->json('options'))->keyBy('provider');
        $options = $quote($token);
        $this->assertSame([0, 'Benefit Gold'], [$options['gosend']['charged'], $options['gosend']['benefit']]);

        $form = ['customer_name' => 'UJI Member Sintetis', 'customer_address' => 'Jl. Sintetis No. 1, patokan uji', 'packaging' => 'no_paperbag',
            'payment_preference' => 'qris', 'delivery_area_id' => '', 'delivery' => 'local_delivery', 'shipping_option' => $options['gosend']['id']];
        // Switched off before the order is sent: the free option is no longer accepted.
        config(['orders.member_benefits.enabled' => false]);
        $this->post(route('orders.customer.submit', $token), $form + ['customer_phone' => self::PHONE])->assertSessionHasErrors('shipping_option');
        $this->assertNull($order->fresh()->shipping_fee);
        config(['orders.member_benefits.enabled' => true]);

        // The same name with another number is a corrected number, not another recipient: it is not known to be the member's.
        $this->post(route('orders.customer.submit', $token), $form + ['customer_phone' => '080055550202'])
            ->assertSessionHasErrors(['shipping_option' => 'Gratis ongkir hanya untuk nomor HP member di pesanan ini. Pilih kurir lagi.']);
        // MEMBER-03: staff took the number from the chat, so the member keeps the benefit and sends it to someone else.
        $this->post(route('orders.customer.submit', $token), ['customer_name' => 'UJI Penerima Lain', 'customer_phone' => '080055550202'] + $form)->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(['0.00', 'added_to_transfer', 'customer_link', 'Benefit Gold'], [$order->shipping_fee, $order->shipping_payer, $order->shipping_quote['chosen_by'], $order->shippingBenefitLabel()]);
        $this->assertSame(['080055550202', '6280000000101'], [$order->customer_phone, $order->buyer_phone]);

        // QC review: an order staff made for a non-member stays theirs when its link names a member as the recipient, so it
        // is never free automatically: not on the link again, not on the staff page, not with a typed ongkir.
        Cache::flush();
        $this->strangers = ['6280055550202'];
        $other = $this->v2Order('local_delivery', ['customer_name' => 'UJI Bukan Member', 'customer_phone' => '0800 5555 0202', 'location_url' => self::PIN]);
        $paidOption = $quote($other->customer_token_encrypted)['gosend'];
        $this->assertSame([17000, null], [$paidOption['charged'], $paidOption['benefit']]);
        $this->post(route('orders.customer.submit', $other->customer_token_encrypted), ['shipping_option' => $paidOption['id'], 'customer_phone' => self::PHONE] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['6280000000101', '6280055550202', '17000.00'], [PhoneNumber::normalize($other->refresh()->customer_phone), $other->buyer_phone, $other->shipping_fee]);
        $this->assertFalse($other->events()->where('kind', 'customer_number_set')->exists(), 'whose order it is did not change');
        Cache::flush();
        $this->member = $this->answer('diamond');
        $again = $quote($other->customer_token_encrypted)['gosend'];
        $this->assertSame([17000, null], [$again['charged'], $again['benefit']]);
        $this->actingAs($this->staff)->post(route('admin.orders.v2.shipping.quotes', $other), ['revision' => $other->revision]);
        $this->assertSame([17000, null], $this->gosend());
        $this->post(route('admin.orders.v2.shipping', $other), ['revision' => $other->refresh()->revision, 'shipping_fee' => '15.000', 'shipping_payer' => 'added_to_transfer']);
        $this->assertSame('added_to_transfer', $other->refresh()->shipping_payer);
        // A number only the customer typed proves nothing: an order made without one stays paid for after a member's is typed.
        $blank = $this->v2Order(null);
        $first = $quote($blank->customer_token_encrypted)['gosend'];
        $this->assertSame([17000, null], [$first['charged'], $first['benefit']]);
        $this->post(route('orders.customer.submit', $blank->customer_token_encrypted), ['shipping_option' => $first['id'], 'customer_phone' => self::PHONE] + $form)->assertSessionHasNoErrors();
        $this->assertTrue($blank->events()->where('kind', 'customer_number_set')->where('actor_type', 'customer')->exists());
        $second = $quote($blank->customer_token_encrypted)['gosend'];
        $this->assertSame([17000, null], [$second['charged'], $second['benefit']]);
        $this->member = $this->answer('gold');
        Cache::flush();

        // An order from the website checkout is not priced free on its link: the checkout's Kota Palu rule stays, also when
        // staff matched the number with the chat.
        $checkout = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $checkout->forceFill(['created_by' => null])->saveQuietly();
        app(OnlineOrderDetails::class)->setBuyer($checkout, $checkout->revision, $this->staff, 'UJI Member Sintetis', self::PHONE);
        $this->assertTrue(MemberBenefits::numberProven($checkout->refresh()));
        $paidFor = $quote($checkout->customer_token_encrypted)['gosend'];
        $this->assertSame([17000, null], [$paidFor['charged'], $paidFor['benefit']]);
    }

    public function test_the_order_link_prices_the_couriers_for_the_recipient_typed_so_far(): void
    {
        Cache::put('biteship-area-label:IDPALUBARAT94221', 'Palu Barat, Palu, Sulawesi Tengah. 94221', now()->addHour());
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $token = $order->customer_token_encrypted;
        $prices = function (string $token, array $recipient): array {
            $instant = $this->postJson(route('orders.customer.shipping', $token), ['mode' => 'instant', 'latitude' => -0.8951234, 'longitude' => 119.8561234] + $recipient)->assertOk()->json('options');
            $jnt = $this->postJson(route('orders.customer.shipping', $token), ['mode' => 'jnt', 'area_id' => 'IDPALUBARAT94221', 'area_label' => 'x'] + $recipient)->assertOk()->json('options.0');

            return ['gosend' => collect($instant)->firstWhere('provider', 'gosend'), 'jnt' => $jnt];
        };
        $charged = fn (array $options) => [$options['gosend']['charged'], $options['gosend']['benefit'], $options['jnt']['charged'], $options['jnt']['benefit']];
        $benefit = [0, 'Benefit Gold', 0, 'Benefit Gold'];
        $usual = [17000, null, 28000, null];
        $this->get(route('orders.customer.show', ['token' => $token, 'ubah' => 1]))->assertOk()->assertSee('"pricesRecipient":true', false);

        // Nothing typed yet, the member's own number however it is written, or somebody else who receives it: still free.
        foreach ([[], ['customer_name' => '', 'customer_phone' => ''], ['customer_name' => 'UJI Member Sintetis', 'customer_phone' => '800-0000-0101'],
            ['customer_name' => 'UJI Penerima Lain', 'customer_phone' => '080055550202']] as $recipient) {
            $this->assertSame($benefit, $charged($free = $prices($token, $recipient)), json_encode($recipient));
        }
        // A corrected number is not known to be a member's, so every courier costs what it costs anyone.
        $corrected = ['customer_name' => 'uji member sintetis', 'customer_phone' => '080055550202'];
        $options = $prices($token, $corrected);
        $this->assertSame($usual, $charged($options));
        $this->assertSame($usual, $charged($prices($token, ['customer_phone' => '080055550202'])), 'under the name staff typed');
        // Both prices depend on whose order it is, so the page asks again when the recipient changes.
        $this->assertSame([true, true], [$free['jnt']['member_price'], $options['jnt']['member_price']]);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/members/benefits') && $request['phone'] !== '6280000000101');

        // A form sent with the free courier before the page priced it again: refused, and what comes back is not that courier.
        $form = ['customer_address' => 'Jl. Sintetis No. 1, patokan uji', 'packaging' => 'no_paperbag', 'payment_preference' => 'qris',
            'delivery_area_id' => 'IDPALUBARAT94221', 'delivery_area_label' => 'Palu Barat, Palu, Sulawesi Tengah. 94221', 'delivery' => 'local_delivery',
            'pin_latitude' => '-0.8951234', 'pin_longitude' => '119.8561234'] + $corrected;
        $this->post(route('orders.customer.submit', $token), ['shipping_option' => $prices($token, [])['gosend']['id']] + $form)->assertSessionHasErrors('shipping_option');
        $this->assertNull($order->fresh()->shipping_quote);
        $this->get(route('orders.customer.show', $token))->assertOk()->assertSee('Pilih kurir lagi.')->assertDontSee('Benefit Gold')
            ->assertSee('data-point="[-0.8951234,119.8561234]"', false)->assertSee('name="delivery_area_id" value="IDPALUBARAT94221"', false);
        // The other way around: the member never pays the usual price of a number typed by mistake.
        $own = ['customer_name' => 'UJI Member Sintetis', 'customer_phone' => '800 0000 0101'];
        $this->post(route('orders.customer.submit', $token), ['shipping_option' => $options['gosend']['id']] + $own + $form)
            ->assertSessionHasErrors(['shipping_option' => 'Ongkir berubah. Pilih kurir lagi.']);
        $this->get(route('orders.customer.show', $token))->assertOk()->assertDontSee('value="'.$options['gosend']['id'].'"', false);
        // Refused for something else: her free courier is still chosen, with the number as she typed it.
        $this->post(route('orders.customer.submit', $token), ['shipping_option' => $free['gosend']['id'], 'customer_address' => 'pendek'] + $own + $form)->assertSessionHasErrors('address')->assertSessionDoesntHaveErrors('shipping_option');
        $this->get(route('orders.customer.show', $token))->assertOk()->assertSee('value="'.$free['gosend']['id'].'" checked', false)->assertSee('data-member-price', false);
        // The usual price is taken, and the order is the corrected number's.
        $this->post(route('orders.customer.submit', $token), ['shipping_option' => $options['gosend']['id']] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['17000.00', '080055550202', null, null], [$order->refresh()->shipping_fee, $order->customer_phone, $order->buyer_phone, $order->shippingBenefitLabel()]);
        // From here nothing depends on a member any more: the page does not ask for prices at every change.
        $this->get(route('orders.customer.show', ['token' => $token, 'ubah' => 1]))->assertSee('"pricesRecipient":false', false);

        // The member staff chose in Buat pesanan, before a recipient is known: free until she types her own name with a new number.
        $siti = Customer::create(['name' => 'UJI Siti', 'phone' => '6280000000101']);
        [$chosen] = app(CreateOnlineOrder::class)->handle($this->staff, $this->orderLines, null, null, ['customer_id' => $siti->id]);
        $token = $chosen->customer_token_encrypted;
        foreach ([[], ['customer_name' => 'UJI Siti'], ['customer_name' => 'UJI Siti', 'customer_phone' => self::PHONE], ['customer_name' => 'UJI Budi', 'customer_phone' => '080055550202'],
            ['customer_phone' => '080055550202']] as $recipient) {
            $this->assertSame($benefit, $charged($prices($token, $recipient)), json_encode($recipient));
        }
        $options = $prices($token, $new = ['customer_name' => 'UJI Siti Aminah', 'customer_phone' => '080055550202']);
        $this->assertSame($usual, $charged($options));
        $this->post(route('orders.customer.submit', $token), ['shipping_option' => $options['jnt']['id'], 'delivery' => 'intercity'] + $new + $form)->assertSessionHasNoErrors();
        $this->assertSame(['28000.00', '080055550202', null], [$chosen->refresh()->shipping_fee, $chosen->buyerPhone(), $chosen->buyer_phone]);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/members/benefits') && $request['phone'] !== '6280000000101');
    }

    public function test_a_price_for_a_corrected_number_stays_good_once_the_order_has_that_number(): void
    {
        $corrected = ['customer_name' => 'UJI Member Sintetis', 'customer_phone' => '080055550202'];
        $quote = fn (OnlineOrder $order) => $this->postJson(route('orders.customer.shipping', $order->customer_token_encrypted), ['mode' => 'instant', 'latitude' => -0.8951234, 'longitude' => 119.8561234] + $corrected)
            ->assertOk()->json('options.0');
        $send = fn (OnlineOrder $order, array $option, string $note = '') => $this->post(route('orders.customer.submit', $order->customer_token_encrypted), ['shipping_option' => $option['id'], 'delivery' => 'local_delivery',
            'customer_address' => 'Jl. Sintetis No. 1, patokan uji', 'packaging' => 'no_paperbag', 'payment_preference' => 'qris', 'customer_note' => $note] + $corrected)->assertRedirect()->assertSessionHasNoErrors();

        // The same form sent twice: Back with a note added, or a retry after a lost connection.
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $option = $quote($order);
        $this->assertArrayNotHasKey('benefit_withheld', $option, 'whose price it is stays on the server');
        $send($order, $option)->assertSessionHas('success');
        $send($order, $option, 'Titip di satpam')->assertSessionHas('success');
        $this->assertSame([sprintf('%d.00', $option['charged']), 'Titip di satpam', null], [$order->refresh()->shipping_fee, $order->customer_note, $order->shippingBenefitLabel()]);

        // Staff corrected the number while the page was open.
        $order = $this->memberOrder('local_delivery', ['location_url' => self::PIN]);
        $option = $quote($order);
        app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['customer_phone' => '080055550202']);
        $send($order, $option)->assertSessionHas('success');
        $this->assertSame(sprintf('%d.00', $option['charged']), $order->refresh()->shipping_fee);
    }

    public function test_an_order_without_a_free_ongkir_asks_its_prices_once(): void
    {
        $this->strangers = ['6280055550202'];
        $order = $this->v2Order('local_delivery', ['customer_name' => 'UJI Bukan Member', 'customer_phone' => '0800 5555 0202', 'location_url' => self::PIN]);
        $token = $order->customer_token_encrypted;
        $ask = fn (array $recipient = []) => $this->postJson(route('orders.customer.shipping', $token), ['mode' => 'instant', 'latitude' => -0.8951234, 'longitude' => 119.8561234] + $recipient);
        $corrected = ['customer_name' => 'UJI Bukan Member', 'customer_phone' => '080066660303'];
        $options = $ask()->assertOk()->json('options');
        $this->assertSame([false, false], [$options[0]['member_price'], $ask($corrected)->json('options.0.member_price')]);

        // A visitor asks at most 30 prices a minute, each one costs the store money; the form can be sent all the same.
        for ($asked = 2; $asked < 30; $asked++) {
            $ask()->assertOk();
        }
        $ask()->assertStatus(429);
        $this->post(route('orders.customer.submit', $token), ['shipping_option' => $options[0]['id'], 'delivery' => 'local_delivery', 'customer_address' => 'Jl. Sintetis No. 1, patokan uji',
            'packaging' => 'no_paperbag', 'payment_preference' => 'qris'] + $corrected)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['080066660303', null], [$order->refresh()->customer_phone, $order->buyer_phone]);
    }

    /** @return array{0: int, 1: ?string} what GoSend costs the customer on the staff page, and the benefit named */
    private function gosend(): array
    {
        $option = collect(session('staff_shipping_quotes.options'))->firstWhere('provider', 'gosend');

        return [$option['charged'], $option['benefit']];
    }

    private function memberOrder(string $fulfillment, array $details = []): OnlineOrder
    {
        return $this->v2Order($fulfillment, ['customer_name' => 'UJI Member Sintetis', 'customer_phone' => self::PHONE] + $details);
    }

    /** @return array{data: array<string, mixed>} */
    private function answer(string $tier): array
    {
        return ['data' => ['member' => true, 'tier' => $tier, 'free_local_shipping' => ['eligible' => $tier !== 'silver', 'min_spend' => $tier === 'diamond' ? 0 : 300000]]];
    }
}
