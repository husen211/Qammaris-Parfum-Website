<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\Wilayah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * ORD-30 (Owner 2026-12-07, card #215): the checkout's "Alamat pengiriman" block after kliketc.com: name, phone with
 * +62, one kelurahan search (our own list, resolved to Biteship's area for J&T), the written address, the optional
 * pin; Ambil di toko never hides the address. Plus the admin card's Google place search beside the paste.
 */
class CheckoutAddressFlowTest extends TestCase
{
    use RefreshDatabase;

    private const RATES = 'api.biteship.com/v1/rates/couriers';

    private const AREAS = 'api.biteship.com/v1/maps/areas*';

    private const LERE = '72.71.02.1009';

    private const UJUNA = '72.71.02.1002';

    private const KAMONJI = '72.71.02.1007';

    private const TALISE = '72.71.08.1003';

    private const LALOMBI = '72.03.04.2001';

    private const BIMA_LERE = '52.06.10.2005';

    /** A synthetic pin in Palu Barat, away from the store. */
    private const PIN = ['pin_latitude' => '-0.8951000', 'pin_longitude' => '119.8561000'];

    private string $fixture;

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
            'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com',
        ]);
        $rows = [
            [self::LERE, 'Lere', 'Palu Barat', 'Palu', 'Sulawesi Tengah', '94221'],
            [self::UJUNA, 'Ujuna', 'Palu Barat', 'Palu', 'Sulawesi Tengah', '94222'],
            [self::KAMONJI, 'Kamonji', 'Palu Barat', 'Palu', 'Sulawesi Tengah', '94223'],
            [self::TALISE, 'Talise', 'Mantikulore', 'Palu', 'Sulawesi Tengah', '94118'],
            ['72.10.05.2001', 'Bora', 'Sigi Biromaru', 'Kab. Sigi', 'Sulawesi Tengah', '94367'],
            [self::LALOMBI, 'Lalombi', 'Banawa Selatan', 'Kab. Donggala', 'Sulawesi Tengah', '94353'],
            ['52.06.10.2005', 'Lere', 'Parado', 'Kab. Bima', 'Nusa Tenggara Barat', '84170'],
            ['32.15.02.1001', 'Palumbonsari', 'Karawang Timur', 'Kab. Karawang', 'Jawa Barat', '41314'],
            ['11.01.02.2018', "Pasi Kuala Ba'u", 'Kluet Utara', 'Kab. Aceh Selatan', 'Aceh', ''],
        ];
        foreach (range(1, 25) as $n) {
            $rows[] = [sprintf('31.71.05.%04d', 1000 + $n), "Jaya {$n}", 'Cempaka Putih', 'Jakarta Pusat', 'DKI Jakarta', '10510'];
        }
        $this->fixture = tempnam(sys_get_temp_dir(), 'wilayah').'.tsv.gz';
        file_put_contents($this->fixture, gzencode(implode("\n", array_map(fn ($row) => implode("\t", $row), $rows))."\nnot a row\n"));
        Wilayah::import($this->fixture);
    }

    protected function tearDown(): void
    {
        @unlink($this->fixture);
        parent::tearDown();
    }

    public function test_the_destination_search_lists_kelurahan_ranked_with_places_around_the_store_first(): void
    {
        Http::fake();
        $this->assertSame(34, DB::table(Wilayah::TABLE)->count(), 'a malformed line is skipped');
        $this->assertSame(34, Wilayah::import($this->fixture), 'importing again changes nothing');
        $this->assertSame(34, DB::table(Wilayah::TABLE)->count());

        $this->getJson(route('cart.checkout.areas', ['q' => 'lere']))->assertOk()->assertExactJson(['areas' => [
            ['kode' => self::LERE, 'label' => 'Lere, Palu Barat, Palu, Sulawesi Tengah, 94221', 'kecamatan' => 'Palu Barat'],
            ['kode' => '52.06.10.2005', 'label' => 'Lere, Parado, Kab. Bima, Nusa Tenggara Barat, 84170', 'kecamatan' => 'Parado'],
        ]]);
        // Every word must match, in any order, with or without "Kel."/"Kota".
        $this->assertSame([self::LERE], array_column($this->getJson(route('cart.checkout.areas', ['q' => 'Kel. Lere, Kota Palu']))->json('areas'), 'kode'));
        // A kecamatan typed in full lists its kelurahan before a namesake that only starts with the word.
        $this->assertSame([self::KAMONJI, self::LERE, self::UJUNA], array_slice(array_column($this->getJson(route('cart.checkout.areas', ['q' => 'palu barat']))->json('areas'), 'kode'), 0, 3), 'then by name');
        $this->assertSame(['72.10.05.2001'], array_column($this->getJson(route('cart.checkout.areas', ['q' => '94367']))->json('areas'), 'kode'), 'a kode pos finds its kelurahan');
        $this->assertSame('Pasi Kuala Ba\'u, Kluet Utara, Kab. Aceh Selatan, Aceh', $this->getJson(route('cart.checkout.areas', ['q' => 'kuala ba u']))->json('areas.0.label'), 'no kode pos: none in the label');
        $this->assertCount(20, $this->getJson(route('cart.checkout.areas', ['q' => 'jaya']))->json('areas'), 'at most 20');
        $this->getJson(route('cart.checkout.areas', ['q' => 'le']))->assertUnprocessable();
        $this->getJson(route('cart.checkout.areas'))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_when_the_list_finds_nothing_biteship_rows_are_offered_as_before(): void
    {
        Http::fake([self::AREAS => Http::response(['success' => true, 'areas' => [['id' => 'IDNP28IDNC248IDND2564IDZ90141', 'name' => 'Makassar, Makassar, Sulawesi Selatan. 90141']]])]);

        $this->getJson(route('cart.checkout.areas', ['q' => 'Makassar']))->assertOk()
            ->assertExactJson(['areas' => [['id' => 'IDNP28IDNC248IDND2564IDZ90141', 'label' => 'Makassar, Makassar, Sulawesi Selatan. 90141', 'pin_required' => false]]]);
        Http::assertSent(fn (HttpRequest $request) => str_contains(urldecode($request->url()), 'input=makassar'));
    }

    public function test_a_picked_kelurahan_resolves_to_the_biteship_area_of_its_kecamatan_city_and_postcode(): void
    {
        Http::fake([self::AREAS => function (HttpRequest $request) {
            return Http::response(['success' => true, 'areas' => str_contains(urldecode($request->url()), 'input=palu barat') ? [
                ['id' => 'IDPALUBARAT94221', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94221'],
                ['id' => 'IDPALUBARAT94222', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94222'],
                ['id' => 'IDELSEWHERE94222', 'name' => 'Palu Barat, Lain, Sulawesi Tengah. 94222'],
            ] : [['id' => 'IDPALUTIMUR94111', 'name' => 'Palu Timur, Palu, Sulawesi Tengah. 94111']]]);
        }]);

        $this->getJson(route('cart.checkout.areas', ['kode' => self::UJUNA]))->assertOk()->assertExactJson(['area' => [
            'id' => 'IDPALUBARAT94222', 'label' => 'Ujuna, Palu Barat, Palu, Sulawesi Tengah, 94222', 'kode' => self::UJUNA, 'kecamatan' => 'Palu Barat',
            'pin_required' => true,
        ]]);
        $this->assertSame('IDPALUBARAT94221', $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area.id'));
        // No Biteship area with its postcode: the same kecamatan and city.
        $this->assertSame('IDPALUBARAT94221', $this->getJson(route('cart.checkout.areas', ['kode' => self::KAMONJI]))->json('area.id'));
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => str_contains(urldecode($request->url()), 'input=palu barat palu'));
        // Asked again: from the cache, and the area still prices J&T (its Biteship label is known).
        $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->assertOk();
        Http::assertSentCount(1);

        // Biteship has no area for the kecamatan and city: its own rows to choose from, nothing remembered.
        $this->getJson(route('cart.checkout.areas', ['kode' => self::TALISE]))->assertOk()->assertExactJson(['area' => null, 'areas' => [
            ['id' => 'IDPALUTIMUR94111', 'label' => 'Palu Timur, Palu, Sulawesi Tengah. 94111', 'pin_required' => true],
        ]]);
        $this->getJson(route('cart.checkout.areas', ['kode' => '99.99.99.9999']))->assertNotFound();
        $this->getJson(route('cart.checkout.areas', ['kode' => '72.71.02']))->assertUnprocessable();
    }

    public function test_the_order_keeps_the_picked_kelurahan_and_a_forged_pair_is_ignored(): void
    {
        Http::fake([
            self::AREAS => Http::response(['success' => true, 'areas' => [
                ['id' => 'IDPALUBARAT94221', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94221'],
                ['id' => 'IDPALUBARAT94222', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94222'],
            ]]),
            self::RATES => Http::response(['success' => true, 'pricing' => [['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 12000, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'days']]]),
        ]);
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::UJUNA]))->json('area');
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id'], 'area_label' => $area['label']])->assertOk()->json('options.0');

        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id'], 'delivery_area_id' => $area['id'],
            'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::UJUNA] + self::PIN))->assertRedirect();
        $order = OnlineOrder::latest('id')->first();
        $this->assertSame(['Ujuna', 'Palu Barat', '94222', 'intercity', self::UJUNA], [$order->subdistrict, $order->district, $order->postcode, $order->fulfillment, $order->wilayah_kode]);
        $this->assertSame('Palu Barat, Palu, Sulawesi Tengah. 94222', $order->shipping_quote['destination']['area_label'], 'J&T is priced to Biteship\'s own area');

        // Another kelurahan's code posted with this area: not the pair this site resolved, so only Biteship's area counts.
        $this->review([$variant->id => 1]);
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->json('options.0');
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id'], 'delivery_area_id' => $area['id'], 'delivery_area_kode' => self::LERE] + self::PIN))->assertRedirect();
        $order = OnlineOrder::latest('id')->first();
        $this->assertSame([null, 'Palu Barat', '94222', null], [$order->subdistrict, $order->district, $order->postcode, $order->wilayah_kode]);
    }

    public function test_ambil_di_toko_keeps_the_address_on_screen_and_a_courier_can_be_chosen_again(): void
    {
        Http::fake([
            self::AREAS => Http::response(['success' => true, 'areas' => [['id' => 'IDPALUBARAT94221', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94221']]]),
            self::RATES => Http::response(['success' => true, 'pricing' => [['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 12000, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'days']]]),
        ]);
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);

        // Before any destination: Ambil di toko is there, the pin card waits, the address is required.
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk()->assertSee('Pilih daerah dulu, ongkir muncul di sini.'));
        $this->assertStringContainsString('name="shipping_option" value="pickup"', $page);
        $this->assertStringContainsString('data-pickup-note hidden', $page);
        $this->assertStringContainsString('<textarea id="customer_address" name="customer_address" rows="3" required', $page);

        // Pickup refused for another reason comes back with pickup chosen: the address block is still on screen,
        // optional and said so, and the couriers stay choosable.
        $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_name' => 'X', 'customer_address' => '']))
            ->assertRedirect(route('cart.checkout.show'));
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk()
            ->assertSee('Ambil di toko dipilih, jadi alamat boleh dikosongkan.')->assertSee('data-area-open', false)->assertSee('Tandai lokasi'));
        $this->assertStringContainsString('data-address-section>', $page);
        $this->assertStringNotContainsString('data-pickup-note hidden', $page);
        $this->assertMatchesRegularExpression('/name="shipping_option" value="pickup"[^>]* checked/', $page);
        $this->assertStringNotContainsString('<textarea id="customer_address" name="customer_address" rows="3" required', $page);

        // Back to a courier: J&T is priced and the order is a delivery with its address.
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area');
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->assertOk()->json('options.0');
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id'], 'delivery_area_id' => $area['id'], 'delivery_area_kode' => self::LERE] + self::PIN))->assertRedirect();
        $order = OnlineOrder::latest('id')->first();
        $this->assertSame(['intercity', 'Jl. Sintetis No. 1, patokan uji', 'Lere'], [$order->fulfillment, $order->address, $order->subdistrict]);

        // And pickup itself still needs no address and no destination.
        $this->review([$variant->id => 1]);
        $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_address' => '', 'delivery_area_kode' => self::LERE]))->assertRedirect();
        $order = OnlineOrder::latest('id')->first();
        $this->assertSame(['pickup', null, null], [$order->fulfillment, $order->address, $order->subdistrict]);
    }

    public function test_the_phone_takes_812_08_62_and_plus_62(): void
    {
        $variant = $this->variant('Oud Sintetis', 425000);
        foreach ([['812 3456 7890', '+6281234567890'], ['0812-3456-7890', '081234567890'], ['6281234567890', '6281234567890'], ['+62 812 3456 7890', '+6281234567890']] as [$typed, $stored]) {
            $this->review([$variant->id => 1]);
            $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_address' => '', 'customer_phone' => $typed]))->assertSessionHasNoErrors()->assertRedirect();
            $order = OnlineOrder::latest('id')->first();
            $this->assertSame($stored, $order->customer_phone, $typed);
            $this->assertSame('081234567890', PhoneNumber::local($order->customer_phone), $typed);
        }
        $this->review([$variant->id => 1]);
        $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_phone' => '12 34']))->assertSessionHasErrors('customer_phone');
        $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_phone' => 'nomor saya']))->assertSessionHasErrors('customer_phone');
    }

    public function test_the_checkout_is_a_task_page_with_the_total_at_the_bottom(): void
    {
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);

        $this->get(route('cart.checkout.show'))->assertOk()
            ->assertSee('Navigasi pesanan')->assertDontSee('<footer', false)
            ->assertSee('data-checkout-bar', false)->assertSee('Total tagihan')->assertSee('aria-controls="checkout-breakdown"', false)
            ->assertSee('id="checkout-breakdown" data-bar-breakdown hidden', false)->assertSee('Pilih pembayaran');
    }

    public function test_the_admin_pin_card_searches_places_only_with_the_google_key(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh());

        config(['services.google_maps.browser_key' => null]);
        $this->get(route('admin.orders.create'))->assertOk()->assertSee('placeholder="Tempel link atau koordinat"', false)
            ->assertDontSee('data-pin-places', false)->assertDontSee('aria-controls="new-order-location-url-places"', false);

        config(['services.google_maps.browser_key' => 'synthetic-browser-key']);
        $this->get(route('admin.orders.create'))->assertOk()->assertSee('placeholder="Tempel link atau cari alamat"', false)
            ->assertSee('data-pin-places', false)->assertSee('role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="new-order-location-url-places"', false)
            ->assertSee('Pilih alamat dari daftar.')
            ->assertSee('Tempel Sharelok, link Google Maps, atau koordinat; atau ketik alamat lalu pilih dari daftar.')
            // Paste stays: the signed-in Sharelok reader is still on the card.
            ->assertSee('data-pin-read-url="'.route('admin.orders.pin.read').'"', false);
    }

    /** The page with runs of whitespace made one space (Blade's @if leaves extra spaces inside tags). */
    public function test_a_palu_delivery_needs_the_pin_for_every_courier_and_keeps_it_with_j_and_t(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->assertOk()->assertJsonPath('area.pin_required', true)->json('area');
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->assertOk()->json('options.0');
        $jnt = ['shipping_option' => $option['id'], 'delivery_area_id' => $area['id'], 'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LERE];

        // No pin: refused with one short line at the card, which comes back marked as required; nothing is created.
        // The last GET was the destination lookup (JSON): the refusal still returns to the checkout page.
        $this->post(route('cart.checkout'), $this->form('intercity', $jnt))
            ->assertRedirect(route('cart.checkout.show'))->assertSessionHasErrors(['pin_latitude' => 'Tandai titik alamat di peta.']);
        $this->assertSame(0, OnlineOrder::count());
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('data-instant-pin data-pin-required="true"', $page);
        $this->assertStringContainsString('data-pin-required-mark >*</span>', $page);
        $this->assertStringContainsString('data-pin-optional-mark hidden >(opsional)</span>', $page);
        $this->assertStringContainsString('data-invalid="true"', $page);
        $this->assertMatchesRegularExpression('/data-pin-error role="alert" class="text-sm text-red-700" >Tandai titik alamat di peta\.<\/p>/', $page);
        $this->assertStringContainsString('Tandai titik alamat untuk menggunakan kurir instan', $page);

        // With the pin and J&T: accepted, and staff get the customer's point.
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->assertOk()->json('options.0');
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id']] + $jnt + self::PIN))->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['intercity', 'jnt', 'https://www.google.com/maps?q=-0.895100,119.856100'], [$order->fulfillment, $order->shipping_quote['kind'], $order->location_url]);

        // A pin on the store is still refused.
        $this->review([$variant->id => 1]);
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->json('options.0');
        $store = ['pin_latitude' => (string) config('orders.shipping_quotes.origin.latitude'), 'pin_longitude' => (string) config('orders.shipping_quotes.origin.longitude')];
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id']] + $jnt + $store))->assertSessionHasErrors('pin_latitude');
    }

    public function test_a_donggala_pin_outside_the_instant_area_is_kept_with_j_and_t_only(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LALOMBI]))->assertOk()->assertJsonPath('area.pin_required', true)->json('area');
        $outside = ['pin_latitude' => '-0.4500000', 'pin_longitude' => '119.8000000'];

        // Instant pricing refuses the point exactly as before; J&T still prices the area.
        $this->postJson(route('cart.checkout.shipping'), ['mode' => 'instant', 'latitude' => -0.45, 'longitude' => 119.8])->assertOk()->assertExactJson(['options' => [], 'reason' => 'outside_area']);
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->assertOk()->json('options.0');
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id'], 'delivery_area_id' => $area['id'],
            'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LALOMBI] + $outside))->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['intercity', 'jnt', 'https://www.google.com/maps?q=-0.450000,119.800000', 'Lalombi'],
            [$order->fulfillment, $order->shipping_quote['kind'], $order->location_url, $order->subdistrict]);

        // Refused for another reason: the point comes back with the line under it.
        $this->review([$variant->id => 1]);
        $this->from(route('cart.checkout.show'))->post(route('cart.checkout'), $this->form('intercity', ['customer_name' => 'X', 'shipping_option' => $option['id'],
            'delivery_area_id' => $area['id'], 'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LALOMBI] + $outside))->assertSessionHasErrors('customer_name');
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('name="pin_latitude" value="-0.45"', $page);
        $this->assertStringContainsString('<p data-pin-outside class="text-sm text-gray-600" >Di luar jangkauan kurir instan. Pakai J&amp;T.</p>', $page);
    }

    public function test_outside_the_three_areas_and_for_pickup_no_pin_is_needed(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $this->assertFalse($this->getJson(route('cart.checkout.areas', ['kode' => self::BIMA_LERE]))->assertOk()->json('area.pin_required'));
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::BIMA_LERE]))->json('area');
        $option = $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $area['id']])->assertOk()->json('options.0');
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option['id'], 'delivery_area_id' => $area['id'], 'delivery_area_kode' => self::BIMA_LERE]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull(OnlineOrder::sole()->location_url);

        // Ambil di toko in Palu: no pin, and a stray pin is not kept.
        $this->review([$variant->id => 1]);
        $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_address' => '', 'delivery_area_kode' => self::LERE]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->review([$variant->id => 1]);
        $this->post(route('cart.checkout'), $this->form('pickup', ['shipping_option' => 'pickup', 'customer_address' => '', 'delivery_area_kode' => self::LERE] + self::PIN))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([['pickup', null], ['pickup', null]], OnlineOrder::query()->where('fulfillment', 'pickup')->get()->map(fn ($order) => [$order->fulfillment, $order->location_url])->all());

        // The area list in config decides: widen it and Bima needs a pin too.
        config(['orders.shipping_quotes.pin_required_areas' => [['kota' => 'Kab. Bima', 'provinsi' => 'Nusa Tenggara Barat']]]);
        $this->assertTrue($this->getJson(route('cart.checkout.areas', ['kode' => self::BIMA_LERE]))->json('area.pin_required'));
        $this->assertFalse($this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area.pin_required'));
    }

    public function test_the_pin_rule_follows_the_area_this_site_resolved_never_the_posted_kode(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $palu = $this->getJson(route('cart.checkout.areas', ['kode' => self::LERE]))->json('area');
        $bima = $this->getJson(route('cart.checkout.areas', ['kode' => self::BIMA_LERE]))->json('area');
        $option = fn () => $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => $palu['id']])->assertOk()->json('options.0.id');

        // A Palu area posted without its kode: Biteship's own label of the area says Palu.
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option(), 'delivery_area_id' => $palu['id']]))
            ->assertSessionHasErrors(['pin_latitude' => 'Tandai titik alamat di peta.']);
        // A Bima kode with the Palu area: not the pair this site resolved, so the area decides.
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option(), 'delivery_area_id' => $palu['id'], 'delivery_area_kode' => self::BIMA_LERE]))
            ->assertSessionHasErrors('pin_latitude');
        // No area this site can vouch for: Dalam Kota (only ever Palu, Sigi or Donggala) still needs the pin, and a
        // Palu J&T price sent with an area this site never answered is refused as stale.
        $this->post(route('cart.checkout'), $this->form('local_delivery', ['shipping_option' => 'manual', 'shipping_payment' => 'added_to_transfer']))
            ->assertSessionHasErrors('pin_latitude');
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option(), 'delivery_area_id' => 'IDNEVERANSWERED', 'delivery_area_kode' => self::LERE]))
            ->assertSessionHasNoErrors()->assertRedirect(route('cart.checkout.show'))->assertSessionHas('error');
        // A J&T price for Palu sent with the Bima area (which needs no pin) is a stale price: refused, nothing made.
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option(), 'delivery_area_id' => $bima['id'], 'delivery_area_kode' => self::BIMA_LERE]))
            ->assertSessionHasNoErrors()->assertRedirect(route('cart.checkout.show'))->assertSessionHas('error');
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_biteship_rows_without_a_kelurahan_carry_the_same_pin_rule(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $option = fn () => $this->postJson(route('cart.checkout.shipping'), ['mode' => 'jnt', 'area_id' => 'IDPALUBARAT94221'])->assertOk()->json('options.0.id');

        // When our list finds nothing, Biteship's own rows carry the same rule, and the server applies it on submit.
        $this->getJson(route('cart.checkout.areas', ['q' => 'Palu Utara Raya']))->assertOk()
            ->assertJsonPath('areas.0.id', 'IDPALUBARAT94221')->assertJsonPath('areas.0.pin_required', true);
        $this->getJson(route('cart.checkout.areas', ['q' => 'Parado Raya']))->assertOk()->assertJsonPath('areas.0.pin_required', false);
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option(), 'delivery_area_id' => 'IDPALUBARAT94221',
            'delivery_area_label' => 'Palu Barat, Palu, Sulawesi Tengah. 94221']))->assertSessionHasErrors('pin_latitude');
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('data-instant-pin data-pin-required="true"', $page);

        // With the pin it is accepted; a posted kecamatan and kelurahan never replace what the area says.
        $this->post(route('cart.checkout'), $this->form('intercity', ['shipping_option' => $option(), 'delivery_area_id' => 'IDPALUBARAT94221',
            'district' => 'Kecamatan Palsu', 'subdistrict' => 'Kelurahan Palsu'] + self::PIN))->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['Palu Barat', null, '94221'], [$order->district, $order->subdistrict, $order->postcode]);
    }

    public function test_ongkir_by_admin_with_a_pin_outside_the_instant_box_is_luar_kota(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $area = $this->getJson(route('cart.checkout.areas', ['kode' => self::LALOMBI]))->json('area');
        $outside = ['pin_latitude' => '-0.4500000', 'pin_longitude' => '119.8000000'];

        // A browser that still sends Dalam Kota with "Ongkir dikonfirmasi admin": the server follows the pin.
        $this->post(route('cart.checkout'), $this->form('local_delivery', ['shipping_option' => 'manual', 'shipping_payment' => 'cash_to_driver',
            'delivery_area_id' => $area['id'], 'delivery_area_label' => $area['label'], 'delivery_area_kode' => self::LALOMBI] + $outside))
            ->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['intercity', 'https://www.google.com/maps?q=-0.450000,119.800000', 'added_to_transfer'], [$order->fulfillment, $order->location_url, $order->shipping_payer]);

        // Inside the box, manual stays Dalam Kota.
        $this->review([$variant->id => 1]);
        $this->post(route('cart.checkout'), $this->form('local_delivery', ['shipping_option' => 'manual', 'shipping_payment' => 'cash_to_driver',
            'delivery_area_id' => $area['id'], 'delivery_area_kode' => self::LALOMBI] + self::PIN))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('local_delivery', OnlineOrder::latest('id')->first()->fulfillment);
    }

    public function test_a_short_leftover_address_never_blocks_ambil_di_toko(): void
    {
        $this->fakeBiteship();
        $variant = $this->variant('Oud Sintetis', 425000);
        $this->review([$variant->id => 1]);
        $this->from(route('cart.checkout.show'))->post(route('cart.checkout'), $this->form('pickup', ['customer_name' => 'X', 'shipping_option' => 'pickup', 'customer_address' => 'Jl. A']))
            ->assertSessionHasErrors('customer_name');
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertMatchesRegularExpression('/<textarea id="customer_address" name="customer_address" rows="3" maxlength="500"/', $page);
    }

    public function test_the_kelurahan_search_needs_real_words_and_the_load_can_run_again(): void
    {
        $this->assertSame([], Wilayah::search('a b c'));
        $this->assertSame([], Wilayah::search('l e r e'));
        // Beyond four words the rest is ignored; the first four still find Lere.
        $this->assertSame(self::LERE, Wilayah::search('lere palu barat sulawesi tengah 94221 indonesia raya')[0]['kode'] ?? null);

        // The migration finds the table already there (a load that stopped halfway) and the load upserts again.
        $before = DB::table(Wilayah::TABLE)->count();
        (require database_path('migrations/2026_12_07_100000_create_wilayah_kelurahan_table.php'))->up();
        $this->assertSame($before, Wilayah::import($this->fixture));
        $this->assertSame($before, DB::table(Wilayah::TABLE)->count());
    }

    private function fakeBiteship(): void
    {
        Http::fake([
            self::AREAS => function (HttpRequest $request) {
                $input = urldecode($request->url());

                return Http::response(['success' => true, 'areas' => match (true) {
                    str_contains($input, 'banawa selatan') => [['id' => 'IDBANAWASEL94353', 'name' => 'Banawa Selatan, Donggala, Sulawesi Tengah. 94353']],
                    str_contains($input, 'parado') => [['id' => 'IDPARADO84170', 'name' => 'Parado, Bima, Nusa Tenggara Barat. 84170']],
                    default => [['id' => 'IDPALUBARAT94221', 'name' => 'Palu Barat, Palu, Sulawesi Tengah. 94221']],
                }]);
            },
            self::RATES => Http::response(['success' => true, 'pricing' => [['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 12000, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'days']]]),
        ]);
    }

    private function html($response): string
    {
        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    private function review(array $lines): void
    {
        $cart = [];
        foreach ($lines as $id => $quantity) {
            $cart[$id] = ['variant_id' => $id, 'quantity' => $quantity];
        }
        $this->withSession(['cart' => $cart])->get(route('cart.checkout.show'))->assertOk();
    }

    private function form(string $delivery, array $overrides = []): array
    {
        return array_replace([
            'customer_name' => 'E2E Pembeli Sintetis', 'customer_phone' => '080000000101', 'delivery' => $delivery,
            'customer_address' => 'Jl. Sintetis No. 1, patokan uji', 'packaging' => 'no_paperbag', 'payment_preference' => 'transfer',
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

        return ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => $price, 'sku' => 'ORD30-'.uniqid(), 'stock' => 5, 'is_active' => true]);
    }
}
