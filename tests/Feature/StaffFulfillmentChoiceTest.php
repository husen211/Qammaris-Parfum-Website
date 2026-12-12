<?php

namespace Tests\Feature;

use App\Models\OnlineOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SeedsWilayah;
use Tests\TestCase;

/**
 * ORD-30 (Owner 2026-12-07): staff "Cara menerima" is three large choices; address, kode pos and the Titik antar card
 * wait for one; Kirim ke luar kota keeps an optional pin with its map, anywhere; the Pembayaran step has no Maps link.
 */
class StaffFulfillmentChoiceTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SeedsWilayah;

    private const PETOBO = 'https://www.google.com/maps?q=-0.938500,119.905500';

    private const MAKASSAR = 'https://www.google.com/maps?q=-5.147700,119.432700';

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedWilayah();
        config(['orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.shipping_quotes.enabled' => true, 'services.google_maps.browser_key' => null]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        Http::fake(fn (Request $request) => Http::response(['success' => false], 500));
    }

    private function html($response): string
    {
        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    /** The "Cara menerima" fieldset alone, so layout checks do not depend on the rest of the page. */
    private function picker(string $page): string
    {
        $marker = strpos($page, 'data-fulfillment-choice');
        $this->assertNotFalse($marker);
        $start = strrpos(substr($page, 0, $marker), '<fieldset');

        return substr($page, $start, strpos($page, '</fieldset>', $start) - $start);
    }

    public function test_buat_pesanan_offers_three_choices_and_holds_the_address_until_one_is_chosen(): void
    {
        $page = $this->html($this->actingAs($this->staff)->get(route('admin.orders.create'))->assertOk());

        $this->assertStringNotContainsString('<select id="fulfillment"', $page);
        foreach (OnlineOrder::FULFILLMENTS as $value => $label) {
            $this->assertMatchesRegularExpression('/<input type="radio" name="fulfillment" value="'.$value.'" class="sr-only" data-label="'.preg_quote($label, '/').'" data-fulfillment >/', $page);
            $this->assertStringContainsString('data-choice-label>'.$label.'</span>', $page);
        }
        // ADM-06: sized by its own width (rows when narrow, three tiles from 42rem), not by the screen.
        $picker = $this->picker($page);
        $this->assertStringContainsString('<div class="@container mt-1"> <div data-fulfillment-group', $picker);
        $this->assertStringContainsString('@2xl:grid-cols-3', $picker);
        $this->assertStringNotContainsString('sm:grid-cols-3', $picker);
        $this->assertStringContainsString('data-fulfillment-group data-unchosen="true"', $page);
        $this->assertStringContainsString('data-fulfillment-prompt >Pilih cara menerima dulu. Kolom alamat muncul setelah ini.</p>', $page);
        // Address, kode pos and the Titik antar card stay hidden until a way of receiving is chosen.
        $this->assertSame(1, preg_match_all('/data-show-for="local_delivery intercity" hidden/', $page) - 1);
        $this->assertStringContainsString('data-show-for="intercity" hidden', $page);
        $this->assertStringContainsString('placeholder="Nama lengkap"', $page);
        $this->assertStringContainsString('placeholder="08xx xxxx xxxx"', $page);
        $this->assertStringContainsString('placeholder="Nama jalan, no. rumah, patokan"', $page);
        $this->assertStringContainsString('data-coverage-notice hidden', $page);
    }

    public function test_filling_now_without_a_choice_is_refused_at_the_group_while_the_link_path_may_stay_empty(): void
    {
        $this->v2Order(null); // the catalog lines
        $items = [['variant_id' => array_key_first($this->orderLines), 'quantity' => 1]];
        $this->actingAs($this->staff);

        $this->from(route('admin.orders.create'))->post(route('admin.orders.store'), ['items' => $items, 'fill_customer' => '1',
            'customer_name' => 'E2E Uji Pilihan', 'customer_phone' => '080000000301', 'packaging' => 'paperbag'])
            ->assertSessionHasErrors(['fulfillment' => 'Pilih cara menerima pesanan.']);
        $refused = $this->html($this->get(route('admin.orders.create'))->assertOk());
        $this->assertStringContainsString('aria-invalid="true"', $refused);
        $this->assertStringContainsString('data-fulfillment-error >Pilih cara menerima pesanan.</p>', $refused);
        $this->assertStringContainsString('data-fulfillment-prompt hidden', $refused);

        $this->post(route('admin.orders.store'), ['items' => $items, 'fill_customer' => '0'])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_luar_kota_keeps_an_optional_pin_anywhere_while_dalam_kota_keeps_it_in_palu(): void
    {
        $this->v2Order(null);
        $payload = ['items' => [['variant_id' => array_key_first($this->orderLines), 'quantity' => 1]], 'fill_customer' => '1',
            'customer_name' => 'E2E Uji Luar Kota', 'customer_phone' => '080000000302', 'address' => 'Jl. Sintetis Makassar No. 1', 'wilayah_kode' => self::KARUWISI, 'packaging' => 'paperbag'];
        $this->actingAs($this->staff);

        $this->post(route('admin.orders.store'), $payload + ['fulfillment' => 'local_delivery', 'location_url' => self::MAKASSAR])
            ->assertSessionHasErrors(['location_url' => 'Koordinat harus di Palu dan sekitarnya.']);
        $this->post(route('admin.orders.store'), $payload + ['fulfillment' => 'intercity', 'location_url' => 'bukan titik'])
            ->assertSessionHasErrors('location_url');
        $this->post(route('admin.orders.store'), $payload + ['fulfillment' => 'intercity'])->assertSessionHasNoErrors();
        $this->post(route('admin.orders.store'), ['customer_name' => 'E2E Uji Pin Makassar'] + $payload + ['fulfillment' => 'intercity', 'location_url' => self::MAKASSAR])
            ->assertSessionHasNoErrors();
        $made = OnlineOrder::query()->where('customer_name', 'E2E Uji Pin Makassar')->sole();
        $this->assertSame(['intercity', self::MAKASSAR], [$made->fulfillment, $made->location_url]);

        // Data penerima shows the luar kota choice, the card with its map, and a far pin without a Palu kecamatan.
        $page = $this->html($this->get(route('admin.orders.show', $made))->assertOk());
        $this->assertMatchesRegularExpression('/value="intercity" class="sr-only" data-label="Kirim ke luar kota" data-fulfillment checked/', $page);
        $this->assertStringContainsString('data-fulfillment-group data-unchosen="false"', $page);
        $this->assertStringContainsString('data-fulfillment-prompt hidden', $page);
        // ADM-06 (the Owner's case): in the narrow right column Nama/Nomor HP and the picker follow the card's width.
        $this->assertStringContainsString('<div class="@container"> <div class="grid gap-4 @md:grid-cols-2"> <div> <label for="customer_name"', $page);
        $this->assertStringNotContainsString('<div class="grid gap-4 sm:grid-cols-2"> <div> <label for="customer_name"', $page);
        $picker = $this->picker($page);
        $this->assertStringContainsString('@2xl:grid-cols-3', $picker);
        $this->assertStringNotContainsString('sm:grid-cols-3', $picker);
        $this->assertMatchesRegularExpression('/Titik terbaca: ±\d+,\d km dari toko<\/p>/', $page);
        $this->assertStringNotContainsString('sekitar Tatanga', $page);
        $this->assertMatchesRegularExpression('/<div data-pin-card-map >/', $page);
    }

    public function test_ubah_pesanan_uses_the_same_choices_and_keeps_a_luar_kota_pin(): void
    {
        $order = $this->v2Order('intercity');
        $page = $this->html($this->actingAs($this->staff)->get(route('admin.orders.v2.edit', $order))->assertOk());
        $this->assertStringContainsString('data-fulfillment-choice', $page);
        $this->assertStringNotContainsString('data-local-fields', $page);
        foreach (OnlineOrder::FULFILLMENTS as $label) {
            $this->assertStringContainsString('data-choice-label>'.$label.'</span>', $page);
        }
        // ADM-06: the same picker as Data penerima (one partial), with the short hints under the labels.
        $this->assertStringContainsString('data-fulfillment-group data-unchosen="false"', $page);
        $picker = $this->picker($page);
        $this->assertStringContainsString('@2xl:grid-cols-3', $picker);
        $this->assertStringContainsString('Kurir instan</span>', $picker);
        $this->assertStringNotContainsString('data-fulfillment-prompt', $picker);
        $this->assertStringContainsString('data-fulfillment-error hidden', $picker);

        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision, 'fulfillment' => 'intercity',
            'address' => 'Jl. Sintetis Makassar No. 1', 'wilayah_kode' => self::KARUWISI, 'location_url' => self::PETOBO,
            'items' => $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all()])->assertSessionHasNoErrors();
        $this->assertSame(self::PETOBO, $order->fresh()->location_url);
    }

    public function test_ubah_pesanan_shows_a_refused_cara_menerima_on_the_choice_itself(): void
    {
        // ADM-06: Ubah pesanan now has the same error line as Data penerima, read out on the radios.
        $order = $this->v2Order('intercity');
        $this->actingAs($this->staff);
        $this->from(route('admin.orders.v2.edit', $order))->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision,
            'fulfillment' => 'drone'])
            ->assertRedirect(route('admin.orders.v2.edit', $order))->assertSessionHasErrors('fulfillment');

        $picker = $this->picker($this->html($this->get(route('admin.orders.v2.edit', $order))->assertOk()));
        $this->assertStringContainsString('data-fulfillment-choice aria-describedby="fulfillment-error"', $picker);
        $this->assertStringContainsString('data-invalid="true"', $picker);
        $this->assertSame(3, substr_count($picker, 'aria-invalid="true"'));
        $this->assertMatchesRegularExpression('/<p id="fulfillment-error" class="[^"]*" role="alert" data-fulfillment-error >[^<]+<\/p>/', $picker);
        $this->assertStringNotContainsString('data-fulfillment-error hidden', $picker);
    }

    public function test_staff_can_save_a_dalam_kota_order_whose_stored_pin_lies_outside_the_box(): void
    {
        // An order from before the manual rule: Dalam Kota with a customer pin in north Donggala (outside the box).
        $far = 'https://www.google.com/maps?q=-0.450000,119.800000';
        $order = $this->v2Order('local_delivery');
        $order->forceFill(['location_url' => $far])->saveQuietly();
        $order = $order->fresh();
        $this->actingAs($this->staff);

        // Data penerima: the stored pin is kept as it is; another note saves.
        $this->patch(route('admin.orders.v2.details', $order), ['revision' => $order->revision, 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'fulfillment' => 'local_delivery', 'address' => $order->address, 'packaging' => $order->packaging,
            'location_url' => $far, 'customer_note' => 'Catatan staf baru'])->assertSessionHasNoErrors();
        $this->assertSame([$far, 'Catatan staf baru'], [$order->fresh()->location_url, $order->fresh()->customer_note]);

        // A new point outside the box is still refused for Dalam Kota.
        $this->patch(route('admin.orders.v2.details', $order), ['revision' => $order->fresh()->revision, 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'fulfillment' => 'local_delivery', 'address' => $order->address, 'packaging' => $order->packaging,
            'location_url' => 'https://www.google.com/maps?q=-0.300000,119.800000'])->assertSessionHasErrors(['location_url' => 'Koordinat harus di Palu dan sekitarnya.']);

        // Ubah pesanan keeps the same stored pin too.
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision, 'fulfillment' => 'local_delivery',
            'address' => 'Jl. Sintetis Donggala No. 2', 'location_url' => $far,
            'items' => $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all()])->assertSessionHasNoErrors();
        $this->assertSame($far, $order->fresh()->location_url);
    }

    public function test_the_pembayaran_step_no_longer_links_the_checkout_pin_to_maps(): void
    {
        $order = $this->v2Order('local_delivery');
        $order->forceFill(['lifecycle' => 'active', 'source' => 'website', 'shipping_fee' => '17000.00', 'shipping_payer' => 'added_to_transfer', 'location_url' => self::PETOBO,
            'shipping_quote' => ['kind' => 'instant', 'provider' => 'gosend', 'label' => 'GoSend', 'service' => 'instant', 'eta' => 'Tiba 1–2 jam',
                'price' => 20000, 'charged' => 17000, 'discount' => 3000, 'percent' => 15, 'destination' => ['latitude' => -0.9385, 'longitude' => 119.9055, 'distance_km' => 6.8]],
        ])->saveQuietly();

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('data-ongkir-quote', false)->assertSee('Harga kurir Rp 20.000')
            ->assertDontSee('Buka titik antar di Maps')->assertDontSee('href="https://www.google.com/maps?q=-0.9385,119.9055"', false);
    }
}
