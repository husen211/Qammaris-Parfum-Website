<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderCustomers;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\DeliveryPin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * Card #209 (QAM-0073, 2026-12-06): a delivery pin left on the store sent a Biteship courier to the store itself.
 * A pin on the store is refused wherever a pin is entered and again before a courier is priced or booked; the admin
 * forms need a readable pin for Pengiriman Dalam Kota.
 */
class DeliveryPinGuardTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    /** The store's own coordinates (the saved pin of QAM-0073 was 2–3 m from here). */
    private const STORE = 'https://www.google.com/maps?q=-0.898113,119.859484';

    /** Petobo, Palu Selatan: where that parcel should have gone. */
    private const PETOBO = 'https://www.google.com/maps?q=-0.938500,119.905500';

    private User $staff;

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'orders.v2_enabled' => true, 'orders.simple_ux' => true, 'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com',
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        // Nothing here may reach Biteship or Google unless a test says so.
        Http::fake(function (Request $request) {
            $this->sent[] = $request;

            return Http::response(['success' => false], 500);
        });
    }

    public function test_the_store_radius_comes_from_config_and_decides_what_counts_as_a_pin_on_the_store(): void
    {
        $this->assertSame(100, config('orders.shipping_quotes.store_pin_radius_metres'));
        $this->assertTrue(DeliveryPin::atStore(['latitude' => -0.8981125, 'longitude' => 119.8594844]));
        // About 90 m north of the store, then about 130 m.
        $this->assertTrue(DeliveryPin::atStore(['latitude' => -0.8973, 'longitude' => 119.8594844]));
        $this->assertFalse(DeliveryPin::atStore(['latitude' => -0.8969, 'longitude' => 119.8594844]));
        $this->assertFalse(DeliveryPin::atStore(null));
        config(['orders.shipping_quotes.store_pin_radius_metres' => 300]);
        $this->assertTrue(DeliveryPin::atStore(['latitude' => -0.8969, 'longitude' => 119.8594844]));

        $this->assertSame('±6,8 km dari toko · sekitar Palu Selatan', DeliveryPin::summary(['latitude' => -0.9385, 'longitude' => 119.9055]));
    }

    public function test_staff_cannot_create_a_dalam_kota_order_without_a_readable_pin_away_from_the_store(): void
    {
        $this->actingAs($this->staff);
        $create = fn (array $data) => $this->post(route('admin.orders.store'), $this->newOrder($data));

        // No pin, a pin on the store, a Sharelok Google does not answer: each stops with its own next step.
        $create([])->assertSessionHasErrors(['location_url' => DeliveryPin::REQUIRED]);
        $create(['location_url' => self::STORE])->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $create(['location_url' => '-0.8981, 119.8595'])->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $create(['location_url' => 'https://maps.app.goo.gl/Unknown999'])->assertSessionHasErrors(['location_url' => DeliveryPin::UNREADABLE]);
        $this->assertSame(0, OnlineOrder::query()->where('customer_name', 'E2E Uji Titik')->count());

        // A readable pin in Palu is saved as coordinates.
        $create(['location_url' => self::PETOBO])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['latitude' => -0.9385, 'longitude' => 119.9055], OnlineOrder::query()->where('customer_name', 'E2E Uji Titik')->sole()->deliveryPin());

        // Ambil di toko, luar kota and "Customer isi via link" need no pin.
        $create(['customer_name' => 'E2E Uji Ambil', 'fulfillment' => 'pickup', 'address' => null])->assertSessionHasNoErrors();
        $create(['customer_name' => 'E2E Uji Luar', 'fulfillment' => 'intercity', 'address' => 'Jl. Sintetis No. 1, Makassar', 'postcode' => '90111'])->assertSessionHasNoErrors();
        $this->post(route('admin.orders.store'), ['items' => $this->newOrder([])['items'], 'fill_customer' => '0'])->assertSessionHasNoErrors();

        // Without courier prices and Biteship (the flag off) the form has no pin field, so none is asked.
        config(['orders.shipping_quotes.enabled' => false]);
        $create(['customer_name' => 'E2E Uji Tanpa Biteship'])->assertSessionHasNoErrors();
    }

    public function test_a_readable_sharelok_becomes_the_pin_and_an_unreadable_one_is_never_stored(): void
    {
        Http::swap(new Factory);
        Http::fake(fn (Request $request) => str_contains($request->url(), 'maps.app.goo.gl/Petobo123')
            ? Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Kos/@-0.9300,119.9000,17z/data=!3m1!4b1!4m6!3m5!8m2!3d-0.9385!4d119.9055'])
            : Http::response('', 404));
        $order = $this->v2Order('local_delivery', ['location_url' => self::PETOBO]);

        $this->saveDetails($order, ['location_url' => 'https://maps.app.goo.gl/Unknown999'])->assertSessionHasErrors(['location_url' => DeliveryPin::UNREADABLE]);
        // A Google place link without coordinates cannot send a courier either.
        $this->saveDetails($order, ['location_url' => 'https://www.google.com/maps/place/Petobo'])->assertSessionHasErrors(['location_url' => DeliveryPin::UNREADABLE]);
        $this->assertSame(self::PETOBO, $order->fresh()->location_url);

        $this->saveDetails($order, ['location_url' => 'https://maps.app.goo.gl/Petobo123'])->assertSessionHasNoErrors();
        $this->assertSame('https://www.google.com/maps?q=-0.938500,119.905500', $order->fresh()->location_url);
    }

    public function test_data_penerima_needs_the_pin_only_while_a_courier_can_still_be_sent(): void
    {
        $order = $this->v2Order('local_delivery');
        $this->saveDetails($order, [])->assertSessionHasErrors(['location_url' => DeliveryPin::REQUIRED]);
        $this->saveDetails($order, ['location_url' => self::STORE])->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $this->saveDetails($order, ['location_url' => self::PETOBO])->assertSessionHasNoErrors();
        // Changing to Ambil di toko or luar kota drops the requirement.
        $this->saveDetails($order, ['fulfillment' => 'pickup', 'address' => null, 'location_url' => null])->assertSessionHasNoErrors();

        // A courier already booked by hand, a parcel already handed over, a closed order: correcting other details
        // never fails on the pin, even when the stored one is empty, unreadable or on the store.
        $booked = $this->paidV2Order('local_delivery');
        $booked->forceFill(['courier_status' => 'requested', 'courier_provider' => 'maxim'])->saveQuietly();
        $this->assertFalse($booked->fresh()->pinStillMatters());
        $this->saveDetails($booked, ['customer_note' => 'Pagar hijau'])->assertSessionHasNoErrors();

        $handedOver = $this->paidV2Order('local_delivery');
        $handedOver->forceFill(['location_url' => 'https://maps.app.goo.gl/Lama123', 'preparation_status' => 'packed', 'handover_status' => 'handed_over', 'handed_to' => 'courier', 'handed_over_at' => now()])->saveQuietly();
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $this->saveDetails($handedOver, ['location_url' => 'https://maps.app.goo.gl/Lama123', 'staff_note' => 'Koreksi catatan'], $owner)->assertSessionHasNoErrors();
        $this->assertSame('Koreksi catatan', $handedOver->fresh()->staff_note);

        $closed = $this->v2Order('local_delivery');
        $closed->forceFill(['location_url' => self::STORE, 'lifecycle' => 'cancelled', 'closed_at' => now()])->saveQuietly();
        $this->saveDetails($closed, ['location_url' => self::STORE, 'staff_note' => 'Arsip'], $owner)->assertSessionHasNoErrors();
        // But a new pin on the store is refused even there.
        $this->saveDetails($handedOver, ['location_url' => self::STORE], $owner)->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
    }

    public function test_the_pin_is_optional_while_the_customer_books_the_courier_and_required_again_for_the_store(): void
    {
        // Owner 2026-12-06: the customer orders their own driver, so the store sends none and needs no pin.
        $order = $this->v2Order('local_delivery');
        $who = fn (string $responsibility) => $this->actingAs($this->staff)->post(route('admin.orders.v2.courier-responsibility', $order), ['revision' => $order->fresh()->revision, 'responsibility' => $responsibility]);
        $change = fn (array $data) => $this->actingAs($this->staff)->post(route('admin.orders.v2.change', $order), $data + [
            'revision' => $order->fresh()->revision, 'fulfillment' => 'local_delivery', 'address' => 'Jl. Dewi Sartika, Petobo',
            'items' => $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all(),
        ]);
        $who('customer')->assertSessionHas('order_notice.type', 'success');
        $this->assertTrue($order->fresh()->customerBooksCourier());
        $this->assertFalse($order->fresh()->staffFormNeedsPin());

        // Data penerima and Ubah pesanan save without a pin, and a Sharelok Google did not answer is kept as pasted.
        $this->saveDetails($order, ['customer_note' => 'Pagar hijau'])->assertSessionHasNoErrors();
        $this->assertSame([null, 'Pagar hijau'], [$order->fresh()->location_url, $order->fresh()->customer_note]);
        $change(['note' => 'Tanpa titik'])->assertSessionHasNoErrors();
        $this->saveDetails($order, ['location_url' => 'https://maps.app.goo.gl/Unknown999'])->assertSessionHasNoErrors();
        $this->assertSame('https://maps.app.goo.gl/Unknown999', $order->fresh()->location_url);
        // A pin that is given is checked as always: not on the store, not outside Palu, not plain words.
        $this->saveDetails($order, ['location_url' => self::STORE])->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $change(['location_url' => self::STORE])->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $this->saveDetails($order, ['location_url' => '-5.1400, 119.4200'])->assertSessionHasErrors(['location_url' => 'Koordinat harus di Palu dan sekitarnya.']);
        $this->saveDetails($order, ['location_url' => 'rumah dekat masjid'])->assertSessionHasErrors('location_url');
        $this->saveDetails($order, ['location_url' => null])->assertSessionHasNoErrors();
        $this->assertNull($order->fresh()->location_url);

        // The field says so instead of "wajib": on Data penerima and on Ubah pesanan (the visible label and status
        // line; the same words always sit in the field's text list for the script).
        foreach ([route('admin.orders.show', $order), route('admin.orders.v2.edit', $order)] as $page) {
            $this->get($page)->assertOk()->assertSee('data-pin-mark>(opsional, kurir dipesan customer)<', false)->assertSee('>Customer memesan kurir sendiri, jadi titik antar tidak wajib.', false)
                ->assertSee('data-pin-state="empty"', false)->assertSee('data-pin-strict="0"', false)->assertSee('data-pin-customer-courier="1"', false)
                ->assertDontSee('data-pin-state="needed"', false)->assertDontSee('data-biteship-needs-pin', false);
        }

        // Back to "Toko": the pin is required again, the Pengiriman section says what is missing, and nothing is booked.
        $who('store')->assertSessionHas('order_notice.type', 'success');
        $this->assertTrue($order->fresh()->staffFormNeedsPin());
        $this->get(route('admin.orders.show', $order))->assertSee('data-pin-state="needed"', false)->assertSee('data-pin-mark>(wajib untuk Pengiriman Dalam Kota)<', false)
            ->assertSee('data-pin-customer-courier="0"', false)->assertSee('data-biteship-checklist', false)->assertSee('Titik antar belum')
            ->assertDontSee('data-biteship-book', false)->assertDontSee('data-pin-mark>(opsional', false)->assertDontSee('>Customer memesan kurir sendiri, jadi titik antar tidak wajib.', false);
        $this->saveDetails($order, ['customer_note' => 'Pagar biru'])->assertSessionHasErrors(['location_url' => DeliveryPin::REQUIRED]);
        $change([])->assertSessionHasErrors(['location_url' => DeliveryPin::REQUIRED]);
        $this->saveDetails($order, ['location_url' => 'https://maps.app.goo.gl/Unknown999'])->assertSessionHasErrors(['location_url' => DeliveryPin::UNREADABLE]);
        $this->assertFalse($order->fresh()->biteshipBookable());
        $this->saveDetails($order, ['location_url' => self::PETOBO])->assertSessionHasNoErrors();
        $this->assertSame(self::PETOBO, $order->fresh()->location_url);
        $this->get(route('admin.orders.show', $order))->assertSee('data-pin-state="ok"', false)->assertDontSee('Titik antar belum');
    }

    public function test_a_paid_packed_order_switched_back_to_the_store_cannot_book_biteship_without_a_pin(): void
    {
        $order = $this->paidV2Order('local_delivery');
        $who = fn (string $responsibility) => $this->actingAs($this->staff)->post(route('admin.orders.v2.courier-responsibility', $order), ['revision' => $order->fresh()->revision, 'responsibility' => $responsibility]);
        $who('customer')->assertSessionHas('order_notice.type', 'success');
        $this->saveDetails($order, ['staff_note' => 'Customer pesan Maxim sendiri'])->assertSessionHasNoErrors();
        $this->post(route('admin.orders.v2.pack', $order), ['revision' => $order->fresh()->revision,
            'packed' => $order->items->mapWithKeys(fn ($item) => [$item->line_id => $item->quantity])->all()])->assertSessionHas('order_notice.type', 'success');
        // Ready to hand to the customer's driver: no pin asked anywhere.
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-biteship-needs-pin', false)->assertDontSee('data-biteship-book', false);

        $who('store')->assertSessionHas('order_notice.type', 'success');
        $this->assertNull($order->fresh()->deliveryPin());
        $this->assertFalse($order->fresh()->biteshipBookable());
        // The moment the store has to send a driver, Pengiriman says what is missing and where to fix it.
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-needs-pin', false)->assertSee('Belum ada titik antar')
            ->assertSee('jadi kurir belum bisa dipesan lewat Biteship')->assertDontSee('data-biteship-book', false);
        $this->actingAs($this->staff)->post(route('admin.orders.v2.biteship.book', $order), ['revision' => $order->fresh()->revision, 'courier' => 'grab'])->assertSessionHas('order_notice.type', 'error');
        $this->assertNull($order->fresh()->courier_booking);
        $this->assertSame([], $this->sent, 'nothing went to Biteship');
    }

    public function test_ubah_pesanan_needs_a_readable_pin_for_dalam_kota(): void
    {
        $order = $this->v2Order('pickup');
        $change = fn (array $data) => $this->actingAs($this->staff)->post(route('admin.orders.v2.change', $order), $data + [
            'revision' => $order->fresh()->revision, 'fulfillment' => 'local_delivery', 'address' => 'Jl. Dewi Sartika, Petobo',
            'items' => $order->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all(),
        ]);

        $change([])->assertSessionHasErrors(['location_url' => DeliveryPin::REQUIRED]);
        $change(['location_url' => self::STORE])->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $change(['location_url' => 'https://maps.app.goo.gl/Unknown999'])->assertSessionHasErrors(['location_url' => DeliveryPin::UNREADABLE]);
        $this->assertSame('pickup', $order->fresh()->fulfillment);

        $change(['location_url' => '-0.9385, 119.9055'])->assertSessionHasNoErrors();
        $this->assertSame(['local_delivery', self::PETOBO], [$order->fresh()->fulfillment, $order->fresh()->location_url]);
        // Ambil di toko again: no pin asked.
        $change(['fulfillment' => 'pickup'])->assertSessionHasNoErrors();
    }

    public function test_the_customer_cannot_set_a_pin_on_the_store_from_the_order_link(): void
    {
        // ORD-20: the pin section of an order staff filled.
        $order = $this->paidV2Order('local_delivery');
        $token = $order->customer_token_encrypted;
        $this->post(route('orders.customer.pin', $token), ['latitude' => -0.898113, 'longitude' => 119.859484])->assertSessionHas('error', DeliveryPin::AT_STORE_CUSTOMER);
        $this->assertNull($order->fresh()->location_url);
        $this->post(route('orders.customer.pin', $token), ['latitude' => -0.9385, 'longitude' => 119.9055])->assertSessionHas('success');
        $this->assertSame(self::PETOBO, $order->fresh()->location_url);

        // ORD-23: the pin inside the order form (ongkir set by staff, so the link asks "Cara menerima" and the pin).
        $new = $this->v2Order(null);
        $new->forceFill(['shipping_fee' => '15000.00', 'shipping_payer' => 'added_to_transfer'])->saveQuietly();
        $form = ['customer_name' => 'E2E Uji Link', 'customer_phone' => '080000000209', 'fulfillment' => 'local_delivery', 'address' => 'Patokan sintetis',
            'packaging' => 'paperbag', 'payment_preference' => 'qris', 'shipping_payment' => 'added_to_transfer'];
        $submit = fn (array $pin) => $this->post(route('orders.customer.submit', $new->customer_token_encrypted), $form + $pin);
        $submit(['pin_latitude' => -0.898113, 'pin_longitude' => 119.859484])->assertSessionHasErrors(['pin_latitude' => DeliveryPin::AT_STORE_CUSTOMER]);
        // Unchanged (ORD-23): the link's own form still requires the pin for Pengiriman Dalam Kota.
        $submit([])->assertSessionHasErrors(['pin_latitude' => 'Tentukan titik antar di peta.']);
        $submit(['pin_latitude' => -0.9385, 'pin_longitude' => 119.9055])->assertSessionHasNoErrors();
        $this->assertSame(self::PETOBO, $new->fresh()->location_url);
    }

    public function test_a_pin_on_the_store_is_never_priced_on_the_order_link_or_in_ubah_pesanan(): void
    {
        $order = $this->v2Order(null);
        $this->postJson(route('orders.customer.shipping', $order->customer_token_encrypted), ['mode' => 'instant', 'latitude' => -0.898113, 'longitude' => 119.859484])
            ->assertOk()->assertExactJson(['options' => [], 'reason' => 'store_pin']);

        $filled = $this->v2Order('local_delivery', ['location_url' => self::PETOBO]);
        $this->actingAs($this->staff)->postJson(route('admin.orders.v2.change.quotes', $filled), ['mode' => 'instant', 'latitude' => -0.898113, 'longitude' => 119.859484,
            'items' => $filled->items->map(fn ($item) => ['line_id' => $item->line_id, 'quantity' => $item->quantity])->all()])
            ->assertOk()->assertExactJson(['options' => [], 'reason' => 'store_pin']);
        $this->assertSame([], $this->sent, 'Biteship is not asked for a pin on the store');
    }

    public function test_an_old_order_that_already_holds_a_pin_on_the_store_cannot_be_priced_or_booked(): void
    {
        // Saved before the fix (QAM-0073): written address in Petobo, pin on the store, paid and packed.
        $order = $this->paidV2Order('local_delivery', ['address' => 'Jl. Dewi Sartika, Petobo, Palu Selatan']);
        $order->forceFill(['location_url' => self::STORE])->saveQuietly();
        $this->actingAs($this->staff)->post(route('admin.orders.v2.pack', $order), ['revision' => $order->fresh()->revision,
            'packed' => $order->items->mapWithKeys(fn ($item) => [$item->line_id => $item->quantity])->all()])->assertSessionHas('order_notice.type', 'success');
        $order = $order->fresh();
        $this->assertSame(['latitude' => -0.898113, 'longitude' => 119.859484], $order->deliveryPin());
        $this->assertTrue($order->pinAtStore());
        $this->assertFalse($order->biteshipBookable());

        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertDontSee('data-biteship-book', false)->assertSee('data-biteship-store-pin', false)->assertSee('Titik antar jatuh di lokasi toko');
        $this->post(route('admin.orders.v2.biteship.book', $order), ['revision' => $order->revision, 'courier' => 'grab'])
            ->assertSessionHas('order_notice.message', DeliveryPin::AT_STORE_STAFF);
        $this->assertNull($order->fresh()->courier_booking);

        $unpaid = $this->v2Order('local_delivery');
        $unpaid->forceFill(['location_url' => self::STORE])->saveQuietly();
        $this->post(route('admin.orders.v2.shipping.quotes', $unpaid), ['revision' => $unpaid->fresh()->revision])
            ->assertSessionHas('order_notice.message', DeliveryPin::AT_STORE_STAFF);
        $this->assertSame([], $this->sent, 'no price request and no booking reached Biteship');

        // Once staff move the pin, the booking is offered again.
        $this->saveDetails($order, ['address' => $order->address, 'location_url' => self::PETOBO])->assertSessionHasNoErrors();
        $this->assertTrue($order->fresh()->biteshipBookable());
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-book', false)->assertDontSee('data-biteship-store-pin', false);
    }

    public function test_a_pin_on_the_store_is_not_remembered_or_copied_from_a_saved_address(): void
    {
        $this->actingAs($this->staff);
        // The address QAM-0073 left behind: remembered at handover with the pin on the store.
        $customer = Customer::create(['name' => 'E2E Uji Langganan', 'phone' => '6280000000210']);
        $address = new CustomerAddress(['label' => 'Dalam kota · QAM-0073', 'type' => 'local', 'address' => 'Jl. Dewi Sartika, Petobo', 'location_url' => self::STORE]);
        $address->customer_id = $customer->id;
        $address->save();

        // Chosen in "Buat pesanan": the saved pin is checked like a pasted one.
        $payload = $this->newOrder(['customer_id' => $customer->id, 'customer_address_id' => $address->id, 'customer_name' => $customer->name]);
        $this->post(route('admin.orders.store'), $payload)->assertSessionHasErrors(['location_url' => DeliveryPin::AT_STORE_STAFF]);
        $this->post(route('admin.orders.store'), $payload + ['location_url' => self::PETOBO])->assertSessionHasNoErrors();
        $order = OnlineOrder::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(self::PETOBO, $order->location_url);

        // "Alamat tersimpan" on an order: the address is used, its pin on the store is not.
        $order->forceFill(['location_url' => null, 'address' => 'Lain'])->saveQuietly();
        $used = app(OnlineOrderCustomers::class)->useAddress($order->fresh(), $order->fresh()->revision, $this->staff, $address->id);
        $this->assertSame(['Jl. Dewi Sartika, Petobo', null], [$used->address, $used->location_url]);

        $this->assertSame(self::PETOBO, DeliveryPin::withoutStorePin(self::PETOBO));
        $this->assertNull(DeliveryPin::withoutStorePin(self::STORE));
        $this->assertSame('https://maps.app.goo.gl/Lama123', DeliveryPin::withoutStorePin('https://maps.app.goo.gl/Lama123'), 'an unread link is kept as it was');
    }

    public function test_staff_read_a_pasted_sharelok_at_once_and_only_the_point_comes_back(): void
    {
        Http::swap(new Factory);
        Http::fake(fn (Request $request) => str_contains($request->url(), 'maps.app.goo.gl/Petobo123')
            ? Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Kos/@-0.9300,119.9000,17z/data=!3m1!4b1!4m6!3m5!8m2!3d-0.9385!4d119.9055'])
            : Http::response('', 404));
        $read = fn (string $text) => $this->postJson(route('admin.orders.pin.read'), ['text' => $text]);

        $read('https://maps.app.goo.gl/Petobo123')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CUSTOMER])->fresh());
        $read('https://maps.app.goo.gl/Petobo123')->assertForbidden();

        $this->actingAs($this->staff);
        $read('https://maps.app.goo.gl/Petobo123')->assertOk()->assertExactJson(['readable' => true, 'point' => [-0.9385, 119.9055]]);
        $read('-0.9385, 119.9055')->assertExactJson(['readable' => true, 'point' => [-0.9385, 119.9055]]);
        // Not answered by Google, outside Palu, another site, plain text: only "not readable", never the page behind it.
        foreach (['https://maps.app.goo.gl/Unknown999', '-5.1400, 119.4200', 'https://evil.example/maps?q=-0.8951,119.8561', 'rumah dekat masjid'] as $text) {
            $read($text)->assertOk()->assertExactJson(['readable' => false]);
        }
        $read('')->assertStatus(422);
        $this->assertContains('throttle:30,1', Route::getRoutes()->getByName('admin.orders.pin.read')->gatherMiddleware());
    }

    public function test_a_guest_reads_a_pasted_sharelok_in_the_pin_map_and_nothing_else_is_accepted(): void
    {
        Http::swap(new Factory);
        $asked = [];
        Http::fake(function (Request $request) use (&$asked) {
            $asked[] = $request->url();

            return str_contains($request->url(), 'maps.app.goo.gl/Petobo123')
                ? Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Kos/@-0.9300,119.9000,17z/data=!3m1!4b1!4m6!3m5!8m2!3d-0.9385!4d119.9055'])
                : Http::response('', 404);
        });
        $read = fn (string $text) => $this->postJson(route('delivery-pin.read'), ['text' => $text]);

        // No sign-in: the checkout and the order link are public. Only the point comes back.
        $read('https://maps.app.goo.gl/Petobo123')->assertOk()->assertExactJson(['readable' => true, 'point' => [-0.9385, 119.9055]]);
        $read('https://maps.app.goo.gl/Petobo123?g_st=aw')->assertOk()->assertExactJson(['readable' => true, 'point' => [-0.9385, 119.9055]]);
        // A link Google does not answer: "not readable", never the page behind it.
        $read('https://maps.app.goo.gl/Unknown999')->assertOk()->assertExactJson(['readable' => false]);
        $this->assertCount(3, $asked);

        // Anything that is not a Sharelok short link is refused before a request leaves the server: another site, a
        // look-alike host, plain http, a full Google link or coordinates (the browser reads those itself), text.
        $this->travel(2)->minutes();
        foreach (['https://evil.example/maps?q=-0.8951,119.8561', 'https://maps.app.goo.gl.evil.example/Petobo123', 'http://maps.app.goo.gl/Petobo123',
            'https://maps.app.goo.gl/Petobo123 https://evil.example', 'https://www.google.com/maps?q=-0.9385,119.9055', '-0.9385, 119.9055', 'rumah dekat masjid', ''] as $text) {
            $read($text)->assertStatus(422)->assertJsonMissingPath('point');
        }
        $this->assertCount(3, $asked);

        // Ten tries a minute for one guest, refused ones included; the next one waits.
        $this->assertContains('throttle:pin-read', Route::getRoutes()->getByName('delivery-pin.read')->gatherMiddleware());
        $this->travel(2)->minutes();
        foreach (range(1, 10) as $try) {
            $read('https://maps.app.goo.gl/Unknown999')->assertOk();
        }
        $read('https://maps.app.goo.gl/Unknown999')->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $read('https://maps.app.goo.gl/Unknown999')->assertOk();
    }

    public function test_staff_paste_in_their_card_and_customers_search_in_the_dialog(): void
    {
        // Admin: the card has its own field and map; a pasted Sharelok is read by the signed-in endpoint.
        $this->actingAs($this->staff);
        $this->get(route('admin.orders.create'))->assertOk()->assertSee('data-pin-read-url="'.route('admin.orders.pin.read').'"', false)
            ->assertDontSee('place-search', false)->assertDontSee('photon.komoot.io', false)->assertDontSee('Cari jalan, gedung, atau tempat')
            // Owner 2026-12-06: while a Sharelok is read the map is covered (hidden until then) and the field's line can say "wait".
            ->assertSee('data-map-reading hidden aria-hidden="true"', false)->assertSee('Mencari titik dari link…')
            ->assertSee('Link Sharelok masih dibaca. Tunggu sampai titiknya terbaca, lalu simpan lagi.');

        // ORD-30 (Owner 2026-12-07): the customer's dialog has no paste field; it searches places on the Google map
        // (hidden until the Google map is up) and keeps locate, the info line, the distance line and "Pakai titik ini".
        auth()->logout();
        $order = $this->paidV2Order('local_delivery');
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()->assertSee('data-order-pin', false)
            ->assertDontSee('data-pin-paste-input', false)->assertDontSee('Tempel link Maps atau koordinat')->assertDontSee('pinReadUrl', false)
            ->assertDontSee('data-map-reading', false)->assertDontSee('photon.komoot.io', false)
            ->assertSee('data-map-search hidden', false)->assertSee('placeholder="Cari alamat atau nama tempat"', false)
            ->assertSee('role="combobox"', false)->assertSee('aria-controls="map-search-list"', false)
            ->assertSee('Pastikan titik sama dengan alamat pengirimanmu.')->assertSee('data-map-distance', false)
            ->assertSee('data-locate-me', false)->assertSee('Pakai titik ini');
    }

    /** Owner 2026-12-06: no kecamatan row in the dialog; ORD-30: no paste field or "Cari" button for customers either. */
    public function test_the_customer_pin_map_has_no_kecamatan_row_and_no_paste_button(): void
    {
        $page = $this->get(route('orders.customer.show', $this->paidV2Order('local_delivery')->customer_token_encrypted))->assertOk();

        $page->assertSee('data-map-dialog', false)->assertSee('Geser peta sampai pin tepat di titik antar.')
            ->assertDontSee('data-kecamatan-list', false)->assertDontSee('Lompat ke kecamatan')->assertDontSee('pilih kecamatan')
            // The kecamatan centres stay in the page's config: "sekitar Palu Selatan" is read from them.
            ->assertSee('"kecamatan":', false)->assertSee('data-use-pin', false)->assertDontSee('data-pin-paste-search', false);
    }

    /** Owner 2026-12-06: the admin's card is the field with "Cari" and the map under it; no second field, button or dialog. */
    public function test_the_admin_titik_antar_card_has_the_map_in_it_and_no_dialog(): void
    {
        $this->actingAs($this->staff);
        $filled = $this->v2Order('local_delivery', ['location_url' => self::PETOBO]);
        $pages = ['new-order-location-url' => $this->get(route('admin.orders.create'))->assertOk(), 'location_url' => $this->get(route('admin.orders.show', $filled))->assertOk(),
            'change-location-url' => $this->get(route('admin.orders.v2.edit', $filled))->assertOk()];

        foreach ($pages as $id => $page) {
            $html = $page->getContent();
            $page->assertSee('data-pin-card-map', false)->assertSee('Cek di Google Maps')
                ->assertDontSee('data-open-map', false)->assertDontSee('data-map-dialog', false)->assertDontSee('data-use-pin', false)->assertDontSee('data-locate-me', false)
                ->assertDontSee('Pasang titik di peta')->assertDontSee('Ubah titik di peta')->assertDontSee('data-pin-paste-input', false)
                // The store guard and the kecamatan centres still reach the card's script.
                ->assertSee('"storeRadius":100', false)->assertSee('"kecamatan":', false);
            // One visible field for the point: the form's own location_url, with "Cari" (not a submit) joined to it.
            $this->assertSame(1, preg_match_all('/<(?:input|textarea)[^>]*name="location_url"/', $html), $id);
            $this->assertSame(1, substr_count($html, 'data-pin-search'), $id);
            $this->assertMatchesRegularExpression('/<input id="'.$id.'" name="location_url" type="text"[^>]*aria-describedby="'.$id.'-status"/', $html);
            $this->assertMatchesRegularExpression('/<button type="button" data-pin-search aria-describedby="'.$id.'-status"[^>]*>Cari</', $html);
            $this->assertMatchesRegularExpression('/<p id="'.$id.'-status" data-pin-status role="status" aria-live="polite"/', $html);
            // One map per form, labelled for the keyboard.
            $this->assertSame(1, preg_match_all('/<div data-map class="qm-map[^"]*" role="application" aria-label="[^"]+"/', $html), $id);
            // The Google Maps check link opens the exact point in a new tab and has a decorative icon.
            $this->assertMatchesRegularExpression('/<a href="[^"]*" target="_blank" rel="noopener noreferrer" data-pin-maps[^>]*>\s*<svg[^>]*aria-hidden="true"[^>]*>.*?<\/svg>\s*Cek di Google Maps<\/a>/s', $html);
        }

        // With a pin the map is shown and the link is the exact point; the map hides while another way of receiving is chosen.
        $pages['location_url']->assertSee('href="https://www.google.com/maps?q=-0.938500,119.905500" target="_blank"', false);
        $this->assertMatchesRegularExpression('/<div data-pin-card-map\s*>/', $pages['location_url']->getContent());
        $this->assertMatchesRegularExpression('/<div data-pin-card-map\s+hidden\s*>/', $pages['new-order-location-url']->getContent());
        $pages['new-order-location-url']->assertSee('Tempel Sharelok, link Google Maps, atau koordinat dari customer.');
        $this->get(route('admin.orders.show', $this->v2Order('pickup')))->assertSee('data-pin-state="empty"', false);
        $this->assertMatchesRegularExpression('/<div data-pin-card-map\s+hidden\s*>/', $this->get(route('admin.orders.show', $this->v2Order('pickup')))->getContent());
        $this->get(route('admin.orders.show', $this->v2Order('local_delivery')))->assertSee('Belum ada titik antar. Tempel Sharelok dari customer, atau geser peta ke titik antar.');
    }

    public function test_the_admin_card_says_how_to_get_back_to_the_given_point_after_the_map_was_moved(): void
    {
        // Card #213: "Cari" brings a moved map back to the point staff gave; the card's script gets the words for it.
        $this->actingAs($this->staff);
        $filled = $this->v2Order('local_delivery', ['location_url' => self::PETOBO]);

        foreach ([route('admin.orders.create'), route('admin.orders.show', $filled), route('admin.orders.v2.edit', $filled)] as $url) {
            $this->get($url)->assertOk()->assertSee('"movedGiven":"Digeser dari titik yang ditempel; tekan Cari untuk kembali."', false)
                ->assertSee('"movedOpened":"Digeser dari titik tersimpan; tekan Cari untuk kembali."', false);
        }
        // Sent back by the server: the field holds what was sent, which is not the saved pin.
        $this->withSession(['_old_input' => ['location_url' => '-0.92, 119.88']])->get(route('admin.orders.show', $filled))->assertOk()
            ->assertSee('"movedOpened":"Digeser dari titik sebelumnya; tekan Cari untuk kembali."', false)->assertDontSee('Digeser dari titik tersimpan');
    }

    public function test_the_admin_forms_show_titik_antar_as_required_and_what_was_read(): void
    {
        $this->actingAs($this->staff);
        // Buat pesanan: one "Titik antar" field, no "(opsional)" Sharelok field beside it.
        $this->get(route('admin.orders.create'))->assertOk()->assertSee('data-pin-field', false)->assertSee('data-pin-strict="1"', false)
            ->assertSee(route('admin.orders.pin.read'), false)->assertDontSee('Sharelok / link Google Maps / koordinat');

        // Data penerima of a Dalam Kota order without a pin: required and marked as still missing.
        $empty = $this->v2Order('local_delivery');
        $this->get(route('admin.orders.show', $empty))->assertSee('data-pin-state="needed"', false)->assertSee('(wajib untuk Pengiriman Dalam Kota)')
            ->assertSee('Belum ada titik antar.');

        // With a pin: what was read, to compare with the written address, and the Google Maps check link.
        $filled = $this->v2Order('local_delivery', ['location_url' => self::PETOBO]);
        $this->get(route('admin.orders.show', $filled))->assertSee('data-pin-state="ok"', false)->assertSee('Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan')
            ->assertSee('Cek di Google Maps')->assertSee('https://www.google.com/maps?q=-0.938500,119.905500', false);
        $this->get(route('admin.orders.v2.edit', $filled))->assertSee('data-pin-state="ok"', false)->assertSee('Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan');

        // An older order with the pin on the store, or a Sharelok that was stored unread: said in the field itself.
        $filled->forceFill(['location_url' => self::STORE])->saveQuietly();
        $this->get(route('admin.orders.show', $filled))->assertSee('data-pin-state="error"', false)->assertSee(DeliveryPin::AT_STORE_STAFF);
        $filled->forceFill(['location_url' => 'https://maps.app.goo.gl/Lama123'])->saveQuietly();
        $this->get(route('admin.orders.show', $filled))->assertSee('data-pin-state="error"', false)->assertSee(DeliveryPin::UNREADABLE);

        // Ambil di toko: the field stays optional.
        $pickup = $this->v2Order('pickup');
        $this->get(route('admin.orders.show', $pickup))->assertSee('data-pin-state="empty"', false)->assertSee('Titik antar')->assertSee('(opsional)');

        // The card's map knows the store radius and speaks to staff.
        $this->get(route('admin.orders.show', $empty))->assertSee('"storeRadius":100', false)->assertSee(DeliveryPin::AT_STORE_STAFF, false);
    }

    public function test_the_booking_panel_shows_the_written_address_beside_the_pin(): void
    {
        $order = $this->paidV2Order('local_delivery', ['address' => 'Jl. Dewi Sartika, Petobo, Palu Selatan', 'location_url' => self::PETOBO]);
        $this->actingAs($this->staff)->post(route('admin.orders.v2.pack', $order), ['revision' => $order->fresh()->revision,
            'packed' => $order->items->mapWithKeys(fn ($item) => [$item->line_id => $item->quantity])->all()])->assertSessionHas('order_notice.type', 'success');

        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-book', false)->assertSeeInOrder([
            'data-biteship-destination', 'Alamat tertulis', 'Jl. Dewi Sartika, Petobo, Palu Selatan', 'Titik antar', '±6,8 km dari toko · sekitar Palu Selatan',
            'https://www.google.com/maps?q=-0.938500,119.905500', 'Cek di Google Maps', 'Driver menuju titik antar, bukan alamat tertulis.', 'Pesan kurir sekarang',
        ], false);
    }

    private function newOrder(array $data): array
    {
        $this->v2Order(null); // creates the catalog lines

        return array_filter($data + ['items' => [['variant_id' => array_key_first($this->orderLines), 'quantity' => 1]], 'fill_customer' => '1',
            'customer_name' => 'E2E Uji Titik', 'customer_phone' => '080000000209', 'fulfillment' => 'local_delivery',
            'address' => 'Jl. Dewi Sartika, Petobo', 'packaging' => 'paperbag'], fn ($value) => $value !== null);
    }

    private function saveDetails(OnlineOrder $order, array $data, ?User $by = null): TestResponse
    {
        $order = $order->fresh();

        return $this->actingAs($by ?? $this->staff)->patch(route('admin.orders.v2.details', $order), $data + [
            'revision' => $order->revision, 'customer_name' => $order->customer_name, 'customer_phone' => $order->customer_phone,
            'fulfillment' => $order->fulfillment, 'address' => $order->address, 'packaging' => $order->packaging, 'location_url' => $order->location_url,
        ]);
    }
}
