<?php

namespace Tests\Feature;

use App\Actions\Orders\MemberRedemptions;
use App\Exceptions\MemberRedemptionUnanswered;
use App\Models\OnlineOrder;
use App\Support\CustomerOrderHistory;
use App\Support\InquiryWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksOutWithPoints;
use Tests\TestCase;

/** MEMBER-03: what the customer and staff see and can press while points of a checkout are not certain, or were not used. */
class CheckoutPointsPageTest extends TestCase
{
    use ChecksOutWithPoints, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPointsCheckout();
    }

    public function test_the_page_waits_for_the_points_before_it_asks_for_money(): void
    {
        [$order, $token] = $this->unanswered();
        $this->withSession(['checkout_placed' => true]);
        $page = $this->page($token)
            ->assertSee('data-member-pending', false)->assertSee('Poin &amp; voucher sedang diproses', false)
            ->assertSee('data-member-again>Coba lagi', false)->assertSee('data-member-without>Lanjut tanpa poin', false)
            ->assertSeeInOrder(['Subtotal produk', 'Rp 400.000', 'Poin &amp; voucher member', 'Diproses'], false)
            // The full price is not what the customer will pay, so it is no total, and nothing asks for it.
            ->assertDontSee('Total pembayaran')->assertDontSee('data-customer-payment', false)->assertDontSee('data-checkout-next', false)
            ->assertDontSee('Bayar lewat transfer')->assertDontSee('data-member-paid', false)->assertDontSee('data-member-waiting', false);
        $this->mine($page, $order)->assertSee('Poin &amp; voucher diproses', false)->assertDontSee('Rp 400.000')->assertDontSee('Menunggu pembayaran');

        // Answered meanwhile (the command, staff or another tab): the same page is the payment page.
        $this->fail = null;
        $this->artisan('qammaris:orders:settle-member-points')->assertSuccessful();
        $page = $this->page($token)->assertDontSee('data-member-pending', false)
            ->assertSee('data-customer-payment', false)->assertSeeInOrder(['Poin &amp; voucher member', '-Rp 80.000', 'Total pembayaran', 'Rp 320.000'], false);
        $this->mine($page, $order)->assertSee('Menunggu pembayaran')->assertSee('Rp 320.000');
    }

    public function test_a_stock_check_comes_first_and_whatsapp_waits_for_a_tap(): void
    {
        [$order, $token] = $this->unanswered();
        $order->items()->first()->forceFill(['quantity' => 2, 'stock_checked' => false])->save();
        $this->withSession(['checkout_placed' => true]);
        $page = $this->page($token)->assertSeeInOrder(['Menunggu admin cek stok', 'data-member-pending', 'Produk yang dipesan'], false)
            ->assertDontSee('data-auto-open="1"', false)->assertDontSee('Setelah itu Anda bisa membayar.');
        $this->mine($page, $order)->assertSee('Menunggu konfirmasi admin');
        // The chat never names a total that can still change.
        $order->forceFill(['shipping_quote' => ['kind' => 'instant', 'label' => 'GoSend', 'price' => 10000, 'charged' => 10000, 'discount' => 0, 'percent' => 0], 'shipping_fee' => 10000, 'shipping_payer' => 'added_to_transfer'])->save();
        $message = app(InquiryWhatsApp::class)->websiteOrderMessage($order->fresh());
        $this->assertStringContainsString('Poin & voucher member: sedang diproses', $message);
        $this->assertStringNotContainsString('Total:', $message);

        $this->fail = null;
        app(MemberRedemptions::class)->settleForCustomer($order);
        $this->withSession(['checkout_placed' => true]);
        $this->page($token)->assertSee('Menunggu admin cek stok')->assertSee('Cara bayar muncul di halaman ini setelah dikonfirmasi.')->assertDontSee('data-member-pending', false);
        $this->assertStringContainsString("Poin & voucher member: -Rp 80.000\nTotal: Rp 330.000", app(InquiryWhatsApp::class)->websiteOrderMessage($order->fresh()));
    }

    public function test_the_customer_can_ask_again_from_the_page(): void
    {
        [$order, $token] = $this->unanswered();
        $this->press($token, 'retry')->assertSessionHas('member_waiting', true);
        $this->page($token)->assertSeeInOrder(['data-member-pending', 'Belum berhasil. Dicoba lagi otomatis.'], false);
        // Looking at the page never uses up the presses.
        foreach (range(1, 12) as $look) {
            $this->page($token);
        }

        $this->fail = null;
        $this->calls = [];
        $this->press($token, 'retry')->assertSessionMissing(['member_waiting', 'member_refused']);
        $this->page($token)->assertDontSee('data-member-pending', false)->assertSee('data-customer-payment', false)->assertSee('Rp 320.000');

        // Pressed twice, or in a tab that still shows the old page: nothing is sent and nothing changes.
        $revision = $order->fresh()->revision;
        $this->press($token, 'retry')->assertSessionMissing(['member_waiting', 'member_refused']);
        $this->press($token, 'release')->assertSessionMissing(['member_waiting', 'member_refused']);
        $this->assertSame([1, $revision, '320000.00'], [count($this->calls), $order->fresh()->revision, $order->fresh()->customerTotal()]);
    }

    public function test_the_customer_can_go_on_without_points_from_the_page(): void
    {
        [$order, $token] = $this->unanswered(['payment_preference' => 'qris']);
        // The App is still silent: what was asked no longer counts, so the full price can be paid at once.
        $this->press($token, 'release');
        $this->page($token)->assertDontSee('data-member-pending', false)->assertDontSee('data-member-refused', false)
            ->assertSee('data-customer-payment', false)->assertSeeInOrder(['Total pembayaran', 'Rp 400.000']);
        $this->press($token, 'release');
        $this->fail = null;
        $this->press($token, 'release');
        $this->assertNull($order->fresh()->member_redemption_pending);
        $this->page($token)->assertDontSee('data-member-refused', false)->assertDontSee('data-adjustment-row', false);
    }

    public function test_points_that_were_not_used_are_told_before_the_price(): void
    {
        [$order, $token] = $this->unanswered();
        $order->forceFill(['payment_preference' => null])->save();
        $this->fail = ['PUT' => 'POINTS_INSUFFICIENT'];
        $this->press($token, 'retry')->assertSessionHas('member_refused', 'Poin & voucher tidak terpakai: poin Anda tidak cukup.');
        $this->page($token)->assertSeeInOrder(['data-member-refused', 'Poin &amp; voucher tidak terpakai: poin Anda tidak cukup.', 'data-customer-payment', 'Rp 400.000'], false);

        // Points were to cover everything, so no way to pay was chosen; the page asks for it now, and still says why.
        $page = $this->page($token)->assertSeeInOrder(['Poin &amp; voucher tidak terpakai.', 'Pilih cara bayar'], false)->assertSee('data-pay-choice', false);
        $this->assertSame(1, substr_count($page->getContent(), 'data-member-refused'));
        $this->post(route('orders.customer.pay', $token), ['payment_preference' => 'transfer'])->assertSessionMissing('error');
        $this->assertSame('transfer', $order->fresh()->payment_preference);
        $this->page($token)->assertSee('data-chosen-method="transfer"', false);

        // Paid: nothing left to say about it.
        $paid = $this->payInFull($this->confirm($order->fresh()), $this->staff);
        $this->assertSame('paid', $paid->payment_status);
        $this->page($token)->assertDontSee('data-member-refused', false);
    }

    public function test_a_refusal_at_the_checkout_shows_without_a_flash_too(): void
    {
        $this->fail = 'VOUCHER_UNAVAILABLE';
        [, $token, , $refused] = $this->checkout($this->member(1600, [], 400000), ['payment_preference' => null]);
        $this->withSession(['member_refused' => $refused]);
        $this->page($token)->assertSee('Poin &amp; voucher tidak terpakai: voucher sudah tidak berlaku.', false)->assertSee('Pilih cara bayar');
        $this->app['session']->forget('member_refused');
        $this->page($token)->assertSee('Poin &amp; voucher tidak terpakai.', false);
    }

    public function test_only_known_actions_on_a_usable_link_are_answered(): void
    {
        [$order, $token] = $this->unanswered();
        $this->calls = [];
        $this->post(route('orders.customer.member', $token), ['action' => 'apply'])->assertStatus(422);
        $this->post(route('orders.customer.member', $token), ['action' => ['retry']])->assertStatus(422);
        $this->post(route('orders.customer.member', $token))->assertStatus(422);
        $this->post(route('orders.customer.member', str_repeat('x', 40)), ['action' => 'retry'])->assertNotFound();
        $order->forceFill(['customer_link_expires_at' => now()->subMinute()])->save();
        $this->press($token, 'retry', false)->assertNotFound();
        $this->assertSame([], $this->calls);
    }

    public function test_a_request_of_staff_shows_without_buttons_and_never_in_the_data_form(): void
    {
        [$order, $token] = $this->checkout(null);
        $order->forceFill(['member_phone_proof' => null])->save();
        $order = $this->confirm($order->fresh());
        $order->forceFill(['source' => 'whatsapp', 'created_by' => $this->staff->id])->save();
        $this->fail = 'timeout';
        try {
            app(MemberRedemptions::class)->apply($order->fresh(), $order->fresh()->revision, $this->staff, 40, []);
            $this->fail('The App did not answer.');
        } catch (MemberRedemptionUnanswered) {
        }
        $this->calls = [];
        $page = $this->page($token)->assertSee('data-member-pending', false)->assertDontSee('Coba lagi')->assertDontSee('Lanjut tanpa poin')->assertDontSee('data-customer-payment', false);
        $this->mine($page, $order)->assertSee('Poin &amp; voucher diproses', false);
        $this->press($token, 'retry');
        $this->press($token, 'release');
        $this->assertSame([[], 40], [$this->calls, $order->fresh()->member_redemption_pending['points']]);

        // While the customer changes their data the page never loads again by itself.
        $this->get(route('orders.customer.show', ['token' => $token, 'ubah' => 1]))->assertOk()->assertSee('data-order-form', false)->assertDontSee('data-member-pending', false);
    }

    public function test_staff_read_what_the_customer_asked_and_what_waits_for_it(): void
    {
        [$order] = $this->unanswered();
        $this->actingAs($this->staff);
        $line = 'Customer minta 120 poin · 1 voucher. Qammaris App belum menjawab, dicoba lagi otomatis.';
        // The App answers about the member again (what was asked is filled in), or not at all.
        $this->staffPage($order)->assertSee($line)->assertSee('value="120"', false)->assertDontSee(MemberRedemptions::PENDING)
            ->assertDontSee('Customer sudah bisa bayar langsung');
        $this->walletDown = true;
        $this->staffPage($order)->assertSee($line)->assertSee('data-member-release', false);

        $order = $this->confirm($order->fresh());
        $this->staffPage($order)->assertSee('Menunggu poin &amp; voucher member.', false)->assertDontSee('Tandai Lunas')->assertDontSee('Cara bayar:');

        $this->fail = null;
        $this->artisan('qammaris:orders:settle-member-points')->assertSuccessful();
        $this->staffPage($order)->assertDontSee($line)->assertSee('Tandai Lunas')
            ->assertSeeInOrder(['Riwayat', 'Customer</span> memakai poin &amp; voucher member', '-Rp 80.000 · 120 poin · Voucher Platinum'], false);

        // Given up without an answer: the full price can be paid, and staff see what still runs.
        $this->fail = 'timeout';
        [$given, $token] = $this->unanswered();
        $this->press($token, 'release');
        $this->staffPage($given)->assertSee('Poin &amp; voucher tidak jadi dipakai. Qammaris App belum menjawab, dicoba lagi otomatis.', false)->assertSee('Customer sudah bisa bayar langsung');
    }

    private function page(string $token): TestResponse
    {
        return $this->get(route('orders.customer.show', $token))->assertOk();
    }

    private function press(string $token, string $action, bool $back = true): TestResponse
    {
        $response = $this->post(route('orders.customer.member', $token), ['action' => $action]);

        return $back ? $response->assertRedirect(route('orders.customer.show', $token)) : $response;
    }

    /** "Pesanan Saya" of the browser that opened this page. */
    private function mine(TestResponse $page, OnlineOrder $order): TestResponse
    {
        return $this->withCookie(CustomerOrderHistory::COOKIE, $page->getCookie(CustomerOrderHistory::COOKIE)->getValue())
            ->get(route('orders.customer.mine'))->assertOk()->assertSee($order->code);
    }

    private function staffPage(OnlineOrder $order): TestResponse
    {
        return $this->get(route('admin.orders.show', $order))->assertOk();
    }
}
