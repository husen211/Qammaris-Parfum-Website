<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use App\Support\Wilayah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * MEMBER-01: the checkout asks Qammaris App for the member tier of the typed WhatsApp number; a tier with free local
 * ongkir pays nothing for an instant courier inside Kota Palu once the goods reach the tier's minimum.
 */
class CheckoutMemberBenefitTest extends TestCase
{
    use RefreshDatabase;

    private const RATES = 'api.biteship.com/v1/rates/couriers';

    private const AREAS = 'api.biteship.com/v1/maps/areas*';

    private const MEMBERS = 'api.qammarisapp.test/api/public/v1/members/benefits';

    private const LERE = '72.71.02.1009';

    private const BORA = '72.10.05.2001';

    /** Synthetic numbers: the same member typed three ways, and somebody else. */
    private const PHONE = '0800 0000 0101';

    private const OTHER_PHONE = '080000000202';

    private string $fixture;

    /** What OpenStreetMap answers for a pin ("Kecamatan …"); null = no answer. */
    private ?string $pinKecamatan = 'Kecamatan Palu Barat';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        foreach (['checkout-min', 'shipping-quote-min', 'shipping-area-min'] as $limit) {
            RateLimiter::clear($limit.'|127.0.0.1');
        }
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true,
            'orders.shipping_quotes.enabled' => true, 'orders.member_benefits.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com',
            'qammaris_app.base_url' => 'https://api.qammarisapp.test/api/public/v1',
            'qammaris_app.api_key' => 'synthetic-website-key', 'qammaris_app.webhook_secret' => 'synthetic-webhook-secret',
        ]);
        $this->fixture = tempnam(sys_get_temp_dir(), 'wilayah').'.tsv.gz';
        file_put_contents($this->fixture, gzencode(implode("\n", [
            implode("\t", [self::LERE, 'Lere', 'Palu Barat', 'Palu', 'Sulawesi Tengah', '94221']),
            implode("\t", [self::BORA, 'Bora', 'Sigi Biromaru', 'Kab. Sigi', 'Sulawesi Tengah', '94367']),
        ])."\n"));
        Wilayah::import($this->fixture);
    }

    protected function tearDown(): void
    {
        @unlink($this->fixture);
        parent::tearDown();
    }

    public function test_a_gold_member_pays_no_instant_ongkir_inside_kota_palu_and_the_order_names_the_benefit(): void
    {
        $this->fakeServices(['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 300000]]);
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area');

        $response = $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => self::PHONE, 'area_kode' => self::LERE])->assertOk();
        $options = collect($response->json('options'))->keyBy('provider');
        // Rp20.500 would be Rp17.000 after the store's 15%; the member pays nothing.
        $this->assertSame([20500, 0, 20500, 100, 'Benefit Gold'], [$options['gosend']['price'], $options['gosend']['charged'], $options['gosend']['discount'], $options['gosend']['percent'], $options['gosend']['benefit']]);
        $this->assertSame([0, 'Benefit Gold'], [$options['grab']['charged'], $options['grab']['benefit']]);
        $this->assertStringNotContainsString('62800', $response->getContent(), 'the number never comes back to the browser');
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://'.self::MEMBERS && $request->method() === 'POST'
            && $request->header('X-Api-Key') === ['synthetic-website-key'] && $request->data() === ['phone' => '6280000000101']);

        // The same member typed another way: the App is not asked again within the cache time.
        $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => '+62 800-0000-0101', 'area_kode' => self::LERE])->assertOk();
        $this->assertSame(1, $this->memberLookups());

        $this->post(route('cart.checkout'), $this->form(['shipping_option' => $options['gosend']['id'], 'delivery_area_id' => $area['id'],
            'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LERE]))->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['0.00', 'added_to_transfer', '20500.00', self::LERE], [$order->shipping_fee, $order->shipping_payer, $order->shipping_estimate, $order->wilayah_kode]);
        $this->assertSame(['kind' => 'member_free_local_shipping', 'tier' => 'gold', 'label' => 'Benefit Gold', 'min_spend' => 300000, 'waived' => 17000], $order->shipping_quote['benefit']);
        $this->assertSame('429000.00', $order->customerTotal(), '425.000 + paperbag 4.000, no ongkir');
        $this->assertSame('Benefit Gold', $order->shippingBenefitLabel());

        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()
            ->assertSeeInOrder(['Ongkir GoSend', 'Benefit Gold', 'Rp 20.500', 'Gratis'])->assertDontSee('Potongan ongkir 100%');
        $this->assertStringContainsString('Ongkir GoSend: Gratis (Benefit Gold)', app(InquiryWhatsApp::class)->websiteOrderMessage($order));
        $this->assertStringContainsString('Ongkir: Gratis (Benefit Gold)', app(OnlineOrderMessages::class)->paymentInstructions($order));
        $this->assertStringContainsString('· ongkir Gratis (Benefit Gold)', app(OnlineOrderMessages::class)->orderChanged($order, route('orders.customer.show', $order->customer_token_encrypted)));

        // Staff lower or replace the ongkir by hand: it is no longer the member's free one.
        $order->shipping_fee = '5000.00';
        $this->assertNull($order->shippingBenefitLabel());
    }

    public function test_the_tier_minimum_and_kota_palu_decide_and_a_diamond_member_has_no_minimum(): void
    {
        $this->fakeServices(['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 300000]]);
        $cheap = $this->variant('Musk Sintetis', 250000);
        $this->review([$cheap->id => 1]);
        $paid = fn (array $extra) => collect($this->postJson(route('cart.checkout.shipping'), $this->pin() + $extra)->assertOk()->json('options'))->keyBy('provider')['gosend'];

        // Gold below Rp300.000 (spec: Rp250.000 is not free).
        $this->assertSame([17000, null], [$paid(['phone' => self::PHONE, 'area_kode' => self::LERE])['charged'], $paid(['phone' => self::PHONE, 'area_kode' => self::LERE])['benefit']]);

        // Two pieces reach the minimum; outside Kota Palu, without a kelurahan or without a number it stays paid.
        $this->review([$cheap->id => 2]);
        $this->assertSame(0, $paid(['phone' => self::PHONE, 'area_kode' => self::LERE])['charged']);
        $this->assertSame(17000, $paid(['phone' => self::PHONE, 'area_kode' => self::BORA])['charged'], 'Kab. Sigi is not Kota Palu');
        $this->assertSame(17000, $paid(['phone' => self::PHONE])['charged']);
        $this->assertSame(17000, $paid(['area_kode' => self::LERE])['charged']);
        $this->assertSame(17000, $paid(['phone' => '12', 'area_kode' => self::LERE])['charged'], 'not a phone number');

        // Diamond: any amount (spec: Rp150.000 is free).
        $this->fakeServices(['member' => true, 'tier' => 'diamond', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 0]]);
        $this->review([$this->variant('Sample Sintetis', 150000)->id => 1]);
        $diamond = $paid(['phone' => self::OTHER_PHONE, 'area_kode' => self::LERE]);
        $this->assertSame([0, 'Benefit Diamond'], [$diamond['charged'], $diamond['benefit']]);
    }

    public function test_the_pin_itself_must_be_in_kota_palu_not_only_the_chosen_kelurahan(): void
    {
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $charged = function (float $latitude, float $longitude, ?string $openStreetMap): int {
            $this->pinKecamatan = $openStreetMap;
            $this->fakeServices(['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 300000]]);

            return collect($this->postJson(route('cart.checkout.shipping'), ['mode' => 'instant', 'latitude' => $latitude, 'longitude' => $longitude,
                'phone' => self::PHONE, 'area_kode' => self::LERE])->assertOk()->json('options'))->keyBy('provider')['gosend']['charged'];
        };

        // A Palu kelurahan was chosen, but the pin the courier drives to is in Sigi: the usual ongkir.
        $this->assertSame(17000, $charged(-0.9700, 119.9000, 'Kecamatan Sigi Biromaru'));
        // OpenStreetMap names a Palu kecamatan, also one far from the centre.
        $this->assertSame(0, $charged(-0.7301, 119.8601, 'Kecamatan Tawaeli'));
        // No answer from OpenStreetMap: free near a Palu kecamatan centre, paid far from all of them.
        $this->assertSame(0, $charged(-0.8953, 119.8563, null));
        $this->assertSame(17000, $charged(-1.1000, 119.9000, null));
    }

    public function test_a_silver_member_an_unknown_number_and_a_program_not_started_pay_the_usual_ongkir(): void
    {
        $answers = [
            ['member' => true, 'tier' => 'silver', 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]],
            ['member' => false, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]],
            // Before the Owner starts the tier program the App reports members without a tier.
            ['member' => true, 'tier' => null, 'free_local_shipping' => ['eligible' => false, 'min_spend' => null]],
        ];
        foreach ($answers as $index => $answer) {
            $this->fakeServices($answer);
            $this->review([$this->variant('Oud Sintetis '.$index, 425000)->id => 1]);
            $option = $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => '08000000030'.$index, 'area_kode' => self::LERE])->assertOk()->json('options.0');
            $this->assertSame([15000, 15000, null], [$option['price'], $option['charged'], $option['benefit']]);
        }
    }

    public function test_the_checkout_keeps_working_when_the_app_cannot_answer_or_answers_nonsense(): void
    {
        // Five numbers in one checkout here; the limit of three per checkout (WEB-05) has its own tests.
        config(['orders.member_benefits.checkout_numbers' => 5]);
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $broken = [
            Http::response(['message' => 'down'], 503),
            Http::response(['data' => ['member' => true, 'tier' => 'emerald', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 0]]]),
            Http::response(['data' => ['member' => false, 'tier' => null, 'free_local_shipping' => ['eligible' => true, 'min_spend' => 0]]]),
            Http::response(['data' => ['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => '300000']]]),
            Http::response(['data' => ['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => null]]]),
        ];
        foreach ($broken as $index => $response) {
            $this->fakeServices($response);
            $phone = '08000000040'.$index;
            $option = $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => $phone, 'area_kode' => self::LERE])->assertOk()->json('options.0');
            $this->assertSame([15000, null], [$option['charged'], $option['benefit']], 'answer '.$index);
            // A failed lookup is not repeated at once for the same number.
            $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => $phone, 'area_kode' => self::LERE])->assertOk();
            $this->assertSame(1, $this->memberLookups(), 'answer '.$index);
        }
    }

    public function test_free_ongkir_cannot_move_to_another_number_or_another_kelurahan(): void
    {
        $this->fakeServices(['member' => true, 'tier' => 'gold', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 300000]]);
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area');
        $option = $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => self::PHONE, 'area_kode' => self::LERE])->json('options.0');
        $this->assertSame(0, $option['charged']);
        $place = ['delivery_area_id' => $area['id'], 'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LERE];

        // Priced for the member's number, sent with another one.
        $this->post(route('cart.checkout'), $this->form(['shipping_option' => $option['id'], 'customer_phone' => self::OTHER_PHONE] + $place))
            ->assertRedirect(route('cart.checkout.show'))->assertSessionHas('error', 'Nomor HP atau daerah berubah. Pilih kurir lagi.');
        // Priced for Lere, sent without the kelurahan this site resolved.
        $this->post(route('cart.checkout'), $this->form(['shipping_option' => $option['id']] + ['delivery_area_kode' => self::BORA] + $place))
            ->assertRedirect(route('cart.checkout.show'))->assertSessionHas('error');
        $this->assertSame(0, OnlineOrder::count());
        $this->assertNull(session()->getOldInput('shipping_option'), 'the free option is not offered again as chosen');

        // The switch is turned off after the price was shown: the free option is refused, not honoured.
        config(['orders.member_benefits.enabled' => false]);
        $this->post(route('cart.checkout'), $this->form(['shipping_option' => $option['id']] + $place))->assertRedirect(route('cart.checkout.show'));
        $this->assertSame(0, OnlineOrder::count());
    }

    /** MEMBER-03: the benefit is the buyer's; a recipient's number neither earns it nor carries it along. */
    public function test_with_kirim_ke_orang_lain_free_ongkir_is_the_buyers(): void
    {
        $this->fakeTiers();
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area');
        $gosend = $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => '080000000501', 'area_kode' => self::LERE])->json('options.0');
        $this->assertSame(0, $gosend['charged']);
        $gift = ['shipping_option' => $gosend['id'], 'other_buyer' => '1', 'delivery_area_id' => $area['id'], 'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LERE];

        // Priced for the recipient's number, ordered by somebody else.
        $this->post(route('cart.checkout'), $this->form(['customer_phone' => '080000000501', 'buyer_phone' => self::OTHER_PHONE] + $gift))
            ->assertRedirect(route('cart.checkout.show'))->assertSessionHas('error', 'Nomor HP atau daerah berubah. Pilih kurir lagi.');
        $this->assertSame(0, OnlineOrder::count());

        $this->post(route('cart.checkout'), $this->form(['customer_phone' => self::OTHER_PHONE, 'buyer_phone' => '0800 0000 0501'] + $gift))->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame([self::OTHER_PHONE, '6280000000501', '0.00', 'gold'], [$order->customer_phone, $order->buyer_phone, $order->shipping_fee, $order->shipping_quote['benefit']['tier']]);
    }

    public function test_one_checkout_asks_for_three_numbers_and_the_fourth_pays_the_usual_ongkir(): void
    {
        $this->fakeTiers();
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area');
        $gosend = fn (string $phone) => collect($this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => $phone, 'area_kode' => self::LERE])
            ->assertOk()->assertJsonPath('reason', null)->json('options'))->keyBy('provider')['gosend'];

        foreach (['080000000501' => 'Benefit Gold', '080000000502' => 'Benefit Platinum', '080000000503' => 'Benefit Diamond'] as $phone => $label) {
            $this->assertSame([0, $label], [$gosend($phone)['charged'], $gosend($phone)['benefit']], $phone);
        }
        // The fourth number is a Gold member too, but is priced like any number: no tier, no reason, the App is not asked.
        $fourth = $gosend('080000000504');
        $this->assertSame([17000, 3500, null], [$fourth['charged'], $fourth['discount'], $fourth['benefit']]);
        $this->assertSame(3, $this->memberLookups());
        // Going back to a number already asked keeps its benefit.
        $this->assertSame([0, 'Benefit Gold'], [$gosend('080000000501')['charged'], $gosend('080000000501')['benefit']]);

        // The order of the fourth number carries the usual ongkir.
        $this->post(route('cart.checkout'), $this->form(['shipping_option' => $fourth['id'], 'customer_phone' => '080000000504',
            'delivery_area_id' => $area['id'], 'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LERE]))->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['17000.00', 'added_to_transfer'], [$order->shipping_fee, $order->shipping_payer]);
        $this->assertArrayNotHasKey('benefit', $order->shipping_quote);
        $this->assertNull($order->shippingBenefitLabel());
    }

    public function test_a_number_typed_again_or_in_another_format_counts_once(): void
    {
        $this->fakeTiers();
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $benefit = fn (string $phone) => $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => $phone, 'area_kode' => self::LERE])
            ->assertOk()->json('options.0.benefit');

        foreach (['080000000501', '+62 800-0000-0501', '6280000000501', '8000 0000 501', '0800 0000 0501', '080000000501'] as $typed) {
            $this->assertSame('Benefit Gold', $benefit($typed), $typed);
        }
        // One number so far: two more different numbers still have their benefit, the next one does not.
        $this->assertSame('Benefit Platinum', $benefit('080000000502'));
        $this->assertSame('Benefit Diamond', $benefit('080000000503'));
        $this->assertNull($benefit('080000000504'));
        $this->assertSame('Benefit Gold', $benefit('+62 800 0000 0501'));
        $this->assertSame(3, $this->memberLookups());
    }

    public function test_without_a_checkout_page_no_number_is_asked(): void
    {
        $this->fakeTiers();
        $variant = $this->variant('Oud Sintetis', 425000);

        // A price request in a session that never opened the checkout page.
        $option = $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]]])
            ->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => '080000000501', 'area_kode' => self::LERE])->assertOk()->json('options.0');
        $this->assertSame([15000, null], [$option['charged'], $option['benefit']]);
        $this->assertSame(0, $this->memberLookups());
    }

    public function test_with_the_switch_off_the_app_is_never_asked(): void
    {
        config(['orders.member_benefits.enabled' => false]);
        $this->fakeServices(['member' => true, 'tier' => 'diamond', 'free_local_shipping' => ['eligible' => true, 'min_spend' => 0]]);
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);

        $this->get(route('cart.checkout.show'))->assertOk()->assertSee('"memberBenefits":false', false);
        $option = $this->postJson(route('cart.checkout.shipping'), $this->pin() + ['phone' => self::PHONE, 'area_kode' => self::LERE])->assertOk()->json('options.0');
        $this->assertSame([15000, null], [$option['charged'], $option['benefit']]);
        $this->assertSame(0, $this->memberLookups());

        config(['orders.member_benefits.enabled' => true]);
        $this->get(route('cart.checkout.show'))->assertOk()->assertSee('"memberBenefits":true', false);
    }

    /** Biteship prices GoSend Rp20.500 and GrabExpress Rp15.000; the App answers `$member` (an array is its `data`). */
    private function fakeServices(mixed $member): void
    {
        // A fresh fake per call; earlier recordings of this test are dropped.
        Http::swap(new Factory);
        Http::fake([
            self::MEMBERS => is_array($member) ? Http::response(['data' => $member]) : $member,
            'nominatim.openstreetmap.org/*' => $this->pinKecamatan === null ? Http::response('', 503)
                : Http::response(['address' => ['municipality' => $this->pinKecamatan]]),
            self::AREAS => Http::response(['success' => true, 'areas' => [['id' => 'IDPALUBARAT94221', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94221']]]),
            self::RATES => Http::response(['success' => true, 'pricing' => [
                ['courier_code' => 'grab', 'courier_service_code' => 'instant', 'price' => 15000, 'shipment_duration_range' => '1 - 3', 'shipment_duration_unit' => 'hours'],
                ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 20500, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'hours'],
            ]]),
        ]);
    }

    /** Four synthetic members: Gold, Platinum, Diamond and another Gold, each answered by its own number. */
    private function fakeTiers(): void
    {
        $tiers = ['6280000000501' => ['gold', 300000], '6280000000502' => ['platinum', 200000], '6280000000503' => ['diamond', 0], '6280000000504' => ['gold', 300000]];
        $this->fakeServices(function (HttpRequest $request) use ($tiers) {
            [$tier, $minimum] = $tiers[$request->data()['phone']] ?? [null, null];

            return Http::response(['data' => ['member' => $tier !== null, 'tier' => $tier,
                'free_local_shipping' => ['eligible' => $tier !== null, 'min_spend' => $minimum]]]);
        });
    }

    private function memberLookups(): int
    {
        return Http::recorded(fn (HttpRequest $request) => $request->url() === 'https://'.self::MEMBERS)->count();
    }

    /** A synthetic pin in Palu Barat, away from the store. */
    private function pin(): array
    {
        return ['mode' => 'instant', 'latitude' => -0.8951, 'longitude' => 119.8561];
    }

    private function review(array $lines): void
    {
        $cart = [];
        foreach ($lines as $id => $quantity) {
            $cart[$id] = ['variant_id' => $id, 'quantity' => $quantity];
        }
        $this->withSession(['cart' => $cart])->get(route('cart.checkout.show'))->assertOk();
    }

    private function form(array $overrides = []): array
    {
        return array_replace([
            'customer_name' => 'E2E Member Sintetis', 'customer_phone' => self::PHONE, 'delivery' => 'local_delivery',
            'customer_address' => 'Jl. Sintetis No. 1, patokan uji', 'packaging' => 'paperbag', 'payment_preference' => 'transfer',
            'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ], $overrides);
    }

    private function variant(string $name, int $price): ProductVariant
    {
        $brand = Brand::firstOrCreate(['name' => 'E2E Brand Sintetis'], ['is_active' => true]);
        $category = Category::firstOrCreate(['name' => 'EDP']);
        $product = Product::create([
            'brand_id' => $brand->id, 'category_id' => $category->id, 'name' => $name, 'description' => 'Sintetis.',
            'base_price' => $price, 'gender' => 'Unisex', 'is_active' => true,
            'availability_status' => 'available', 'availability_source' => 'qammaris_app',
        ]);

        return ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => $price, 'sku' => 'MEMBER01-'.uniqid(), 'stock' => 5, 'is_active' => true]);
    }
}
