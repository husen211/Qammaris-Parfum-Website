<?php

namespace Tests\Feature;

use App\Actions\Orders\OnlineOrderAdjustments;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderAdjustment;
use App\Support\CustomerOrderHistory;
use App\Support\OnlineOrderMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** ORD-37 (Owner 2026-12-24): what the customer's order page and "Pesanan Saya" say about an order is true at that moment. */
class CustomerOrderPageTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config(['orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true, 'orders.shipping_quotes.enabled' => true]);
    }

    public function test_only_a_running_order_says_its_data_is_locked_after_payment(): void
    {
        $locked = 'Data sudah dikunci setelah pembayaran dikonfirmasi.';
        $order = $this->paidV2Order('local_delivery');
        $order->forceFill(['preparation_status' => 'packed', 'handover_status' => 'handed_over', 'handed_to' => 'courier', 'handed_over_at' => now()])->save();
        $this->page($order)->assertSee('Data penerima')->assertSee($locked);

        $order->forceFill(['delivery_status' => 'delivered', 'lifecycle' => 'completed', 'closed_at' => now()])->save();
        $this->page($order)->assertSee('Data penerima')->assertDontSee($locked);

        // Cancelled by the 48-hour rule before staff recorded any payment: nothing was confirmed, so nothing says so.
        $cancelled = $this->v2Order('pickup');
        $cancelled->forceFill(['lifecycle' => 'cancelled', 'closed_at' => now()])->save();
        $this->page($cancelled)->assertSee('Dibatalkan')->assertSee('Hubungi kami lewat WhatsApp bila ada pertanyaan.')->assertDontSee($locked);
    }

    public function test_every_amount_behind_the_total_has_its_own_row(): void
    {
        // Alpha 2 × 150.000 + Beta 1 × 100.000 = Rp400.000.
        $order = $this->v2Order('pickup');
        $this->page($order)->assertDontSee('data-adjustment-row', false);

        $this->adjust($order, '-25000.00', 'Rahasia toko: botol penyok');
        $this->page($order)->assertSeeInOrder(['Subtotal produk', 'Rp 400.000', 'Potongan', '-Rp 25.000', 'Total pembayaran', 'Rp 375.000'])->assertDontSee('Rahasia toko');

        $order->adjustments()->make(['amount' => '-80000.00', 'reason' => OnlineOrderAdjustment::MEMBER_REDEMPTION_LABEL, 'status' => 'approved', 'requested_by' => $this->orderOwner->id])
            ->forceFill(['kind' => OnlineOrderAdjustment::KIND_MEMBER_REDEMPTION])->save();
        $this->page($order)->assertSeeInOrder(['Poin &amp; voucher member', '-Rp 80.000', 'Potongan', '-Rp 25.000', 'Total pembayaran', 'Rp 295.000'], false);
        $this->assertStringContainsString("Poin & voucher member: -Rp 80.000\nPotongan: -Rp 25.000\n*Total pembayaran: Rp 295.000*", app(OnlineOrderMessages::class)->paymentInstructions($order->fresh()));

        // What the store took off and added is one line with the sign that is left; nothing left means no line.
        $extra = $this->v2Order('pickup');
        $this->adjust($extra, '-10000.00', 'Potongan pertama');
        $this->adjust($extra, '30000.00', 'Kotak kado besar');
        $this->page($extra)->assertSeeInOrder(['Tambahan', 'Rp 20.000', 'Total pembayaran', 'Rp 420.000']);
        $this->adjust($extra, '-20000.00', 'Kotak kado batal');
        $this->page($extra)->assertDontSee('data-adjustment-row', false)->assertSeeInOrder(['Total pembayaran', 'Rp 400.000']);
    }

    public function test_a_delivery_the_store_pays_is_named_free(): void
    {
        $order = $this->v2Order('local_delivery');
        $order->forceFill(['shipping_payer' => 'store_free', 'shipping_fee' => 0])->save();
        $this->page($order)->assertSeeInOrder(['data-ongkir-free', 'Ongkir', 'Gratis', 'Total pembayaran', 'Rp 400.000'], false)->assertDontSee('Metode pembayaran ongkir');

        $order->forceFill(['shipping_payer' => 'added_to_transfer', 'shipping_fee' => 15000])->save();
        $this->page($order)->assertSeeInOrder(['Ongkir', 'Rp 15.000', 'Total pembayaran', 'Rp 415.000'])
            ->assertDontSee('Metode pembayaran ongkir')->assertDontSee('Sekalian transfer');
    }

    public function test_pesanan_saya_names_the_next_step_of_a_website_order(): void
    {
        $order = $this->v2Order('pickup');
        $order->forceFill(['lifecycle' => 'draft', 'source' => 'website', 'created_by' => null])->save();
        $order->items()->update(['quantity' => 1]);
        $cookie = $this->page($order)->assertSee('Langkah berikutnya: pembayaran')->getCookie(CustomerOrderHistory::COOKIE)->getValue();
        $mine = fn () => $this->withCookie(CustomerOrderHistory::COOKIE, $cookie)->get(route('orders.customer.mine'))->assertOk()->assertSee($order->code);
        $mine()->assertSee('Menunggu pembayaran')->assertDontSee('Menunggu konfirmasi admin');

        // Two pieces the App did not check: the admin looks at the stock first.
        $order->items()->first()->forceFill(['quantity' => 2, 'stock_checked' => false])->save();
        $mine()->assertSee('Menunggu konfirmasi admin')->assertDontSee('Menunggu pembayaran');
    }

    public function test_a_paid_pickup_is_ready_only_once_it_is_packed(): void
    {
        $order = $this->paidV2Order('pickup');
        $this->page($order)->assertSee('Pesanan sedang disiapkan.')->assertDontSee('Pesanan siap diambil di toko.');
        $order->forceFill(['preparation_status' => 'packed'])->save();
        $this->page($order)->assertSee('Pesanan siap diambil di toko.')->assertDontSee('Pesanan sedang disiapkan.');
    }

    public function test_the_journey_names_the_courier_that_took_the_order(): void
    {
        $order = $this->paidV2Order('local_delivery');
        $order->forceFill(['preparation_status' => 'packed', 'courier_provider' => 'gosend', 'courier_status' => 'requested'])->save();
        $order->forceFill(['handover_status' => 'handed_over', 'handed_to' => 'courier', 'handed_over_at' => now()])->save();
        $this->page($order)->assertSee('Diantar lewat GoSend.')->assertSee('Menunggu konfirmasi penerimaan dari Anda.')->assertDontSee('segera diantar');

        $order->forceFill(['courier_provider' => 'other', 'delivery_status' => 'delivered', 'lifecycle' => 'completed', 'closed_at' => now()])->save();
        $this->page($order)->assertSee('Diantar lewat kurir.')->assertDontSee('segera diantar');
    }

    public function test_a_refused_way_to_pay_and_the_data_form_keep_their_own_errors(): void
    {
        $order = $this->v2Order('pickup');
        $token = $order->customer_token_encrypted;

        // Refused way to pay: said once by the payment card, and the form stays closed.
        $this->post(route('orders.customer.pay', $token), ['payment_preference' => 'tunai'])->assertRedirect(route('orders.customer.show', $token));
        $page = $this->page($order)->assertDontSee('data-order-form', false)->assertDontSee('data-error-summary', false);
        $this->assertSame(1, substr_count($page->getContent(), 'Pilih cara bayar yang tersedia.'));

        // Refused data form: opened again with its errors, none of them in the payment card.
        $this->from(route('orders.customer.show', ['token' => $token, 'ubah' => 1]))->post(route('orders.customer.submit', $token), [
            'customer_name' => 'E2E Siti Rahma', 'customer_phone' => '081234567890', 'fulfillment' => 'pickup', 'packaging' => 'no_paperbag', 'payment_preference' => 'tunai',
        ])->assertSessionHasErrors('payment_preference');
        $html = $this->page($order)->assertSee('data-order-form', false)->assertSee('id="payment_preference-error"', false)->getContent();
        $card = substr($html, strpos($html, 'data-customer-payment'), strpos($html, 'Produk yang dipesan') - strpos($html, 'data-customer-payment'));
        $this->assertStringNotContainsString('text-red-700', $card);
    }

    private function page(OnlineOrder $order)
    {
        return $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk();
    }

    private function adjust(OnlineOrder $order, string $amount, string $reason): void
    {
        app(OnlineOrderAdjustments::class)->request($order->fresh(), $order->fresh()->revision, $this->orderOwner, $amount, $reason);
    }
}
