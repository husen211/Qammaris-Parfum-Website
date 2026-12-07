<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderFulfillment;
use App\Models\OnlineOrder;
use App\Models\StoreInfo;
use App\Models\User;
use App\Services\BiteshipClient;
use App\Support\DeliveryPin;
use App\Support\OrderActor;
use App\Support\Wilayah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** ORD-14: instant courier booked through Biteship from the admin order page; statuses follow Biteship. */
class BiteshipCourierBookingTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private const SECRET = 'whsec_0123456789abcdefghijklmnopqrstuv';

    private User $staff;

    /** @var array<string, list<array{0: int, 1: array}>> queued Biteship answers per "METHOD path" */
    private array $answers = [];

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'orders.simple_ux' => true, 'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.fake', 'services.biteship.base_url' => 'https://api.biteship.com',
            'services.biteship.webhook_secret' => self::SECRET,
        ]);
        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        Http::fake(function (Request $request) {
            $this->sent[] = $request;
            $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            [$status, $body] = array_shift($this->answers[$key]) ?? [500, ['success' => false]];

            return Http::response($body, $status);
        });
    }

    public function test_staff_book_the_customers_courier_and_every_later_status_comes_from_biteship(): void
    {
        StoreInfo::getSetting()->forceFill(['phone_number' => '082200001111'])->save();
        $order = $this->packed($this->instantOrder());
        $page = $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk();
        $page->assertSee('data-biteship-book', false)->assertSee('Pesan kurir sekarang')->assertSee('Customer memilih GoSend')
            ->assertSee('Pesan manual di aplikasi kurir')->assertSee('value="gojek" checked', false)
            // Owner 2026-11-11: no manual handover while staff have not chosen the manual path.
            ->assertDontSee('data-handover-form', false);

        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed'));
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame(['requested', 'gosend', 'bs_order_1', 'active', 1], [$order->courier_status, $order->courier_provider, $order->courier_reference, $order->courier_booking['state'], $order->courier_booking['attempt']]);
        $this->assertSame('courier_requested', $order->events()->reorder('id', 'desc')->value('kind'));

        $booking = $this->sent[0]->data();
        $this->assertSame(['gojek', 'instant', 'now', $order->code.'-1'], [$booking['courier_company'], $booking['courier_type'], $booking['delivery_type'], $booking['reference_id']]);
        $this->assertSame(['latitude' => -0.9012345, 'longitude' => 119.8701234], $booking['destination_coordinate']);
        $this->assertSame([800, 800], array_column($booking['items'], 'weight'));
        $this->assertSame('081234567890', $booking['destination_contact_phone']);
        $this->assertSame(['082200001111', 'Pesanan '.$order->code.'. Ada kendala? WhatsApp admin toko 082200001111.'], [$booking['origin_contact_phone'], $booking['origin_note']]);
        $this->assertSame('biteship_test.fake', $this->sent[0]->header('Authorization')[0]);

        // A second click books nothing.
        $this->bookCourier($order->fresh(), 'gojek')->assertSessionHas('order_notice.message', 'Kurir sudah dipesan. Batalkan dulu bila perlu memesan ulang.');
        $this->assertCount(1, $this->sent);
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-biteship-chat-driver', false)->assertDontSee('data-biteship-tell-customer', false);

        // Driver found: saved quietly (no new revision for staff working on the page), shown to staff and the customer.
        $revision = $order->revision;
        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('allocated', ['driver_name' => 'Budi Kurir', 'driver_phone' => '081200000000', 'driver_plate_number' => 'DN 1234 AB', 'link' => 'https://track.example.test/bs_order_1']));
        $this->webhook(['event' => 'order.status', 'order_id' => 'bs_order_1', 'status' => 'allocated'])->assertOk();
        $order->refresh();
        $this->assertSame([$revision, 'allocated', 'Budi Kurir'], [$order->revision, $order->courier_booking['status'], $order->courier_booking['driver_name']]);
        $this->get(route('admin.orders.show', $order))->assertSee('Driver ditemukan')->assertSee('Budi Kurir')->assertSee('DN 1234 AB')
            ->assertSee('data-biteship-track', false)->assertSee('Batalkan kurir')->assertDontSee('data-biteship-book', false)
            // The driver's pickup is the handover: no manual button, only the note.
            ->assertDontSee('data-handover-form', false)->assertSee('Saat driver mengambil paket, pesanan otomatis tercatat sudah diserahkan.')
            // Owner 2026-11-11: WhatsApp the driver (with the customer's number, note and pin) and tell the customer with the tracking link.
            ->assertSee('href="https://wa.me/6281200000000?text=', false)->assertSee(rawurlencode('No. HP/WA penerima: 081234567890'), false)
            ->assertSee(rawurlencode('Titik antar: https://www.google.com/maps?q=-0.9012345,119.8701234'), false)
            ->assertSee('href="tel:081200000000"', false)
            ->assertSee('href="https://wa.me/6281234567890?text=', false)->assertSee(rawurlencode('Lacak driver: https://track.example.test/bs_order_1'), false)
            ->assertSee(rawurlencode('sudah ditemukan dan sedang menuju toko'), false);
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk()
            ->assertSee('data-customer-courier="allocated"', false)->assertSee('Driver menuju toko untuk mengambil pesanan')->assertSee('Budi Kurir')
            ->assertSee('https://track.example.test/bs_order_1', false)->assertDontSee('081200000000')
            ->assertSee('Driver akan menghubungi nomor Anda, <span class="tabular-nums">081234567890</span>', false)
            // The checkout pin is the location: no Sharelok is asked again.
            ->assertDontSee('Kirim Sharelok')->assertDontSee('data-location-test-note', false);

        // Picked: the handover, with what the store paid from the Owner's Biteship balance (no reimbursement).
        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('picked', ['driver_name' => 'Budi Kurir']));
        $this->webhook(['order_id' => 'bs_order_1', 'status' => 'picked'])->assertOk();
        $order->refresh();
        $this->assertSame(['handed_over', 'courier'], [$order->handover_status, $order->handed_to]);
        $cost = $order->costs()->sole();
        $this->assertSame([[['source' => 'owner_fund', 'amount' => 21000]], 'not_applicable', 'Biteship'], [$cost->funding, $cost->reimbursement_status, $cost->reported_by_name]);
        $event = $order->events()->reorder('id', 'desc')->first();
        $this->assertSame(['handed_over', 'system', 'Biteship (otomatis)'], [$event->kind, $event->actor_type, $event->actorLabel()]);
        $this->assertStringContainsString('Diambil driver GoSend · ongkir kurir Rp21.000 · saldo Biteship (otomatis)', $event->note);
        $this->get(route('admin.orders.show', $order))->assertSee('saldo Biteship (Owner)')->assertSee('Paket diambil driver')->assertDontSee('Batalkan kurir')
            // Card #209: received comes from Biteship only; no "Tandai diterima customer" while its driver is on the order.
            ->assertDontSee('data-delivery-form', false)->assertSee('Saat paket sampai, pesanan otomatis tercatat diterima customer.');

        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('delivered'));
        $this->webhook(['order_id' => 'bs_order_1', 'status' => 'delivered'])->assertOk();
        $this->assertSame(['delivered', 'website'], [$order->fresh()->delivery_status, $order->fresh()->delivery_confirmed_by]);
        $this->assertSame(1, $order->costs()->count());
    }

    public function test_a_confirmed_order_with_a_driver_shows_the_driver_found_not_searching(): void
    {
        // Live 2026-11-12: Biteship kept "confirmed" while the driver was already on the way.
        $order = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed', ['driver_name' => 'Driver Uji', 'driver_phone' => '+6281200000001', 'link' => 'https://track.biteship.com/trk1']));
        $this->actingAs($this->staff);
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('allocated', $order->fresh()->courier_booking['status']);
        $this->get(route('admin.orders.show', $order))->assertSee('Driver ditemukan')->assertDontSee('Mencari driver');

        // Without a driver yet, "confirmed" still reads as searching.
        $this->assertSame('confirmed', $this->biteshipStatusOf($this->biteshipOrder('confirmed')));
    }

    public function test_pickup_and_receipt_of_a_biteship_courier_are_recorded_by_biteship_only(): void
    {
        // Card #209 (Owner 2026-12-06, after QAM-0073): the manual "Driver sudah ambil paket" let an order close while the
        // driver stood at the wrong address. With a Biteship driver, only Biteship's own status moves the order.
        $order = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', $this->biteshipOrder('allocated', ['driver_name' => 'Budi Kurir', 'link' => 'https://track.example.test/1']));
        $this->actingAs($this->staff);
        $this->bookCourier($order, 'gojek');
        $this->assertTrue($order->fresh()->biteshipTracksDelivery());
        $this->get(route('admin.orders.show', $order))->assertSee('Driver ditemukan')
            ->assertDontSee('data-biteship-manual-pickup', false)->assertDontSee('Driver sudah ambil paket')->assertDontSee('data-handover-form', false)
            ->assertSee('data-biteship-refresh', false)->assertSee('Batalkan kurir')->assertSee('Status belum berubah? Tekan Perbarui status.');

        // The server refuses the manual handover too (an old tab, a hand-made request).
        $this->post(route('admin.orders.v2.handover', $order), ['revision' => $order->fresh()->revision, 'handed_to' => 'courier'])
            ->assertSessionHas('order_notice.message', OnlineOrderFulfillment::BITESHIP_AUTOMATIC);
        $this->assertSame('pending', $order->fresh()->handover_status);

        // Biteship reports the pickup: handed over by itself. "Tandai diterima customer" is not offered and refused.
        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('picked', ['driver_name' => 'Budi Kurir']));
        $this->webhook(['event' => 'order.status', 'order_id' => 'bs_order_1', 'status' => 'picked'])->assertOk();
        $order->refresh();
        $this->assertSame(['handed_over', 'courier'], [$order->handover_status, $order->handed_to]);
        $this->assertNotSame('delivered', $order->delivery_status);
        $this->get(route('admin.orders.show', $order))->assertSee('Paket diambil driver')->assertDontSee('data-delivery-form', false)->assertDontSee('Tandai diterima customer')
            ->assertSee('data-biteship-refresh', false)->assertDontSee('Batalkan kurir');
        $this->post(route('admin.orders.v2.delivery', $order), ['revision' => $order->fresh()->revision])
            ->assertSessionHas('order_notice.message', OnlineOrderFulfillment::BITESHIP_AUTOMATIC);
        $this->assertNotSame('delivered', $order->fresh()->delivery_status);

        // The customer may still say the parcel arrived, and Biteship's "delivered" closes it by itself.
        $other = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', $this->biteshipOrder('allocated', ['id' => 'bs_order_2', 'driver_name' => 'Sari Kurir']));
        $this->bookCourier($other, 'gojek');
        $this->answer('GET /v1/orders/bs_order_2', $this->biteshipOrder('picked', ['id' => 'bs_order_2']));
        $this->webhook(['event' => 'order.status', 'order_id' => 'bs_order_2', 'status' => 'picked'])->assertOk();
        app(OnlineOrderFulfillment::class)->confirmDelivery($other->fresh(), $other->fresh()->revision, OrderActor::customer());
        $this->assertSame(['delivered', 'customer'], [$other->fresh()->delivery_status, $other->fresh()->delivery_confirmed_by]);

        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('delivered'));
        $this->webhook(['event' => 'order.status', 'order_id' => 'bs_order_1', 'status' => 'delivered'])->assertOk();
        $this->assertSame('delivered', $order->fresh()->delivery_status);
    }

    public function test_a_courier_booked_by_hand_keeps_its_manual_buttons_and_a_biteship_delivery_that_ended_frees_them(): void
    {
        // Booked by hand in the courier's own app (Maxim, or GoSend/Grab outside Biteship): nothing automatic exists.
        $order = $this->packed($this->instantOrder());
        $this->actingAs($this->staff);
        $this->post(route('admin.orders.v2.courier', $order), ['revision' => $order->fresh()->revision, 'provider' => 'maxim', 'status' => 'requested',
            'cost_amount' => '15000', 'cost_payer' => 'cashier'])->assertSessionHas('order_notice.type', 'success');
        $this->assertFalse($order->fresh()->biteshipTracksDelivery());
        $this->get(route('admin.orders.show', $order))->assertSee('data-handover-form', false)->assertSee('Sudah diserahkan ke kurir');
        $this->post(route('admin.orders.v2.handover', $order), ['revision' => $order->fresh()->revision, 'handed_to' => 'courier'])->assertSessionHas('order_notice.type', 'success');
        $this->get(route('admin.orders.show', $order))->assertSee('data-delivery-form', false)->assertSee('Tandai diterima customer');
        $this->post(route('admin.orders.v2.delivery', $order), ['revision' => $order->fresh()->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('delivered', $order->fresh()->delivery_status);

        // Biteship itself gave up after the pickup (returned): nothing automatic follows, so staff may close it by hand.
        $returned = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', $this->biteshipOrder('allocated', ['id' => 'bs_order_3', 'driver_name' => 'Budi Kurir']));
        $this->bookCourier($returned, 'gojek');
        foreach (['picked', 'returned'] as $status) {
            $this->answer('GET /v1/orders/bs_order_3', $this->biteshipOrder($status, ['id' => 'bs_order_3']));
            $this->webhook(['event' => 'order.status', 'order_id' => 'bs_order_3', 'status' => $status])->assertOk();
        }
        $this->assertFalse($returned->fresh()->biteshipTracksDelivery());
        $this->get(route('admin.orders.show', $returned))->assertSee('data-delivery-form', false);
        $this->post(route('admin.orders.v2.delivery', $returned), ['revision' => $returned->fresh()->revision])->assertSessionHas('order_notice.type', 'success');
    }

    public function test_biteships_english_refusals_read_in_indonesian_and_no_courier_is_a_refusal_not_unsure(): void
    {
        $order = $this->packed($this->instantOrder());
        $this->actingAs($this->staff);
        $this->answer('POST /v1/orders', ['success' => false, 'error' => 'Key has not been activated', 'code' => 40101001], 400);
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.message',
            'Kurir belum terpesan: Order API kunci Biteship belum aktif. Aktifkan di dashboard Biteship: Integrasi → Kunci API → Aktivasi Order API. (Biteship: Key has not been activated)');

        $this->answer('POST /v1/orders', ['success' => false, 'error' => 'No courier available for this route', 'code' => 40001010], 400);
        $this->bookCourier($order->fresh(), 'gojek')->assertSessionHas('order_notice.message',
            'Kurir belum terpesan: Kurir ini sedang tidak melayani titik atau jam ini. Coba kurir lain atau pesan manual. (Biteship: No courier available for this route)');
        $this->assertSame('failed', $order->fresh()->courier_booking['state']);
    }

    public function test_history_names_website_confirmation_and_claims(): void
    {
        $order = $this->instantOrder();
        foreach (['website_confirmed', 'claimed', 'claim_released'] as $kind) {
            $order->events()->create(['kind' => $kind, 'note' => 'x', 'stage' => $order->stage, 'actor_type' => 'user', 'actor_user_id' => $this->staff->id]);
        }
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))
            ->assertSee('mengonfirmasi pesanan website')->assertSee('mengambil tugas')->assertSee('melepas tugas')
            ->assertDontSee('website_confirmed');
    }

    private function biteshipStatusOf(array $answer): string
    {
        return (fn () => $this->normalise($answer))->call(app(BiteshipClient::class))['status'];
    }

    public function test_an_empty_info_toko_still_books_with_the_published_store_profile(): void
    {
        // Live 2026-11-12: Info Toko had no phone or address; Biteship refused "origin contact phone/address is filled".
        $store = StoreInfo::getSetting();
        $this->assertSame([null, null], [$store->getRawOriginal('phone_number'), $store->getRawOriginal('address')]);
        $order = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed'));
        $this->actingAs($this->staff);
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'success');
        $booking = $this->sent[0]->data();
        $this->assertSame(['085144924931', '085144924931'], [$booking['origin_contact_phone'], $booking['shipper_contact_phone']]);
        $this->assertSame('Jl. Sis Aljufri, Siranindi, Kec. Palu Barat, Kota Palu, Sulawesi Tengah 94221', $booking['origin_address']);
        $this->assertSame('Qammaris Perfumes', $booking['origin_contact_name']);
        $this->assertStringContainsString('WhatsApp admin toko 085144924931.', $booking['origin_note']);
    }

    public function test_a_booking_with_an_empty_required_field_stops_before_biteship_with_a_clear_reason(): void
    {
        $order = $this->packed($this->instantOrder());
        $order->forceFill(['address' => ''])->save();
        $this->actingAs($this->staff);
        $this->bookCourier($order->fresh(), 'gojek')
            ->assertSessionHas('order_notice.message', 'Kurir belum terpesan: Data untuk kurir belum lengkap: alamat penerima. Lengkapi dulu, lalu pesan lagi.');
        $this->assertSame([], $this->sent);
        $this->assertSame(['failed', 'unassigned'], [$order->fresh()->courier_booking['state'], $order->fresh()->courier_status]);
    }

    public function test_a_refused_booking_shows_biteships_reason_and_a_retry_is_a_new_attempt(): void
    {
        $order = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', ['success' => false, 'error' => 'Saldo Anda tidak mencukupi', 'code' => 40002001], 400);
        $this->actingAs($this->staff);
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.message', 'Kurir belum terpesan: Saldo Anda tidak mencukupi');
        $order->refresh();
        $this->assertSame(['failed', 'unassigned'], [$order->courier_booking['state'], $order->courier_status]);
        $this->assertSame('courier_booking_failed', $order->events()->reorder('id', 'desc')->value('kind'));
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-error', false)->assertSee('Saldo Anda tidak mencukupi');

        // Grab instead, after topping up: a new attempt with its own reference.
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed', ['company' => 'grab']));
        $this->bookCourier($order->fresh(), 'grab')->assertSessionHas('order_notice.type', 'success');
        $this->assertSame([$order->code.'-2', 'grab'], [end($this->sent)->data()['reference_id'], $order->fresh()->courier_provider]);
    }

    public function test_driver_not_found_frees_the_step_and_staff_can_cancel_a_driver_before_pickup(): void
    {
        $order = $this->packed($this->instantOrder());
        $this->actingAs($this->staff);
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed'));
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'success');

        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('courier_not_found'));
        $this->webhook(['order_id' => 'bs_order_1', 'status' => 'courierNotFound'])->assertOk();
        $order->refresh();
        $this->assertSame(['ended', 'unassigned', null, 'pending'], [$order->courier_booking['state'], $order->courier_status, $order->courier_reference, $order->handover_status]);
        $this->assertSame('courier_failed', $order->events()->reorder('id', 'desc')->value('kind'));
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-ended', false)->assertSee('Driver tidak ditemukan')->assertSee('Pesan kurir sekarang');

        $this->answer('POST /v1/orders', $this->biteshipOrder('allocated', ['id' => 'bs_order_2']));
        $this->bookCourier($order->fresh(), 'gojek')->assertSessionHas('order_notice.type', 'success');
        $this->answer('POST /v1/orders/bs_order_2/cancel', ['success' => true, 'id' => 'bs_order_2', 'status' => 'cancelled']);
        $this->post(route('admin.orders.v2.biteship.cancel', $order), ['reason' => 'Customer minta kirim besok'])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['reason' => 'Customer minta kirim besok', 'code' => 'others'], ['reason' => end($this->sent)->data()['cancellation_reason'], 'code' => end($this->sent)->data()['cancellation_reason_code']]);
        $order->refresh();
        $this->assertSame(['ended', 'unassigned'], [$order->courier_booking['state'], $order->courier_status]);
        $event = $order->events()->reorder('id', 'desc')->first();
        $this->assertSame(['courier_cancelled', 'admin'], [$event->kind, $event->actor_type]);
        $this->assertSame(0, $order->costs()->count());
    }

    public function test_a_booked_driver_blocks_cancelling_the_order_and_a_second_courier(): void
    {
        $order = $this->packed($this->instantOrder());
        $this->answer('POST /v1/orders', $this->biteshipOrder('allocated'));
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'success');

        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $this->actingAs($owner)->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->fresh()->revision, 'reason' => 'Customer batal pesan', 'refund_due' => '10000'])
            ->assertSessionHas('order_notice.message', 'Kurir Biteship masih dipesan. Batalkan kurir dulu di bagian Pengiriman, lalu batalkan pesanan.');
        $this->post(route('admin.orders.v2.courier', $order), ['revision' => $order->fresh()->revision, 'provider' => 'maxim', 'status' => 'requested',
            'cost_amount' => '15000', 'cost_payer' => 'cashier'])
            ->assertSessionHas('order_notice.message', 'Kurir sedang atau sudah dipesan lewat Biteship. Batalkan kurir Biteship dulu bila ingin memesan manual.');
        $this->assertSame(['active', 'gosend', 0], [$order->fresh()->lifecycle, $order->fresh()->courier_provider, $order->costs()->count()]);
    }

    public function test_an_unanswered_booking_is_unsure_and_booking_again_needs_the_dashboard_check(): void
    {
        $order = $this->packed($this->instantOrder());
        // No readable answer: Biteship may still have booked the driver.
        $this->answer('POST /v1/orders', ['message' => 'Gateway Timeout'], 504);
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'error');
        $this->assertSame(['unsure', 'unassigned'], [$order->fresh()->courier_booking['state'], $order->fresh()->courier_status]);
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-unsure', false)->assertSee($order->code.'-1')
            ->assertSee('Sudah saya cek, belum ada pesanan di Biteship');

        $this->bookCourier($order, 'gojek')->assertSessionHasErrors('checked_biteship');
        $this->assertCount(1, $this->sent);
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed'));
        $this->post(route('admin.orders.v2.biteship.book', $order), ['revision' => $order->fresh()->revision, 'courier' => 'gojek', 'checked_biteship' => '1'])
            ->assertSessionHas('order_notice.type', 'success');
        $this->assertSame([$order->code.'-2', 'active'], [end($this->sent)->data()['reference_id'], $order->fresh()->courier_booking['state']]);
    }

    public function test_pickup_after_the_booking_admin_was_removed_still_records_the_cost(): void
    {
        $order = $this->packed($this->instantOrder());
        $booker = User::factory()->create(['role' => User::ROLE_STAFF_ORDER])->fresh();
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed'));
        $this->actingAs($booker)->post(route('admin.orders.v2.biteship.book', $order), ['revision' => $order->fresh()->revision, 'courier' => 'gojek'])
            ->assertSessionHas('order_notice.type', 'success');
        $booker->delete();

        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('picked'));
        $this->webhook(['order_id' => 'bs_order_1'])->assertOk();
        $cost = $order->costs()->sole();
        $this->assertSame([null, 'Biteship', 'handed_over'], [$cost->recorded_by_user_id, $cost->reported_by_name, $order->fresh()->handover_status]);
    }

    public function test_biteship_is_offered_only_for_a_packed_instant_order_with_the_checkout_pin(): void
    {
        $this->actingAs($this->staff);
        // Not packed yet: the courier step is not open and the server refuses; once packed, the customer's Grab is preselected.
        $unpacked = $this->instantOrder('grab');
        $this->get(route('admin.orders.show', $unpacked))->assertDontSee('data-biteship-book', false);
        $this->bookCourier($unpacked, 'grab')->assertSessionHas('order_notice.message', 'Konfirmasi packing dulu sebelum menyerahkan pesanan.');
        $this->get(route('admin.orders.show', $this->packed($unpacked)))->assertSee('data-biteship-book', false)->assertSee('value="grab" checked', false);

        // An order made by staff without a pin yet: the manual booking and a hint to get the pin from the order link.
        $manual = $this->packed($this->paidV2Order('local_delivery'));
        $this->get(route('admin.orders.show', $manual))->assertDontSee('data-biteship-book', false)->assertSee('data-courier-booking', false)
            ->assertSee('data-biteship-needs-pin', false)
            ->assertDontSee('Pesan manual di aplikasi kurir')->assertSee('data-handover-form', false);
        $this->bookCourier($manual, 'gojek')->assertSessionHas('order_notice.type', 'error');

        // Booked by hand instead (the "Pesan manual" path): the handover button is back for that courier.
        $byHand = $this->packed($this->instantOrder());
        $this->post(route('admin.orders.v2.courier', $byHand), ['revision' => $byHand->fresh()->revision, 'provider' => 'gosend', 'status' => 'requested',
            'cost_amount' => '15000', 'cost_payer' => 'cashier'])->assertSessionHas('order_notice.type', 'success');
        $this->get(route('admin.orders.show', $byHand))->assertSee('data-handover-form', false)->assertDontSee('data-biteship-book', false);

        // Switched off: the manual form only, and nothing is sent to Biteship.
        config(['orders.shipping_quotes.enabled' => false]);
        $order = $this->packed($this->instantOrder());
        $this->get(route('admin.orders.show', $order))->assertDontSee('data-biteship-book', false)->assertSee('data-courier-booking', false);
        $this->bookCourier($order, 'gojek')->assertSessionHas('order_notice.type', 'error');
        $this->assertSame([], $this->sent);
    }

    public function test_an_admin_made_order_gets_its_pin_on_the_order_link_and_staff_book_the_courier(): void
    {
        $order = $this->packed($this->paidV2Order('local_delivery'));
        $token = $order->customer_token_encrypted;
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-needs-pin', false)->assertDontSee('data-biteship-book', false);

        // The customer places the pin on the order link; outside Palu it is refused.
        $this->get(route('orders.customer.show', $token))->assertOk()->assertSee('data-order-pin', false)->assertSee('Tentukan titik di peta');
        $this->post(route('orders.customer.pin', $token), ['latitude' => -5.14, 'longitude' => 119.42])->assertSessionHasErrors('latitude');
        $this->post(route('orders.customer.pin', $token), ['latitude' => -0.8951234, 'longitude' => 119.8561234])
            ->assertSessionHas('success', 'Titik antar tersimpan. Terima kasih.');
        $order->refresh();
        $this->assertSame('https://www.google.com/maps?q=-0.895123,119.856123', $order->location_url, 'staff group, App and Maps use the same link');
        $this->assertSame('Titik antar diisi customer', $order->events()->reorder('id', 'desc')->value('note'));
        $this->get(route('orders.customer.show', $token))->assertSee('Titik antar tersimpan')->assertSee('Ubah titik');

        // Staff now book through Biteship to that pin.
        $this->get(route('admin.orders.show', $order))->assertSee('data-biteship-book', false)->assertSee('Titik antar dari link pesanan')
            ->assertDontSee('data-biteship-needs-pin', false);
        $this->answer('POST /v1/orders', $this->biteshipOrder('confirmed'));
        $this->bookCourier($order, 'grab')->assertSessionHas('order_notice.type', 'success');
        $this->assertSame(['latitude' => -0.895123, 'longitude' => 119.856123], $this->sent[0]->data()['destination_coordinate']);

        // A courier is on the way: the pin is locked on the link.
        $this->get(route('orders.customer.show', $token))->assertDontSee('data-order-pin', false);
        $this->post(route('orders.customer.pin', $token), ['latitude' => -0.9, 'longitude' => 119.87])
            ->assertSessionHas('error', 'Titik antar tidak bisa diubah lagi. Hubungi kami lewat WhatsApp.');
        $this->assertSame('https://www.google.com/maps?q=-0.895123,119.856123', $order->fresh()->location_url);

        // A Google Maps link with coordinates saved by staff is a pin too; a short Sharelok link or a point outside Palu is not.
        $this->assertSame(['latitude' => -0.9, 'longitude' => 119.87], OnlineOrder::pinFromUrl('https://maps.google.com/?q=-0.9,119.87'));
        $this->assertNull(OnlineOrder::pinFromUrl('https://maps.app.goo.gl/AbCdEf'));
        $this->assertNull(OnlineOrder::pinFromUrl('https://www.google.com/maps?q=-5.14,119.42'));
        // A website instant order keeps its checkout pin: its ongkir was priced from it.
        $this->assertFalse($this->instantOrder()->customerCanSetPin());
    }

    public function test_the_webhook_needs_the_secret_and_only_acts_on_a_booked_order(): void
    {
        $this->post(route('integrations.biteship.webhook', 'wrong_secret_0123456789abcdefghijklmn'), ['order_id' => 'bs_order_1'])->assertNotFound();
        // Biteship's own URL check sends an empty body.
        $this->postJson(route('integrations.biteship.webhook', self::SECRET), [])->assertOk();
        $this->webhook(['order_id' => 'bs_unknown'])->assertOk();
        $this->assertSame([], $this->sent);

        config(['services.biteship.webhook_secret' => null]);
        $this->webhook(['order_id' => 'bs_order_1'])->assertNotFound();
    }

    public function test_an_early_webhook_during_a_booking_is_retried_not_dropped(): void
    {
        $order = $this->instantOrder();
        // Biteship has the order already, but its booking answer is not saved here yet.
        $order->forceFill(['courier_booking' => ['state' => 'booking', 'attempt' => 1, 'courier' => 'gojek', 'started_at' => now()->getTimestamp()]])->saveQuietly();
        $this->webhook(['order_id' => 'bs_order_1', 'status' => 'allocated'])->assertStatus(503);

        // A booking stuck for over two minutes no longer holds back unknown events.
        $this->travel(3)->minutes();
        $this->webhook(['order_id' => 'bs_order_1', 'status' => 'allocated'])->assertOk();
        $this->assertSame([], $this->sent);
    }

    public function test_events_for_orders_the_website_does_not_know_are_passed_on_to_the_app(): void
    {
        $forward = 'POST /api/integrations/biteship/webhook';
        $toApp = fn () => array_values(array_filter($this->sent, fn (Request $request) => str_starts_with($request->url(), 'https://api.qammarisapp.test/')));
        $event = ['event' => 'order.status', 'order_id' => 'bs_app_1', 'status' => 'allocated', 'courier_driver_phone' => '081200000000'];

        // Switched off (no URL and secret): nothing leaves the Website.
        $this->webhook($event)->assertOk();
        $this->assertSame([], $toApp());

        // ADR-060: the App's order is passed on as it came, with the shared secret in a header.
        config(['services.biteship.forward_url' => 'https://api.qammarisapp.test/api/integrations/biteship/webhook',
            'services.biteship.forward_secret' => str_repeat('f', 40)]);
        $this->answer($forward, ['ok' => true]);
        $this->webhook($event)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertCount(1, $toApp());
        $this->assertSame(json_encode($event), $toApp()[0]->body());
        $this->assertSame([str_repeat('f', 40)], $toApp()[0]->header('X-Qammaris-Biteship-Secret'));

        // Biteship's own URL check (empty body) and the Website's own orders are not passed on.
        $this->postJson(route('integrations.biteship.webhook', self::SECRET), [])->assertOk();
        $order = $this->instantOrder();
        $order->forceFill(['courier_reference' => 'bs_order_1', 'courier_status' => 'requested',
            'courier_booking' => ['state' => 'active', 'id' => 'bs_order_1', 'status' => 'confirmed', 'courier' => 'gojek', 'attempt' => 1]])->saveQuietly();
        $this->answer('GET /v1/orders/bs_order_1', $this->biteshipOrder('confirmed'));
        $this->webhook(['order_id' => 'bs_order_1', 'status' => 'confirmed'])->assertOk();
        $this->assertCount(1, $toApp());

        // The App down: Biteship still gets the Website's answer; the log names the status only (no body, no secret).
        Log::spy();
        $this->answer($forward, ['error' => 'down'], 500);
        $this->webhook($event)->assertOk();
        $this->assertCount(2, $toApp());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $message === 'biteship.forward_failed' && $context === ['status' => 500]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($message) => str_contains((string) $message, '0812'))]);

        // While a Website booking is in flight the 503 still asks Biteship to retry; the App gets the event anyway.
        $order->forceFill(['courier_reference' => null, 'courier_booking' => ['state' => 'booking', 'attempt' => 2, 'courier' => 'gojek', 'started_at' => now()->getTimestamp()]])->saveQuietly();
        $this->answer($forward, ['ok' => true]);
        $this->webhook($event)->assertStatus(503);
        $this->assertCount(3, $toApp());
    }

    public function test_a_whatsapp_order_link_asks_the_address_first_and_offers_couriers_with_their_price(): void
    {
        // ORD-26 (Owner 2026-11-16): a WhatsApp order made by staff, filled by the customer on the link like the checkout.
        // ORD-30: the same address block as the checkout (kelurahan search, written address, optional pin).
        $order = $this->v2Order(null);
        $token = $order->customer_token_encrypted;
        $this->get(route('orders.customer.show', $token))->assertOk()
            ->assertSeeInOrder(['Alamat pengiriman', 'Daerah pengiriman', 'Detail alamat', 'Pin alamat', 'Pilih pengiriman', 'Ambil di toko', 'Paperbag'])
            ->assertDontSee('Cara menerima pesanan')->assertDontSee('Metode pembayaran ongkir')
            ->assertSee(json_encode(route('orders.customer.shipping', $token)), false);

        // Prices for this order's lines, kept on the server for this order.
        $this->answer('POST /v1/rates/couriers', ['success' => true, 'pricing' => [
            ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 20500, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'hours'],
            ['courier_code' => 'grab', 'courier_service_code' => 'instant', 'price' => 18000, 'shipment_duration_range' => '1 - 3', 'shipment_duration_unit' => 'hours'],
        ]]);
        $options = collect($this->postJson(route('orders.customer.shipping', $token), ['mode' => 'instant', 'latitude' => -0.8951234, 'longitude' => 119.8561234])
            ->assertOk()->json('options'))->keyBy('provider');
        $this->assertSame([20500, 17000], [$options['gosend']['price'], $options['gosend']['charged']]);
        $this->assertSame([-0.8951234, 119.8561234], [$this->sent[0]['destination_latitude'], $this->sent[0]['destination_longitude']]);

        $form = ['customer_name' => 'E2E Uji Link', 'customer_phone' => '080000000101', 'customer_address' => 'Jl. Sintetis No. 1, patokan uji',
            'packaging' => 'paperbag', 'payment_preference' => 'qris', 'delivery_area_id' => ''];
        // A made-up option, or one for another delivery type, is refused and nothing changes.
        $this->post(route('orders.customer.submit', $token), $form + ['delivery' => 'local_delivery', 'shipping_option' => str_repeat('A', 20), 'pin_latitude' => '-0.8951234', 'pin_longitude' => '119.8561234'])
            ->assertSessionHasErrors('shipping_option');
        $this->post(route('orders.customer.submit', $token), $form + ['delivery' => 'intercity', 'shipping_option' => $options['gosend']['id']])
            ->assertSessionHasErrors('shipping_option');
        $this->assertSame('awaiting_customer', $order->fresh()->stage);

        $this->post(route('orders.customer.submit', $token), $form + ['delivery' => 'local_delivery', 'shipping_option' => $options['gosend']['id']])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Terima kasih, data pesanan sudah kami terima.');
        $order->refresh();
        $this->assertSame(['details_received', 'local_delivery', '17000.00', 'added_to_transfer', 'customer_link', 'gosend'],
            [$order->stage, $order->fulfillment, $order->shipping_fee, $order->shipping_payer, $order->shipping_quote['chosen_by'], $order->shipping_quote['provider']]);
        $this->assertSame(['latitude' => -0.8951234, 'longitude' => 119.8561234], $order->deliveryPin(), 'staff book Biteship to this pin');
        $this->assertTrue($order->customerCanPay(), 'the total is final, so the customer can pay at once');
        // Staff see the price the customer chose; the customer can still change it while nothing is paid.
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertSee('data-ongkir-quote', false)->assertSee('GoSend');
        $this->get(route('orders.customer.show', [$token, 'ubah' => 1]))->assertSee('Pilih pengiriman');

        // Ambil di toko: no address, no ongkir; the earlier price is dropped.
        $this->post(route('orders.customer.submit', $token), ['delivery' => 'pickup', 'shipping_option' => 'pickup', 'customer_address' => ''] + $form)->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(['pickup', null, null, null], [$order->fulfillment, $order->shipping_fee, $order->shipping_quote, $order->address]);

        // No courier price (Biteship silent): ongkir by the admin, with the destination's kecamatan and postcode.
        Cache::put('biteship-area-label:IDNP6IDNC148IDND836', 'Menteng, Jakarta Pusat, DKI Jakarta. 10310', now()->addHour());
        $this->post(route('orders.customer.submit', $token), ['delivery' => 'intercity', 'shipping_option' => 'manual', 'delivery_area_id' => 'IDNP6IDNC148IDND836'] + $form)
            ->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(['intercity', null, 'Menteng', '10310'], [$order->fulfillment, $order->shipping_fee, $order->district, $order->postcode]);

        // Paid: the link no longer offers prices.
        $this->assertFalse($this->payInFull($order->fresh())->customerPicksShipping());
    }

    public function test_an_order_link_to_a_palu_kelurahan_needs_the_pin_like_the_checkout(): void
    {
        // ORD-30 (Owner 2026-12-07): the shared address block applies the same rule (config pin_required_areas).
        DB::table(Wilayah::TABLE)->insert([
            ['kode' => '72.71.02.1009', 'kelurahan' => 'Lere', 'kecamatan' => 'Palu Barat', 'kota' => 'Palu', 'provinsi' => 'Sulawesi Tengah', 'kodepos' => '94221', 'search' => 'lere palu barat palu sulawesi tengah 94221'],
            ['kode' => '52.06.10.2005', 'kelurahan' => 'Lere', 'kecamatan' => 'Parado', 'kota' => 'Kab. Bima', 'provinsi' => 'Nusa Tenggara Barat', 'kodepos' => '84170', 'search' => 'lere parado kab bima nusa tenggara barat 84170'],
        ]);
        // The areas this site resolved for them (ORD-30 review: the kode counts only with its resolved area).
        Cache::put('wilayah-area-v1:72.71.02.1009', 'IDPALUBARAT94221', now()->addHour());
        Cache::put('biteship-area-label:IDPALUBARAT94221', 'Palu Barat, Palu, Sulawesi Tengah. 94221', now()->addHour());
        Cache::put('wilayah-area-v1:52.06.10.2005', 'IDPARADO84170', now()->addHour());
        Cache::put('biteship-area-label:IDPARADO84170', 'Parado, Bima, Nusa Tenggara Barat. 84170', now()->addHour());
        $order = $this->v2Order(null);
        $token = $order->customer_token_encrypted;
        $form = ['customer_name' => 'E2E Uji Link Pin', 'customer_phone' => '080000000101', 'customer_address' => 'Jl. Sintetis No. 1, patokan uji',
            'packaging' => 'paperbag', 'payment_preference' => 'qris', 'delivery' => 'intercity', 'shipping_option' => 'manual'];
        $palu = ['delivery_area_kode' => '72.71.02.1009', 'delivery_area_id' => 'IDPALUBARAT94221'];

        // A Palu kode without its resolved area is not trusted on its own; the area decides (here: none, luar kota).
        $this->post(route('orders.customer.submit', $this->v2Order(null)->customer_token_encrypted), $form + ['delivery_area_kode' => '72.71.02.1009', 'delivery_area_id' => 'IDPARADO84170'])
            ->assertSessionHasNoErrors();

        // After a JSON request the refusal still returns to the order page (not to the JSON).
        $this->getJson(route('cart.data'))->assertOk();
        $this->post(route('orders.customer.submit', $token), $form + $palu)
            ->assertRedirect(route('orders.customer.show', $token))->assertSessionHasErrors(['pin_latitude' => 'Tandai titik alamat di peta.']);
        $this->assertSame('awaiting_customer', $order->fresh()->stage);
        $this->post(route('orders.customer.submit', $token), $form + $palu + ['pin_latitude' => '-0.4500000', 'pin_longitude' => '119.8000000'])
            ->assertSessionHasNoErrors();
        $this->assertSame('https://www.google.com/maps?q=-0.450000,119.800000', $order->fresh()->location_url, 'kept outside the instant area too');

        // Outside the three areas, and Ambil di toko, need none.
        $other = $this->v2Order(null);
        $this->post(route('orders.customer.submit', $other->customer_token_encrypted), $form + ['delivery_area_kode' => '52.06.10.2005', 'delivery_area_id' => 'IDPARADO84170'])->assertSessionHasNoErrors();
        $pickup = $this->v2Order(null);
        $this->post(route('orders.customer.submit', $pickup->customer_token_encrypted), ['delivery' => 'pickup', 'shipping_option' => 'pickup', 'customer_address' => '', 'delivery_area_kode' => '72.71.02.1009'] + $form)
            ->assertSessionHasNoErrors();
    }

    public function test_an_order_link_with_ongkir_set_by_staff_still_asks_the_pin(): void
    {
        // ORD-23: staff already priced the ongkir by hand, so the link keeps "Cara menerima" and asks only the pin.
        $order = $this->v2Order(null);
        $order->forceFill(['shipping_fee' => '15000.00', 'shipping_payer' => 'added_to_transfer'])->saveQuietly();
        $token = $order->customer_token_encrypted;
        $this->get(route('orders.customer.show', $token))->assertOk()->assertSee('Cara menerima pesanan')
            ->assertSee('name="pin_latitude"', false)->assertSee('Titik antar dipasang di peta.')->assertDontSee('<div data-shipping-quotes', false);

        $form = ['customer_name' => 'E2E Uji Pin', 'customer_phone' => '080000000101', 'fulfillment' => 'local_delivery',
            'address' => 'Patokan sintetis', 'packaging' => 'paperbag', 'payment_preference' => 'qris', 'shipping_payment' => 'added_to_transfer'];
        $this->post(route('orders.customer.submit', $token), $form)->assertSessionHasErrors(['pin_latitude' => 'Tentukan titik antar di peta.']);
        $this->post(route('orders.customer.submit', $token), $form + ['pin_latitude' => -5.14, 'pin_longitude' => 119.42])->assertSessionHasErrors('pin_latitude');
        $this->post(route('orders.customer.submit', $token), $form + ['pin_latitude' => -0.8951234, 'pin_longitude' => 119.8561234])
            ->assertSessionHas('success', 'Terima kasih, data pesanan sudah kami terima.');
        $order->refresh();
        $this->assertSame(['details_received', 'local_delivery', 'https://www.google.com/maps?q=-0.895123,119.856123', '15000.00'],
            [$order->stage, $order->fulfillment, $order->location_url, $order->shipping_fee]);

        // Staff see the pin in Data penerima and can move it on the map in the card itself (no dialog).
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('data-pin-field', false)->assertSee('data-pin-url="location_url"', false)->assertSee('data-pin-card-map', false)->assertDontSee('data-open-map', false)->assertSee('Titik terbaca: ±')->assertSee('id="location_url"', false);

        // Off without automatic ongkir: the link keeps the Sharelok text and asks no pin.
        config(['orders.shipping_quotes.enabled' => false]);
        $other = $this->v2Order(null);
        $this->get(route('orders.customer.show', $other->customer_token_encrypted))->assertDontSee('name="pin_latitude"', false)
            ->assertDontSee('<div data-shipping-quotes', false)->assertSee('Lokasi tepat lewat Sharelok');
        $this->post(route('orders.customer.submit', $other->customer_token_encrypted), $form)->assertSessionHasNoErrors();
    }

    public function test_staff_price_an_order_they_filled_and_see_what_the_driver_still_needs(): void
    {
        // ORD-26 (Owner 2026-11-16, A+B): staff filled the customer's details and the pin; no ongkir yet.
        $order = $this->v2Order('local_delivery', ['location_url' => 'https://www.google.com/maps?q=-0.9012345,119.8701234']);
        $this->actingAs($this->staff);
        $page = $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('Hitung ongkir otomatis')->assertSee('Harga GoSend dan GrabExpress ke titik antar.');
        // B: the shipping step shows what the Biteship driver still needs, before packing.
        $page->assertSee('Pesan driver Biteship setelah:')->assertSee('data-biteship-need="done"', false)->assertSee('Lunas belum')->assertSee('Packing belum');

        $this->answer('POST /v1/rates/couriers', ['success' => true, 'pricing' => [
            ['courier_code' => 'gojek', 'courier_service_code' => 'instant', 'price' => 20500, 'shipment_duration_range' => '1 - 2', 'shipment_duration_unit' => 'hours'],
            ['courier_code' => 'grab', 'courier_service_code' => 'instant', 'price' => 18000, 'shipment_duration_range' => '1 - 3', 'shipment_duration_unit' => 'hours'],
        ]]);
        $this->post(route('admin.orders.v2.shipping.quotes', $order), ['revision' => $order->revision, '_section' => 'pembayaran'])
            ->assertSessionHas('order_notice.message', 'Pilih ongkir di bawah.');
        $this->assertSame([-0.9012345, 119.8701234], [$this->sent[0]['destination_latitude'], $this->sent[0]['destination_longitude']]);
        $options = collect(session('staff_shipping_quotes.options'))->keyBy('provider');
        $this->get(route('admin.orders.show', $order))->assertSee('Pilih ongkir dari Biteship')->assertSee('data-ongkir-option', false);

        // A made-up option is refused; the chosen one becomes the ongkir with the checkout's discount, recorded in history.
        $this->post(route('admin.orders.v2.shipping.quote', $order), ['revision' => $order->revision, 'option' => str_repeat('B', 20)])
            ->assertSessionHas('order_notice.type', 'error');
        $this->post(route('admin.orders.v2.shipping.quote', $order), ['revision' => $order->fresh()->revision, 'option' => $options['gosend']['id']])
            ->assertSessionHas('order_notice.message', 'Ongkir disimpan dari harga Biteship.');
        $order->refresh();
        $this->assertSame(['17000.00', 'added_to_transfer', 'staff', 'gosend'], [$order->shipping_fee, $order->shipping_payer, $order->shipping_quote['chosen_by'], $order->shipping_quote['provider']]);
        $this->assertSame('Ongkir dihitung otomatis: GoSend · ongkir - → Rp 17.000', $order->events()->reorder('id', 'desc')->value('note'));
        $this->get(route('admin.orders.show', $order))->assertSee('dihitung otomatis oleh admin')->assertSee('data-pin-field', false);

        // Moving the pin drops that price (it was for the old pin); the driver goes to the new pin.
        $this->patch(route('admin.orders.v2.details', $order), ['revision' => $order->revision, '_section' => 'detail', 'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone, 'fulfillment' => 'local_delivery', 'address' => $order->address, 'packaging' => $order->packaging,
            'location_url' => '-0.9100000, 119.8800000'])->assertSessionHas('order_notice.type', 'success');
        $order->refresh();
        $this->assertSame([null, null], [$order->shipping_fee, $order->shipping_quote]);
        $this->assertSame(['latitude' => -0.91, 'longitude' => 119.88], $order->deliveryPin());

        // Paid: no more automatic pricing; the checklist follows.
        $order->forceFill(['shipping_fee' => '17000.00', 'shipping_payer' => 'added_to_transfer'])->saveQuietly();
        $paid = $this->payInFull($order);
        $this->assertFalse($paid->staffPricesShipping());
        $this->get(route('admin.orders.show', $paid))->assertDontSee('Hitung ongkir otomatis')->assertDontSee('Lunas belum');
        $this->post(route('admin.orders.v2.shipping.quotes', $paid), ['revision' => $paid->revision])->assertSessionHas('order_notice.type', 'error');

        // J&T to the postcode staff filled; without a pin or postcode the box says what is missing.
        $jnt = $this->v2Order('intercity');
        $this->get(route('admin.orders.show', $jnt))->assertSee('Harga J&amp;T ke kode pos 90111.', false);
        $this->answer('POST /v1/rates/couriers', ['success' => true, 'pricing' => [
            ['courier_code' => 'jnt', 'courier_service_code' => 'ez', 'price' => 40000, 'shipment_duration_range' => '2 - 3', 'shipment_duration_unit' => 'days'],
        ]]);
        $this->post(route('admin.orders.v2.shipping.quotes', $jnt), ['revision' => $jnt->revision])->assertSessionHas('order_notice.type', 'success');
        $this->assertSame('90111', $this->sent[array_key_last($this->sent)]['destination_postal_code']);
        $this->assertSame([40000, 28000], [session('staff_shipping_quotes.options.0.price'), session('staff_shipping_quotes.options.0.charged')]);
        $noPin = $this->v2Order('local_delivery');
        $this->get(route('admin.orders.show', $noPin))->assertDontSee('Hitung ongkir otomatis')->assertSee('Ongkir otomatis butuh titik antar');
        $this->assertFalse($this->instantOrder(paid: false)->staffPricesShipping(), 'a checkout price stays');
    }

    public function test_staff_place_the_pin_when_creating_an_order_and_a_website_instant_order_keeps_its_checkout_pin(): void
    {
        $this->v2Order(null); // creates the catalog lines
        $variant = array_key_first($this->orderLines);
        $payload = ['items' => [['variant_id' => $variant, 'quantity' => 1]], 'fill_customer' => '1', 'customer_name' => 'E2E Uji Pin Admin',
            'customer_phone' => '080000000102', 'fulfillment' => 'local_delivery', 'address' => 'Patokan sintetis', 'packaging' => 'paperbag'];
        $this->actingAs($this->staff)->get(route('admin.orders.create'))->assertOk()->assertSee('data-pin-url="new-order-location-url"', false)->assertSee('data-pin-card-map', false);

        $this->post(route('admin.orders.store'), $payload + ['location_url' => 'https://www.google.com/maps?q=-5.14,119.42'])->assertSessionHasErrors('location_url');
        $this->post(route('admin.orders.store'), $payload + ['location_url' => 'https://www.google.com/maps?q=-0.9,119.87'])->assertRedirect();
        $made = OnlineOrder::query()->where('customer_name', 'E2E Uji Pin Admin')->sole();
        $this->assertSame(['latitude' => -0.9, 'longitude' => 119.87], $made->deliveryPin());

        // A website instant order: its checkout pin priced the ongkir, so neither the link nor the admin moves it.
        $instant = $this->instantOrder();
        $this->assertFalse($instant->customerFormAsksPin());
        $this->get(route('admin.orders.show', $instant))->assertSee('data-pin-field', false)->assertDontSee('data-pin-card-map', false)->assertDontSee('data-pin-search', false);
    }

    public function test_staff_paste_the_customers_sharelok_or_coordinates_as_the_pin(): void
    {
        // Owner 2026-11-15: the customer already sent a Sharelok on WhatsApp; staff paste it instead of searching the map.
        $order = $this->v2Order('local_delivery');
        $save = fn (string $location) => $this->actingAs($this->staff)->patch(route('admin.orders.v2.details', $order), [
            'revision' => $order->fresh()->revision, 'customer_name' => 'E2E Siti Rahma', 'customer_phone' => '081234567890',
            'fulfillment' => 'local_delivery', 'address' => 'Jl. Sintetis 1', 'packaging' => 'no_paperbag', 'location_url' => $location,
        ]);

        // Coordinates as text (WhatsApp desktop shows them), and Google Maps links that carry them.
        $save(' -0.8951234, 119.8561234 ')->assertSessionHasNoErrors();
        $this->assertSame('https://www.google.com/maps?q=-0.895123,119.856123', $order->fresh()->location_url);
        $save('https://maps.google.com/maps?q=-0.9012%2C119.8701&z=17&hl=en')->assertSessionHasNoErrors();
        $this->assertSame(['latitude' => -0.9012, 'longitude' => 119.8701], $order->fresh()->deliveryPin());

        // A Sharelok short link is opened once on Google to read the place.
        Http::swap(new Factory);
        Http::fake(function (Request $request) {
            $this->sent[] = $request;

            return str_contains($request->url(), 'maps.app.goo.gl/AbCdEf123')
                ? Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Kos/@-0.9000,119.8700,17z/data=!3m1!4b1!4m6!3m5!8m2!3d-0.8877!4d119.8899'])
                : Http::response('', 500);
        });
        $save('https://maps.app.goo.gl/AbCdEf123')->assertSessionHasNoErrors();
        $this->assertSame('https://www.google.com/maps?q=-0.887700,119.889900', $order->fresh()->location_url, 'the place, not the map centre');
        $this->assertCount(1, array_filter($this->sent, fn (Request $request) => str_contains($request->url(), 'maps.app.goo.gl/AbCdEf123')));

        // Card #209: a short link Google does not answer is no longer kept as pasted; the pin just read stays.
        $save('https://maps.app.goo.gl/Unknown999')->assertSessionHasErrors(['location_url' => DeliveryPin::UNREADABLE]);
        $this->assertSame('https://www.google.com/maps?q=-0.887700,119.889900', $order->fresh()->location_url);

        // Coordinates outside Palu and plain text are refused.
        $save('-5.1400, 119.4200')->assertSessionHasErrors(['location_url' => 'Koordinat harus di Palu dan sekitarnya.']);
        $save('rumah dekat masjid')->assertSessionHasErrors('location_url');
        $save('https://evil.example/maps?q=-0.8951,119.8561')->assertSessionHasErrors('location_url');

        // The same paste works when staff create the order.
        $variant = array_key_first($this->orderLines);
        $this->post(route('admin.orders.store'), ['items' => [['variant_id' => $variant, 'quantity' => 1]], 'fill_customer' => '1',
            'customer_name' => 'E2E Uji Tempel', 'customer_phone' => '080000000104', 'fulfillment' => 'local_delivery',
            'address' => 'Patokan sintetis', 'packaging' => 'paperbag', 'location_url' => '-0.8800, 119.8600'])->assertRedirect();
        $this->assertSame(['latitude' => -0.88, 'longitude' => 119.86], OnlineOrder::query()->where('customer_name', 'E2E Uji Tempel')->sole()->deliveryPin());
    }

    public function test_a_website_order_payment_card_skips_the_instructions_the_customer_already_has(): void
    {
        $order = $this->instantOrder(paid: false);
        $order->forceFill(['payment_preference' => 'qris'])->saveQuietly();
        $this->actingAs($this->staff)->get(route('admin.orders.show', $order))->assertOk()
            ->assertSee('data-payment-website', false)->assertSee('Cara bayar: <strong>QRIS</strong>', false)
            ->assertSee('Rekening dan QRIS sudah tampil di halaman pesanan customer')->assertSee('Tandai Lunas')
            ->assertDontSee('Salin Total & Instruksi Pembayaran', false);
    }

    private function instantOrder(string $courier = 'gojek', bool $paid = true): OnlineOrder
    {
        $order = $this->v2Order('local_delivery');
        $order->forceFill([
            'source' => 'website', 'shipping_fee' => '17000.00', 'shipping_payer' => 'added_to_transfer', 'location_url' => 'https://www.google.com/maps?q=-0.9012345,119.8701234',
            'shipping_quote' => [
                'kind' => 'instant', 'provider' => $courier === 'grab' ? 'grab' : 'gosend', 'label' => $courier === 'grab' ? 'GrabExpress' : 'GoSend',
                'service' => 'instant', 'eta' => 'Tiba 1–2 jam', 'price' => 20000, 'charged' => 17000, 'discount' => 3000, 'percent' => 15,
                'destination' => ['latitude' => -0.9012345, 'longitude' => 119.8701234, 'distance_km' => 1.4],
            ],
        ])->saveQuietly();

        return $paid ? $this->payInFull($order) : $order->fresh(['items']);
    }

    private function packed(OnlineOrder $order): OnlineOrder
    {
        $this->actingAs($this->staff)->post(route('admin.orders.v2.pack', $order), ['revision' => $order->fresh()->revision,
            'packed' => $order->items->mapWithKeys(fn ($item) => [$item->line_id => $item->quantity])->all()])->assertSessionHas('order_notice.type', 'success');

        return $order->fresh(['items']);
    }

    private function bookCourier(OnlineOrder $order, string $courier): TestResponse
    {
        return $this->post(route('admin.orders.v2.biteship.book', $order), ['revision' => $order->fresh()->revision, 'courier' => $courier]);
    }

    private function webhook(array $body): TestResponse
    {
        return $this->postJson(route('integrations.biteship.webhook', self::SECRET), $body);
    }

    private function answer(string $endpoint, array $body, int $status = 200): void
    {
        $this->answers[$endpoint][] = [$status, $body];
    }

    private function biteshipOrder(string $status, array $courier = []): array
    {
        return ['success' => true, 'id' => $courier['id'] ?? 'bs_order_1', 'status' => $status, 'price' => 21000,
            'courier' => ['company' => $courier['company'] ?? 'gojek', 'type' => 'instant'] + array_diff_key($courier, ['id' => 1, 'company' => 1])];
    }
}
