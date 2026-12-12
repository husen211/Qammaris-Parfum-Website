<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\CartBackup;
use App\Support\PaymentMethods;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * UI-FIT-01 (audit 2026-12-12, WEB-16): a checkout left open past the session ends in 419 on "Pesan". The customer goes
 * back to the checkout with what they typed instead of the 419 page, and the cart (kept in the session) comes back
 * from a small backup cookie of variant ids and quantities.
 */
class CheckoutSessionExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        foreach (['checkout-min', 'shipping-quote-min', 'shipping-area-min'] as $limit) {
            RateLimiter::clear($limit.'|127.0.0.1');
        }
        config(['orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true]);
    }

    private function variant(string $name, int $price = 425000, array $product = []): ProductVariant
    {
        $brand = Brand::firstOrCreate(['name' => 'Brand Sintetis'], ['is_active' => true]);
        $category = Category::firstOrCreate(['name' => 'EDP']);
        $made = Product::create(array_replace([
            'brand_id' => $brand->id, 'category_id' => $category->id, 'name' => $name, 'description' => 'Sintetis.',
            'base_price' => $price, 'gender' => 'Unisex', 'is_active' => true,
            'availability_status' => 'available', 'availability_source' => 'qammaris_app',
        ], $product));

        return ProductVariant::create(['product_id' => $made->id, 'volume' => 50, 'price' => $price, 'sku' => 'FIT-'.uniqid(), 'stock' => 5, 'is_active' => true]);
    }

    /** The session ended: the browser comes back with no session data, only its other cookies. */
    private function expireSession(): void
    {
        $this->app['session']->driver()->flush();
    }

    private function postExpired(array $data, array $headers = ['Sec-Fetch-Site' => 'same-origin'])
    {
        // Outside unit-test mode the CSRF check runs; the stale page posts no valid token.
        $this->app['env'] = 'local';

        return $this->post(route('cart.checkout'), $data + ['_token' => 'token-lama'], $headers);
    }

    private function form(): array
    {
        return ['customer_name' => 'Pembeli Sintetis', 'customer_phone' => '080000000101', 'delivery' => 'pickup',
            'packaging' => 'paperbag', 'payment_preference' => 'transfer', 'checkout_quote' => 'lama', 'checkout_key' => 'lama'];
    }

    public function test_adding_to_the_cart_keeps_a_backup_of_ids_and_quantities_only(): void
    {
        $variant = $this->variant('Oud Sintetis');

        $response = $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertOk();

        $response->assertCookie(CartBackup::COOKIE, json_encode([$variant->id => 2]));
        $cookie = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === CartBackup::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(now()->addDays(6)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_a_new_session_gets_the_cart_back_from_the_backup(): void
    {
        $kept = $this->variant('Oud Sintetis', 799000);
        $archived = $this->variant('Musk Sintetis', 200000, ['is_active' => false]);
        $this->expireSession();

        $page = $this->withCookie(CartBackup::COOKIE, json_encode([$kept->id => 2, $archived->id => 1, 'x' => 3, 999999 => 500]))
            ->get(route('cart.index'))->assertOk();

        $page->assertSee('Oud Sintetis')->assertDontSee('Musk Sintetis');
        $this->assertSame([$kept->id => 2], CartBackup::compact(session('cart')));
        $this->assertSame(2, cart_count());
        // The backup now matches the cart again (the line that can no longer be bought is gone).
        $page->assertCookie(CartBackup::COOKIE, json_encode([$kept->id => 2]));
    }

    public function test_a_broken_backup_is_ignored_and_removed(): void
    {
        $this->expireSession();

        $response = $this->withCookie(CartBackup::COOKIE, 'bukan-json')->get(route('cart.index'))->assertOk();

        $this->assertNull(session('cart'));
        $response->assertCookieExpired(CartBackup::COOKIE);
    }

    public function test_emptying_the_cart_also_clears_the_backup(): void
    {
        $variant = $this->variant('Oud Sintetis');
        $this->postJson(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])->assertOk();

        // The drawer's fetch sends the page's cookies (JSON test requests only do with credentials).
        $response = $this->withCredentials()->withCookie(CartBackup::COOKIE, json_encode([$variant->id => 1]))
            ->deleteJson(route('cart.remove', $variant->id))->assertOk();
        $response->assertCookieExpired(CartBackup::COOKIE);

        // The emptied cart does not come back on the next page.
        $this->get(route('cart.index'))->assertOk()->assertDontSee('Oud Sintetis');
    }

    public function test_pesan_after_the_session_ended_returns_to_the_checkout_with_the_typed_data(): void
    {
        $variant = $this->variant('Oud Sintetis');
        $this->expireSession();

        $response = $this->withCookie(CartBackup::COOKIE, json_encode([$variant->id => 2]))->postExpired($this->form());

        $response->assertRedirect(route('cart.checkout.show'))->assertSessionHas('error', 'Sesi habis. Periksa pesanan, lalu tekan lagi.');
        $response->assertSessionHasInput('customer_name', 'Pembeli Sintetis');
        $response->assertSessionHasInput('payment_preference', 'transfer');
        foreach (['_token', 'checkout_quote', 'checkout_key'] as $field) {
            $this->assertArrayNotHasKey($field, session('_old_input'));
        }
        $this->assertSame(0, OnlineOrder::count());

        // The checkout opens with the cart from the backup, the typed name and the one-line notice.
        $this->app['env'] = 'testing';
        $page = $this->withCookie(CartBackup::COOKIE, json_encode([$variant->id => 2]))->get(route('cart.checkout.show'))->assertOk();
        $page->assertSee('Oud Sintetis')->assertSee('Sesi habis. Periksa pesanan, lalu tekan lagi.')->assertSee('value="Pembeli Sintetis"', false);
    }

    public function test_a_post_from_another_site_is_redirected_without_the_typed_data(): void
    {
        $variant = $this->variant('Oud Sintetis');
        $this->expireSession();

        $this->withCookie(CartBackup::COOKIE, json_encode([$variant->id => 1]))
            ->postExpired($this->form(), ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://situs-lain.example'])
            ->assertRedirect(route('cart.checkout.show'))->assertSessionMissing('_old_input');

        // A browser without Sec-Fetch-Site still counts as this site when its Origin is this host.
        $this->postExpired($this->form(), ['Origin' => url('/')])
            ->assertRedirect(route('cart.checkout.show'))->assertSessionHasInput('customer_name', 'Pembeli Sintetis');
    }

    public function test_a_placed_order_clears_the_backup_and_the_cart_does_not_come_back(): void
    {
        $variant = $this->variant('Oud Sintetis', 150000);
        $this->withCookie(CartBackup::COOKIE, json_encode([$variant->id => 1]))
            ->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]]])
            ->get(route('cart.checkout.show'))->assertOk();

        $response = $this->post(route('cart.checkout'), ['customer_name' => 'Pembeli Sintetis', 'customer_phone' => '080000000101',
            'delivery' => 'pickup', 'packaging' => 'paperbag', 'payment_preference' => PaymentMethods::available()[0],
            'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key')]);

        $response->assertSessionHasNoErrors();
        $order = OnlineOrder::sole();
        $response->assertRedirect(route('orders.customer.show', $order->customer_token_encrypted));
        $response->assertCookieExpired(CartBackup::COOKIE);

        // The browser dropped the cookie; later, with the session gone, the cart stays empty.
        $this->defaultCookies = [];
        $this->expireSession();
        $this->get(route('cart.index'))->assertOk()->assertDontSee('Oud Sintetis');
        $this->assertNull(session('cart'));
        $this->postExpired($this->form())->assertRedirect(route('cart.index'));
        $this->assertSame(1, OnlineOrder::count());
    }

    public function test_the_backup_holds_at_most_fifty_lines_and_is_not_rewritten_on_every_page(): void
    {
        $cart = [];
        foreach (range(1, 60) as $id) {
            $cart[$id] = ['variant_id' => $id, 'quantity' => 1];
        }
        $kept = CartBackup::compact($cart);
        $this->assertCount(50, $kept);
        $this->assertSame(range(1, 50), array_keys($kept));

        $this->withSession(['cart' => $cart])->withCookie(CartBackup::COOKIE, json_encode($kept))
            ->get(route('products.index'))->assertOk()->assertCookieMissing(CartBackup::COOKIE);
    }

    public function test_pesan_with_only_a_new_token_keeps_the_session_cart(): void
    {
        $variant = $this->variant('Oud Sintetis');
        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]]]);

        $this->postExpired($this->form())->assertRedirect(route('cart.checkout.show'));

        $this->assertSame([$variant->id => 1], CartBackup::compact(session('cart')));
    }

    public function test_pesan_with_no_cart_left_goes_to_the_cart_page(): void
    {
        $this->expireSession();

        $this->postExpired($this->form())->assertRedirect(route('cart.index'))
            ->assertSessionHas('error', 'Sesi habis dan keranjang kosong. Pilih produk lagi.');
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_a_script_request_still_gets_a_plain_419(): void
    {
        $this->app['env'] = 'local';

        $this->postJson(route('cart.checkout.shipping'), ['_token' => 'token-lama'])->assertStatus(419);
        $this->post(route('cart.checkout'), ['_token' => 'token-lama'], ['Accept' => 'application/json'])->assertStatus(419);
    }
}
