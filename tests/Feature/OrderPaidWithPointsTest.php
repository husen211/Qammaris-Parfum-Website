<?php

namespace Tests\Feature;

use App\Actions\Orders\MemberRedemptions;
use App\Actions\Orders\OnlineOrderDetails;
use App\Actions\Orders\OnlineOrderFulfillment;
use App\Models\OnlineOrder;
use App\Models\StoreInfo;
use App\Support\CustomerOrderHistory;
use App\Support\InquiryWhatsApp;
use App\Support\OnlineOrderMessages;
use App\Support\OrderActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksOutWithPoints;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/** MEMBER-03: points and vouchers that take off the whole total settle the order (Rp0), without a payment to record. */
class OrderPaidWithPointsTest extends TestCase
{
    use ChecksOutWithPoints, RefreshDatabase, SignsOrderApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPointsCheckout();
        $this->enableOrderApi();
    }

    public function test_it_is_paid_at_once_and_goes_through_without_a_payment(): void
    {
        $order = $this->paidWithPoints();
        $this->assertSame(['draft', 'paid', '0.00', null], [$order->lifecycle, $order->payment_status, $order->customerTotal(), $order->payment_method]);

        $page = $this->page($order)->assertSee('data-member-paid', false)->assertSeeInOrder(['Lunas dengan poin &amp; voucher', 'Poin &amp; voucher member', '-Rp 400.000', 'Total pembayaran', 'Rp 0', 'Pesanan dibuat', 'Dibayar', 'Dikonfirmasi toko', 'Admin mengecek stok.'], false)->assertDontSee('Lunas dengan poin &amp; voucher.', false)
            ->assertDontSee('data-customer-payment', false)->assertDontSee('data-checkout-next', false)->assertDontSee('Bayar')->assertDontSee('data-payment-deadline', false);
        $this->withCookie(CustomerOrderHistory::COOKIE, $page->getCookie(CustomerOrderHistory::COOKIE)->getValue())
            ->get(route('orders.customer.mine'))->assertSee('Menunggu konfirmasi admin')->assertSee('Rp 0');
        $this->post(route('orders.customer.pay', $order->customer_token_encrypted), ['payment_preference' => 'transfer'])->assertSessionHas('error');

        // Nobody has to pay, so the 48-hour rule never starts.
        $this->travel(4)->days();
        $this->travel(95)->minutes();
        $this->artisan('qammaris:orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(['draft', null], [$order->refresh()->lifecycle, $order->payment_due_at]);

        // Staff still confirm it; nothing about a payment is asked or offered.
        $this->actingAs($this->staff);
        $this->staffPage($order)->assertSee('· Lunas dengan poin &amp; voucher', false)->assertSee('Cek stok 3 barang di Produk dipesan (ambil di toko: tanpa ongkir).')->assertSee('Pesanan masuk ke alur packing.')
            ->assertDontSee('Cocokkan dengan chat WhatsApp customer')->assertDontSee('belum dipilih')->assertDontSee('Customer sudah bisa bayar langsung');
        $this->post(route('admin.orders.v2.confirm-website', $order), ['revision' => $order->revision])->assertSessionHas('order_notice.message', 'Pesanan dikonfirmasi. Lanjutkan ke packing.');
        $this->assertSame(['active', 'paid', OnlineOrder::STAGE_PAID], [$order->refresh()->lifecycle, $order->payment_status, $order->stage]);
        $this->staffPage($order)->assertSee('data-step="persiapan" data-state="current"', false)->assertSee('· Lunas dengan poin &amp; voucher', false)->assertDontSee('Tandai Lunas');
        $this->assertStringContainsString('Note: sudah lunas (poin & voucher)', app(OnlineOrderMessages::class)->staffGroupV2($order, 'https://admin.test'));

        // The App reads a paid order without a payment method.
        $read = $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
        $this->assertSame(['active', 'needs_handling', 'paid', null], [$read->lifecycle, $read->queue, $read->payment->status, $read->payment->method]);

        // Paid when the points were used, confirmed days later.
        $time = fn (string $kind): string => $order->events()->where('kind', $kind)->sole()->created_at->timezone('Asia/Makassar')->locale('id')->translatedFormat('j M, H.i');
        $this->page($order)->assertSeeInOrder(['Dibayar', $time('member_redeem_applied'), 'Lunas dengan poin &amp; voucher.', 'Dikonfirmasi toko', $time('website_confirmed'), 'Stok sudah dikonfirmasi.', 'Pesanan sedang disiapkan.'], false)->assertDontSee('data-member-paid', false);

        $order = $this->pack($order);
        $order = app(OnlineOrderFulfillment::class)->handover($order, $order->revision, OrderActor::user($this->staff), 'customer');
        $this->assertSame(['completed', 'paid', 0], [$order->lifecycle, $order->payment_status, $order->payments()->count()]);
        $this->page($order)->assertSee('Lunas dengan poin &amp; voucher.', false);
    }

    public function test_the_order_itself_is_sent_to_the_store_because_no_proof_of_payment_follows(): void
    {
        StoreInfo::create(['store_name' => 'Qammaris', 'whatsapp_number' => '6281200000999']);
        $order = $this->paidWithPoints();
        $this->page($order)->assertSeeInOrder(['data-member-paid', 'Kirim pesanan ke WhatsApp', 'Produk yang dipesan'], false);
        $this->assertStringContainsString('Sudah lunas dengan poin & voucher. Mohon konfirmasi stoknya.', rawurldecode($this->sendButton($order)));
        $this->assertStringNotContainsString('data-auto-open', $this->sendButton($order));

        // Another block that asks for the same message has the only button then.
        $order->items()->first()->forceFill(['stock_checked' => false])->save();
        $this->assertStringContainsString('Kirim pesanan ke WhatsApp', $this->sendButton($order));
        config(['orders.shipping_quotes.enabled' => false]);
        $this->sendButton($order);
        config(['orders.shipping_quotes.enabled' => true]);
        $order->items()->first()->forceFill(['stock_checked' => true])->save();

        // WhatsApp opens by itself right after the checkout, and the button is gone once the store confirmed.
        $this->withSession(['checkout_placed' => true]);
        $this->assertStringContainsString('data-auto-open="1"', $this->sendButton($order));
        $this->confirm($order->fresh());
        $this->page($order)->assertDontSee('noreferrer" data-checkout-whatsapp', false);
    }

    public function test_it_is_cancelled_without_a_refund_decision(): void
    {
        foreach ([$this->paidWithPoints(), $this->confirm($this->paidWithPoints())] as $order) {
            $this->actingAs($this->staff);
            $this->staffPage($order)->assertDontSee('name="refund_due"', false);
            $this->post(route('admin.orders.v2.cancel', $order), ['revision' => $order->revision, 'reason' => 'Stok habis uji'])->assertSessionHas('order_notice.type', 'success');
            $order->refresh();
            $this->assertSame(['cancelled', null, null], [$order->lifecycle, $order->refund_status, $order->refund_due_amount]);
            $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');
            $this->page($order)->assertSee('Dibatalkan')->assertDontSee('data-member-paid', false)->assertDontSee('data-customer-payment', false);
        }
    }

    public function test_points_given_back_make_it_owe_the_full_price_again(): void
    {
        // Before the confirmation: the customer chooses a way to pay on the page, and the 48-hour rule starts then.
        $order = $this->paidWithPoints();
        $order = app(MemberRedemptions::class)->release($order, $order->revision, $this->staff);
        $this->assertSame(['draft', 'unpaid', '400000.00', true], [$order->lifecycle, $order->payment_status, $order->customerTotal(), $order->customerCanPay()]);
        $this->page($order)->assertDontSee('data-member-paid', false)->assertDontSee('data-member-refused', false)->assertSee('Langkah berikutnya: pembayaran')->assertSee('Pilih cara bayar');
        $this->post(route('orders.customer.payment-method', $order->customer_token_encrypted), ['payment_preference' => 'transfer'])->assertSessionHas('success');
        $this->artisan('qammaris:orders:expire-unpaid')->assertSuccessful();
        $this->assertNotNull($order->fresh()->payment_due_at);

        // After it: back to the payment step for staff, and packing waits for a payment.
        $order = $this->confirm($this->paidWithPoints());
        $order = app(MemberRedemptions::class)->release($order, $order->revision, $this->staff);
        $this->assertSame(['active', 'unpaid', OnlineOrder::STAGE_DETAILS_RECEIVED], [$order->lifecycle, $order->payment_status, $order->stage]);
        $this->actingAs($this->staff);
        $this->staffPage($order)->assertSee('data-step="pembayaran" data-state="current"', false)->assertSee('belum dipilih customer')->assertSee('Tandai Lunas');
        $this->assertSame('paid', $this->payInFull($order, $this->staff)->payment_status);
    }

    public function test_ongkir_staff_still_price_decides_whether_something_is_left(): void
    {
        $delivery = ['fulfillment' => 'intercity', 'address' => 'Jl. Sintetis 1', 'postcode' => '90111', 'payment_preference' => 'transfer'];
        foreach ([['added_to_transfer', '20000', 'unpaid', '20000.00'], ['store_free', '0', 'paid', '0.00']] as [$payer, $fee, $payment, $total]) {
            $order = $this->paidWithPoints($delivery);
            // The goods cost nothing anymore, but the ongkir is not known: not settled yet.
            $this->assertSame(['0.00', 'unpaid', false], [$order->customerTotal(), $order->payment_status, $order->paidWithPoints()]);
            $this->page($order)->assertSee('Menunggu admin menghitung ongkir')->assertDontSee('data-member-paid', false);

            $order = app(OnlineOrderDetails::class)->updateByAdmin($order, $order->revision, $this->staff, ['shipping_fee' => $fee, 'shipping_payer' => $payer]);
            $this->assertSame([$payment, $total], [$order->payment_status, $order->customerTotal()]);
            $page = $this->page($order)->assertDontSee('Menunggu admin menghitung ongkir');
            $payment === 'paid' ? $page->assertSee('data-member-paid', false)->assertDontSee('<dt class="text-sm text-gray-600">Pembayaran</dt>', false)
                : $page->assertSee('data-customer-payment', false)->assertSee('Rp 20.000');
        }
    }

    public function test_what_points_do_not_cover_is_left_to_pay(): void
    {
        $order = $this->paidWithPoints(['packaging' => 'paperbag', 'payment_preference' => 'transfer']);
        $this->assertSame(['unpaid', '4000.00', true], [$order->payment_status, $order->customerTotal(), $order->customerCanPay()]);
        $this->page($order)->assertSeeInOrder(['data-customer-payment', 'Rp 4.000'], false);
    }

    public function test_a_stock_check_keeps_priority_over_what_is_paid(): void
    {
        $order = $this->paidWithPoints();
        $order->items()->first()->forceFill(['quantity' => 2, 'stock_checked' => false])->save();
        $this->page($order)->assertSeeInOrder(['Menunggu admin cek stok', 'Lunas dengan poin &amp; voucher', 'Produk yang dipesan'], false)->assertDontSee('Cara bayar muncul di halaman ini');
        $this->assertStringContainsString('Sudah lunas dengan poin & voucher. Mohon konfirmasi stoknya.', app(InquiryWhatsApp::class)->websiteOrderMessage($order->fresh()));
        $this->actingAs($this->staff);
        $this->staffPage($order)->assertSee('data-stock-check-note', false)->assertDontSee('Customer bisa bayar setelah pesanan dikonfirmasi.');
    }

    private function page(OnlineOrder $order): TestResponse
    {
        return $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk();
    }

    /** The one button on the page that sends the order to the store. */
    private function sendButton(OnlineOrder $order): string
    {
        $this->assertSame(1, preg_match_all('/<a href="[^"]+" rel="noopener noreferrer" data-checkout-whatsapp.*?<\/a>/s', $this->page($order)->getContent(), $buttons));

        return $buttons[0][0];
    }

    private function staffPage(OnlineOrder $order): TestResponse
    {
        return $this->get(route('admin.orders.show', $order))->assertOk();
    }
}
