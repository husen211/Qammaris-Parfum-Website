<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\Wilayah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * ORD-33 (Owner 2026-12-08): staff name a luar kota destination with "Daerah pengiriman", the checkout's kelurahan
 * search; J&T is priced to that kelurahan's Biteship area. The server reads the postcode from its own list, never
 * from the browser, and an order or saved address from before keeps its postcode until its address changes.
 */
class StaffDeliveryAreaTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private const LERE = '72.71.02.1009';

    private const BIMA = '52.06.10.2005';

    private const PIN = 'https://www.google.com/maps?q=-0.889500,119.870200';

    private const RATES = 'api.biteship.com/v1/rates/couriers';

    private const AREAS = 'api.biteship.com/v1/maps/areas*';

    private User $staff;

    private string $fixture;

    /** @var list<array<string, mixed>> what was sent to Biteship's rates */
    private array $rates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.shipping_quotes.enabled' => true, 'services.google_maps.browser_key' => null,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com']);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $rows = [
            [self::LERE, 'Lere', 'Palu Barat', 'Palu', 'Sulawesi Tengah', '94221'],
            [self::BIMA, 'Lere', 'Parado', 'Kab. Bima', 'Nusa Tenggara Barat', '84170'],
            ['52.06.10.2006', 'Kuta', 'Parado', 'Kab. Bima', 'Nusa Tenggara Barat', '84170'],
        ];
        $this->fixture = tempnam(sys_get_temp_dir(), 'wilayah').'.tsv.gz';
        file_put_contents($this->fixture, gzencode(implode("\n", array_map(fn ($row) => implode("\t", $row), $rows))."\n"));
        Wilayah::import($this->fixture);
        Http::fake([
            self::AREAS => Http::response(['success' => true, 'areas' => [['id' => 'IDPARADO84170', 'name' => 'Parado, Bima, Nusa Tenggara Barat. 84170']]]),
            self::RATES => function (HttpRequest $request) {
                $this->rates[] = $request->data();

                return Http::response(['success' => true, 'pricing' => [['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 40000, 'shipment_duration_range' => '2 - 3', 'shipment_duration_unit' => 'days']]]);
            },
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->fixture);
        parent::tearDown();
    }

    private function html($response): string
    {
        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    public function test_the_staff_search_answers_kelurahan_rows_and_says_which_are_around_the_store(): void
    {
        $this->getJson(route('admin.orders.areas', ['q' => 'lere']))->assertUnauthorized();
        $this->actingAs($this->staff);

        $rows = $this->getJson(route('admin.orders.areas', ['q' => 'lere']))->assertOk()->json('areas');
        $this->assertSame([
            ['kode' => self::LERE, 'label' => 'Lere, Palu Barat, Palu, Sulawesi Tengah, 94221', 'kecamatan' => 'Palu Barat', 'near_store' => true],
            ['kode' => self::BIMA, 'label' => 'Lere, Parado, Kab. Bima, Nusa Tenggara Barat, 84170', 'kecamatan' => 'Parado', 'near_store' => false],
        ], $rows);
        $this->getJson(route('admin.orders.areas', ['q' => 'le']))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_buat_pesanan_luar_kota_needs_a_kelurahan_and_takes_its_postcode_from_the_list(): void
    {
        $this->v2Order(null);
        $payload = ['items' => [['variant_id' => array_key_first($this->orderLines), 'quantity' => 1]], 'fill_customer' => '1', 'customer_name' => 'E2E Uji Daerah',
            'customer_phone' => '080000000331', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 3', 'packaging' => 'paperbag'];
        $this->actingAs($this->staff);

        // The form shows the field, never a postcode input.
        $page = $this->html($this->get(route('admin.orders.create'))->assertOk());
        $this->assertStringContainsString('Daerah pengiriman', $page);
        $this->assertStringContainsString('Ketik untuk cari daerah pengiriman', $page);
        $this->assertStringContainsString('data-areas-url="'.route('admin.orders.areas').'"', $page);
        $this->assertStringNotContainsString('name="postcode"', $page);

        $this->post(route('admin.orders.store'), $payload + ['postcode' => '84170'])->assertSessionHasErrors(['wilayah_kode' => 'Pilih daerah pengiriman.']);
        $this->post(route('admin.orders.store'), $payload + ['wilayah_kode' => '99.99.99.9999'])->assertSessionHasErrors(['wilayah_kode' => 'Pilih daerah pengiriman dari daftar.']);
        // A postcode posted by the browser is not kept: the kelurahan's own one is.
        $this->post(route('admin.orders.store'), $payload + ['wilayah_kode' => self::BIMA, 'postcode' => '11111'])->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::query()->where('customer_name', 'E2E Uji Daerah')->sole();
        $this->assertSame([self::BIMA, 'Lere', 'Parado', '84170'], [$order->wilayah_kode, $order->subdistrict, $order->district, $order->postcode]);

        // Dalam Kota and Ambil di toko never ask for it, and a posted one is not kept.
        $this->post(route('admin.orders.store'), ['customer_name' => 'E2E Uji Ambil', 'fulfillment' => 'pickup', 'wilayah_kode' => self::BIMA] + $payload)->assertSessionHasNoErrors();
        $this->assertNull(OnlineOrder::query()->where('customer_name', 'E2E Uji Ambil')->sole()->wilayah_kode);
    }

    public function test_staff_price_j_and_t_to_the_kelurahan_area_and_an_older_order_to_its_postcode(): void
    {
        $order = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Bima No. 1', 'wilayah_kode' => self::BIMA]);
        $this->assertSame(['84170', 'Parado'], [$order->postcode, $order->district]);
        $this->actingAs($this->staff);
        $this->get(route('admin.orders.show', $order))->assertSee('Harga J&amp;T ke Lere, Parado.', false);

        $this->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision, '_section' => 'pembayaran'])
            ->assertSessionHas('order_notice.message', 'Pilih ongkir di bawah.');
        $this->assertSame('IDPARADO84170', $this->rates[0]['destination_area_id'] ?? null);
        $this->assertArrayNotHasKey('destination_postal_code', $this->rates[0]);
        Http::assertSent(fn (HttpRequest $request) => str_contains(urldecode($request->url()), 'input=parado bima'));
        $option = session('staff_shipping_quotes.options.0.id');
        $this->post(route('admin.orders.v2.shipping.quote', $order), ['revision' => $order->fresh()->revision, 'option' => $option])
            ->assertSessionHas('order_notice.message', 'Ongkir disimpan dari harga Biteship.');
        $order->refresh();
        // The kelurahan stays the order's destination; Biteship's area is only where J&T is priced to.
        $this->assertSame(['Lere', 'Parado', '84170', 'IDPARADO84170'], [$order->subdistrict, $order->district, $order->postcode, $order->shipping_quote['destination']['area_id']]);

        // Another kelurahan in Data penerima drops that J&T price, to be chosen again.
        $this->patch(route('admin.orders.v2.details', $order), ['revision' => $order->revision, 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'fulfillment' => 'intercity', 'address' => $order->address, 'packaging' => $order->packaging,
            'wilayah_kode' => '52.06.10.2006'])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(['52.06.10.2006', 'Kuta', null, null], [$order->wilayah_kode, $order->subdistrict, $order->shipping_fee, $order->shipping_quote]);

        // An order from before ORD-33 (a postcode, no kelurahan) is priced to its postcode, as before.
        $older = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Makassar No. 1']);
        $this->post(route('admin.orders.v2.shipping.quotes', $older), ['revision' => $older->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('90111', $this->rates[array_key_last($this->rates)]['destination_postal_code'] ?? null);
    }

    public function test_data_penerima_keeps_an_older_destination_until_its_address_changes(): void
    {
        $order = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Makassar No. 1']);
        $this->actingAs($this->staff);
        $page = $this->html($this->get(route('admin.orders.show', $order))->assertOk());
        $this->assertStringContainsString('Kode pos tercatat: 90111.', $page);
        $this->assertStringContainsString('name="wilayah_kode" value="" data-area-kode data-near-store="false"', $page);
        $form = fn (array $changes = []) => $changes + ['revision' => $order->fresh()->revision, 'customer_name' => $order->customer_name, 'customer_phone' => $order->customer_phone,
            'fulfillment' => 'intercity', 'address' => $order->address, 'packaging' => $order->packaging];

        // Same address, another note: saved, postcode kept, nothing asked.
        $this->patch(route('admin.orders.v2.details', $order), $form(['customer_note' => 'Catatan baru', 'postcode' => '11111']))->assertSessionHasNoErrors();
        $this->assertSame(['90111', null, 'Catatan baru'], [$order->fresh()->postcode, $order->fresh()->wilayah_kode, $order->fresh()->customer_note]);
        // A new address asks for a kelurahan.
        $this->patch(route('admin.orders.v2.details', $order), $form(['address' => 'Jl. Sintetis Baru No. 9']))->assertSessionHasErrors(['wilayah_kode' => 'Pilih daerah pengiriman.']);
        $this->patch(route('admin.orders.v2.details', $order), $form(['address' => 'Jl. Sintetis Baru No. 9', 'wilayah_kode' => self::BIMA]))->assertSessionHasNoErrors();
        $this->assertSame([self::BIMA, '84170', 'Jl. Sintetis Baru No. 9'], [$order->fresh()->wilayah_kode, $order->fresh()->postcode, $order->fresh()->address]);
        // Now it has a kelurahan, it cannot be emptied while luar kota.
        $this->patch(route('admin.orders.v2.details', $order), $form(['address' => 'Jl. Sintetis Baru No. 9', 'wilayah_kode' => '']))->assertSessionHasErrors('wilayah_kode');

        // A place around the store offers Dalam Kota (the notice is the pin card's).
        $this->flushSession(); // not the refused form's old input
        $near = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Palu No. 1', 'wilayah_kode' => self::LERE]);
        $page = $this->html($this->get(route('admin.orders.show', $near))->assertOk());
        $this->assertStringContainsString('Lere, Palu Barat, Palu, Sulawesi Tengah, 94221', $page);
        $this->assertStringContainsString('data-near-store="true"', $page);
        $this->assertStringContainsString('data-coverage-notice hidden', $page);
    }

    public function test_ubah_pesanan_prices_and_saves_the_kelurahan_and_keeps_an_older_one(): void
    {
        $order = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Makassar No. 1']);
        $items = $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all();
        $this->actingAs($this->staff);
        $page = $this->html($this->get(route('admin.orders.v2.edit', $order))->assertOk());
        $this->assertStringContainsString('Daerah pengiriman', $page);
        $this->assertStringNotContainsString('data-postcode', $page);

        // "Hitung ongkir otomatis": to the picked kelurahan's area; a made-up one is refused; without one, the stored postcode.
        $this->postJson(route('admin.orders.v2.change.quotes', $order), ['items' => $items, 'mode' => 'jnt', 'wilayah_kode' => self::BIMA])
            ->assertOk()->assertJsonPath('options.0.label', 'J&T');
        $this->assertSame('IDPARADO84170', $this->rates[0]['destination_area_id'] ?? null);
        $this->postJson(route('admin.orders.v2.change.quotes', $order), ['items' => $items, 'mode' => 'jnt', 'wilayah_kode' => '99.99.99.9999'])->assertStatus(422);
        $this->postJson(route('admin.orders.v2.change.quotes', $order), ['items' => $items, 'mode' => 'jnt'])->assertOk();
        $this->assertSame('90111', $this->rates[1]['destination_postal_code'] ?? null);

        // Saved as it was (an older order): no kelurahan asked while the address stays.
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->revision, 'fulfillment' => 'intercity', 'address' => $order->address,
            'items' => $items, 'note' => 'Uji'])->assertSessionHasNoErrors();
        $this->assertSame(['90111', null], [$order->fresh()->postcode, $order->fresh()->wilayah_kode]);
        // A new address without a kelurahan is refused; with one, the postcode follows the list.
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision, 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 5',
            'items' => $items])->assertSessionHasErrors(['wilayah_kode' => 'Pilih daerah pengiriman.']);
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision, 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 5',
            'wilayah_kode' => self::BIMA, 'postcode' => '11111', 'items' => $items])->assertSessionHasNoErrors();
        $this->assertSame([self::BIMA, '84170', 'Parado'], [$order->fresh()->wilayah_kode, $order->fresh()->postcode, $order->fresh()->district]);
        // Ambil di toko drops it.
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision, 'fulfillment' => 'pickup', 'items' => $items])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$order->fresh()->wilayah_kode, $order->fresh()->postcode]);
    }

    public function test_dalam_kota_keeps_the_checkout_kelurahan_and_ambil_or_a_luar_kota_pick_clears_it(): void
    {
        // ORD-33 review: a checkout Dalam Kota order stores its kelurahan and postcode. Data penerima keeps both, so a staff
        // note still saves after handover (a cleared one would count as a changed address there).
        $checkout = $this->v2Order('local_delivery', ['address' => 'Jl. Sintetis Palu No. 1', 'location_url' => self::PIN]);
        $checkout->forceFill(['wilayah_kode' => self::LERE])->save();
        $checkout->forceFill(['handover_status' => 'handed_over'])->saveQuietly();
        $this->assertSame('94221', $checkout->fresh()->postcode);
        $this->actingAs($this->staff);
        $form = fn (OnlineOrder $order, array $changes = []) => $changes + ['revision' => $order->fresh()->revision, 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'fulfillment' => $order->fulfillment, 'address' => $order->address, 'packaging' => $order->packaging,
            'location_url' => $order->location_url];

        $this->patch(route('admin.orders.v2.details', $checkout), $form($checkout, ['staff_note' => 'Titip satpam', 'wilayah_kode' => '']))
            ->assertSessionHasNoErrors()->assertSessionHas('order_notice.type', 'success');
        $this->assertSame([self::LERE, '94221', 'Titip satpam', 'Lere', 'Palu Barat'],
            [$checkout->fresh()->wilayah_kode, $checkout->fresh()->postcode, $checkout->fresh()->staff_note, $checkout->fresh()->subdistrict, $checkout->fresh()->district]);

        // Ubah pesanan keeps it for Dalam Kota too; Ambil di toko clears it.
        $order = $this->v2Order('local_delivery', ['address' => 'Jl. Sintetis Palu No. 2', 'location_url' => self::PIN]);
        $order->forceFill(['wilayah_kode' => self::LERE])->save();
        $items = $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all();
        $this->post(route('admin.orders.v2.change', $order), ['revision' => $order->fresh()->revision, 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis Palu No. 3',
            'wilayah_kode' => self::BIMA, 'location_url' => $order->location_url, 'items' => $items, 'note' => 'Uji'])->assertSessionHasNoErrors();
        $this->assertSame([self::LERE, '94221', 'Jl. Sintetis Palu No. 3'], [$order->fresh()->wilayah_kode, $order->fresh()->postcode, $order->fresh()->address],
            'a posted kelurahan is not taken for Dalam Kota');
        $this->patch(route('admin.orders.v2.details', $order), $form($order->fresh(), ['fulfillment' => 'pickup', 'address' => '']))->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$order->fresh()->wilayah_kode, $order->fresh()->postcode]);

        // A kelurahan staff picked for luar kota does not stay when the order becomes Dalam Kota.
        $far = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Bima No. 7', 'wilayah_kode' => self::BIMA]);
        $this->assertSame(self::BIMA, $far->fresh()->wilayah_kode);
        $this->patch(route('admin.orders.v2.details', $far), $form($far->fresh(), ['fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis Palu No. 4',
            'location_url' => self::PIN]))->assertSessionHasNoErrors();
        $this->assertSame(['local_delivery', null, null], [$far->fresh()->fulfillment, $far->fresh()->wilayah_kode, $far->fresh()->postcode]);
        $far2 = $this->v2Order('intercity', ['address' => 'Jl. Sintetis Bima No. 8', 'wilayah_kode' => self::BIMA]);
        $items = $far2->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all();
        $this->post(route('admin.orders.v2.change', $far2), ['revision' => $far2->fresh()->revision, 'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis Palu No. 5',
            'location_url' => self::PIN, 'items' => $items])->assertSessionHasNoErrors();
        $this->assertSame(['local_delivery', null, null], [$far2->fresh()->fulfillment, $far2->fresh()->wilayah_kode, $far2->fresh()->postcode]);
    }

    public function test_a_saved_address_takes_a_kelurahan_and_brings_it_to_the_next_order(): void
    {
        $customer = Customer::create(['name' => 'E2E Rina Sintetis', 'phone' => '6281200003331', 'created_by' => $this->staff->id]);
        $older = $customer->addresses()->forceCreate(['label' => 'Rumah', 'type' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 7', 'postcode' => '84170',
            'confirmed_by' => $this->staff->id, 'last_used_at' => now()]);
        $this->actingAs($this->staff);
        $url = route('admin.customers.addresses.update', [$customer, $older]);
        $page = $this->html($this->get(route('admin.customers.show', $customer))->assertOk());
        $this->assertStringContainsString('Kode pos tercatat: 84170.', $page);
        $this->assertStringNotContainsString('name="postcode"', $page);

        // Same text: kept as it is. New text: a kelurahan is asked, then its postcode is written.
        $this->patch($url, ['label' => 'Rumah Ibu', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 7'])->assertSessionHasNoErrors();
        $this->assertSame(['Rumah Ibu', '84170', null], [$older->fresh()->label, $older->fresh()->postcode, $older->fresh()->wilayah_kode]);
        $this->patch($url, ['label' => 'Rumah Ibu', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 8'])->assertSessionHasErrorsIn('address', ['wilayah_kode' => 'Pilih daerah pengiriman.']);
        $this->patch($url, ['label' => 'Rumah Ibu', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 8', 'wilayah_kode' => '52.06.10.2006'])->assertSessionHasNoErrors();
        $this->assertSame(['52.06.10.2006', '84170'], [$older->fresh()->wilayah_kode, $older->fresh()->postcode]);

        // Buat pesanan: the customer search brings the kelurahan; choosing the address fills the order with it.
        $found = $this->getJson(route('admin.orders.customer-search', ['q' => 'Rina']))->assertOk()->json('items.0.addresses.0.area');
        $this->assertSame(['kode' => '52.06.10.2006', 'label' => 'Kuta, Parado, Kab. Bima, Nusa Tenggara Barat, 84170', 'near_store' => false], $found);
        $this->v2Order(null);
        $this->post(route('admin.orders.store'), ['items' => [['variant_id' => array_key_first($this->orderLines), 'quantity' => 1]], 'fill_customer' => '1',
            'customer_name' => 'E2E Rina Sintetis', 'customer_phone' => '081200003331', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis Bima No. 8',
            'packaging' => 'paperbag', 'customer_id' => $customer->id, 'customer_address_id' => $older->id])->assertSessionHasNoErrors()->assertRedirect();
        $made = OnlineOrder::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(['52.06.10.2006', 'Kuta', '84170'], [$made->wilayah_kode, $made->subdistrict, $made->postcode]);
    }
}
