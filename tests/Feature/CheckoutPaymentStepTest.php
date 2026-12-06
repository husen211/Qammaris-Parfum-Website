<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreInfo;
use App\Models\StorePaymentAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ORD-32 (Owner 2026-12-07): the checkout has two steps on one page, 1 Pengiriman and 2 Pembayaran. The order is made
 * only by "Bayar" with a way to pay the store offers now; the order page then shows that way alone and lets the
 * customer switch it while unpaid.
 */
class CheckoutPaymentStepTest extends TestCase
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
        config([
            'orders.v2_enabled' => true, 'orders.website_checkout' => true, 'orders.simple_ux' => true,
            'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com',
        ]);
    }

    private function html($response): string
    {
        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    public function test_the_checkout_has_two_steps_and_nothing_is_made_before_bayar(): void
    {
        $this->account('BRI', '0123-01-000000-50-1');
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);

        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('data-checkout-step="1"', $page);
        $this->assertMatchesRegularExpression('/data-step-mark="1" data-active="true" aria-current="step".*Pengiriman/', $page);
        $this->assertMatchesRegularExpression('/data-step-mark="2" data-active="false".*Pembayaran/', $page);
        $this->assertStringContainsString('data-step-panel="2" hidden', $page);
        $this->assertStringContainsString('<span data-submit-label>Pilih pembayaran</span>', $page);
        $this->assertStringContainsString('data-label-pay="Bayar"', $page);
        // Real logos only: BRI beside "Transfer BRI"; QRIS is not offered without the store's QRIS image.
        $this->assertStringContainsString('<span class="text-base font-medium text-brand-black">Transfer BRI</span>', $page);
        $this->assertStringContainsString('data-partner-logo="bri"', $page);
        $this->assertStringNotContainsString('value="qris"', $page);
        // Nothing preselected.
        $this->assertDoesNotMatchRegularExpression('/name="payment_preference" value="[a-z]+" checked/', $page);
        $this->assertSame(0, OnlineOrder::count(), 'step 1 is on the page only');
    }

    public function test_bayar_without_a_way_to_pay_is_refused_and_reopens_on_step_2(): void
    {
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);

        $this->post(route('cart.checkout'), $this->form(['payment_preference' => null]))
            ->assertRedirect(route('cart.checkout.show'))->assertSessionHasErrors(['payment_preference' => 'Pilih metode pembayaran.']);
        $this->assertSame(0, OnlineOrder::count());
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('data-checkout-step="2"', $page);
        $this->assertStringContainsString('data-step-panel="1" hidden', $page);
        $this->assertStringContainsString('data-step-panel="2" aria-labelledby="payment-step-title"', $page);
        $this->assertStringContainsString('role="alert" class="mt-2 text-sm text-red-700" >Pilih metode pembayaran.</p>', $page);
        $this->assertStringContainsString('Pilih metode pembayaran di bawah.', $page);
        $this->assertStringContainsString('<span data-submit-label>Bayar</span>', $page);

        // An error on step 1 opens step 1, even when the way to pay is missing too.
        $this->post(route('cart.checkout'), $this->form(['payment_preference' => null, 'customer_name' => '']))->assertSessionHasErrors(['customer_name', 'payment_preference']);
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('data-checkout-step="1"', $page);
        $this->assertStringContainsString('data-step-panel="2" hidden', $page);
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_qris_is_refused_without_the_store_image_and_shown_large_once_chosen(): void
    {
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $this->post(route('cart.checkout'), $this->form(['payment_preference' => 'qris']))
            ->assertSessionHasErrors(['payment_preference' => 'Pilih metode pembayaran yang tersedia.']);
        $this->assertSame(0, OnlineOrder::count());

        $this->qris();
        $this->account('BRI', '0123-01-000000-50-1');
        $this->assertStringContainsString('value="qris"', $this->get(route('cart.checkout.show'))->getContent());
        $this->post(route('cart.checkout'), $this->form(['payment_preference' => 'qris']))->assertSessionHasNoErrors()->assertRedirect();
        $order = OnlineOrder::sole();
        $this->assertSame(['qris', 'draft', 'unpaid'], [$order->payment_preference, $order->lifecycle, $order->payment_status]);

        $page = $this->html($this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk());
        $this->assertStringContainsString('data-chosen-method="qris"', $page);
        $this->assertMatchesRegularExpression('/<img src="[^"]+" alt="QRIS Qammaris Perfumes" class="mx-auto mt-3 w-full max-w-xs[^"]*" decoding="async" data-qris-image>/', $page);
        $this->assertStringContainsString('Simpan gambar QRIS', $page);
        $this->assertStringContainsString('<input type="hidden" name="payment_preference" value="qris">', $page);
        $this->assertStringNotContainsString('0123-01-000000-50-1', $page, 'the other way is not shown');
        $this->assertStringNotContainsString('type="radio" name="payment_preference"', $page, 'no chooser once a way is chosen');
        $this->assertStringContainsString('Pakai Transfer BRI', $page);
    }

    public function test_the_order_is_made_with_transfer_and_the_page_shows_only_the_account(): void
    {
        $this->qris();
        $this->account('BRI', '0123-01-000000-50-1');
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $this->post(route('cart.checkout'), $this->form(['payment_preference' => 'transfer']))->assertSessionHasNoErrors();
        $order = OnlineOrder::sole();
        $this->assertSame('transfer', $order->payment_preference);

        $page = $this->html($this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk());
        $this->assertStringContainsString('data-chosen-method="transfer"', $page);
        $this->assertStringContainsString('Bayar lewat <strong class="text-brand-black">Transfer BRI</strong>', $page);
        $this->assertStringContainsString('0123-01-000000-50-1', $page);
        $this->assertStringContainsString('a.n. Qammaris Perfumes', $page);
        $this->assertStringContainsString('data-copy-account="012301000000501"', $page);
        $this->assertStringContainsString('Kirim bukti bayar ke WhatsApp', $page);
        $this->assertStringNotContainsString('data-qris-image', $page);
        $this->assertStringContainsString('Ganti metode pembayaran', $page);
        $this->assertStringContainsString('Pakai QRIS', $page);

        // The proof button still opens WhatsApp with the chosen way.
        $to = $this->post(route('orders.customer.pay', $order->customer_token_encrypted), ['payment_preference' => 'transfer'])->headers->get('Location');
        parse_str((string) parse_url((string) $to, PHP_URL_QUERY), $query);
        $this->assertStringContainsString('Dibayar lewat: Transfer bank', $query['text']);
    }

    public function test_ganti_saves_the_other_way_without_whatsapp_while_unpaid_and_is_refused_once_paid(): void
    {
        $this->qris();
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $this->post(route('cart.checkout'), $this->form(['payment_preference' => 'transfer']));
        $order = OnlineOrder::sole();
        $token = $order->customer_token_encrypted;

        $this->post(route('orders.customer.payment-method', $token), ['payment_preference' => 'qris'])
            ->assertRedirect(route('orders.customer.show', $token))->assertSessionHas('success', 'Cara bayar diganti ke QRIS.');
        $this->assertSame('qris', $order->fresh()->payment_preference);
        $this->assertTrue($order->events()->where('note', 'Customer memilih bayar lewat QRIS')->exists());
        $this->post(route('orders.customer.payment-method', $token), ['payment_preference' => 'tunai'])->assertSessionHasErrors('payment_preference');

        $order->fresh()->forceFill(['payment_status' => 'paid'])->saveQuietly();
        $this->post(route('orders.customer.payment-method', $token), ['payment_preference' => 'transfer'])
            ->assertSessionHas('error', 'Pembayaran untuk pesanan ini belum dibuka atau sudah selesai.');
        $this->assertSame('qris', $order->fresh()->payment_preference);
        $this->get(route('orders.customer.show', $token))->assertOk()->assertDontSee('Ganti metode pembayaran');
    }

    public function test_two_pieces_keep_the_stock_check_button_and_store_the_way_to_pay(): void
    {
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 2]);
        $page = $this->html($this->get(route('cart.checkout.show'))->assertOk());
        $this->assertStringContainsString('data-label-check="Pesan &amp; minta cek stok"', $page);
        $this->assertStringContainsString('data-needs-check="1"', $page);
        $this->assertStringContainsString('Stok dicek admin dulu. Setelah itu QRIS atau rekening muncul di halaman pesanan.', $page);

        $this->post(route('cart.checkout'), $this->form(['payment_preference' => 'transfer']))->assertSessionHasNoErrors();
        $order = OnlineOrder::sole();
        $this->assertSame(['transfer', 'draft'], [$order->payment_preference, $order->lifecycle]);
        $this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertSee('Menunggu admin cek stok')
            ->assertDontSee('Kirim bukti bayar ke WhatsApp')->assertDontSee('Ganti metode pembayaran');
    }

    public function test_an_order_without_a_way_to_pay_keeps_the_chooser(): void
    {
        $this->review([$this->variant('Oud Sintetis', 425000)->id => 1]);
        $this->post(route('cart.checkout'), $this->form(['payment_preference' => 'transfer']));
        $order = OnlineOrder::sole();
        $order->forceFill(['payment_preference' => null])->saveQuietly();

        $page = $this->html($this->get(route('orders.customer.show', $order->customer_token_encrypted))->assertOk());
        $this->assertStringContainsString('type="radio" name="payment_preference"', $page);
        $this->assertStringContainsString('Pilih cara bayar', $page);
        $this->assertStringNotContainsString('data-chosen-method', $page);
        $this->assertStringNotContainsString('Ganti metode pembayaran', $page);
    }

    private function qris(): void
    {
        Storage::fake('public');
        config(['media.product_disk' => 'public']);
        Storage::disk('public')->put('store/qris-sintetis.png', 'png');
        StoreInfo::getSetting()->forceFill(['qris_image_path' => 'store/qris-sintetis.png'])->save();
    }

    private function account(string $bank, string $number): void
    {
        StorePaymentAccount::create(['bank_name' => $bank, 'account_number' => $number, 'account_holder' => 'Qammaris Perfumes', 'created_by' => User::factory()->create()->id])
            ->forceFill(['verified_at' => now()])->save();
    }

    private function review(array $lines): void
    {
        $cart = [];
        foreach ($lines as $id => $quantity) {
            $cart[$id] = ['variant_id' => $id, 'quantity' => $quantity];
        }
        $this->withSession(['cart' => $cart])->get(route('cart.checkout.show'))->assertOk();
    }

    /** Ambil di toko: no courier, address or pin, so only the way to pay decides. */
    private function form(array $overrides = []): array
    {
        return array_filter(array_replace([
            'customer_name' => 'E2E Pembeli Sintetis', 'customer_phone' => '080000000101', 'delivery' => 'pickup', 'shipping_option' => 'pickup',
            'customer_address' => '', 'packaging' => 'paperbag', 'payment_preference' => 'transfer',
            'checkout_quote' => session('checkout_quote'), 'checkout_key' => session('checkout_key'),
        ], $overrides), fn ($value) => $value !== null);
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

        return ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => $price, 'sku' => 'ORD32-'.uniqid(), 'stock' => 5, 'is_active' => true]);
    }
}
