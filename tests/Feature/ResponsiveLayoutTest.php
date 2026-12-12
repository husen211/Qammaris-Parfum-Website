<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/**
 * UI-FIT-01 (audit 2026-12-12, WEB-11 to WEB-15): blocks inside the admin's content column follow their own width
 * (@container), not the screen, so nothing is cut off beside the sidebar on an iPad or a 1024 laptop; the checkout's
 * phone bar keeps the total on one line. The browser check is in docs/verification/ui-fit-01.
 */
class ResponsiveLayoutTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        config(['orders.v2_enabled' => true, 'orders.simple_ux' => true]);
        $this->admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
    }

    private function html($response): string
    {
        return preg_replace('/\s+/', ' ', $response->getContent());
    }

    public function test_the_order_stepper_labels_follow_the_stepper_width_and_never_truncate(): void
    {
        $page = $this->html($this->actingAs($this->admin)->get(route('admin.orders.show', $this->v2Order()))->assertOk());

        $this->assertStringContainsString('<nav aria-label="Tahap pesanan" class="@container ', $page);
        $this->assertSame(5, substr_count($page, 'text-balance break-words @sm:block'));
        $this->assertSame(5, substr_count($page, '><span class="line-clamp-2">'));
        $this->assertStringContainsString('<p class="mt-2 text-center text-sm text-gray-700 @sm:hidden" aria-hidden="true">', $page);
        $this->assertStringNotContainsString('truncate text-xs sm:block', $page);
    }

    public function test_the_order_list_header_wraps_its_buttons_and_drops_the_explanation(): void
    {
        $page = $this->html($this->actingAs($this->admin)->get(route('admin.orders.index'))->assertOk());

        $this->assertStringContainsString('<div class="@container"> <div class="flex flex-col gap-4 @3xl:flex-row @3xl:items-end @3xl:justify-between" data-orders-header>', $page);
        $this->assertStringContainsString('whitespace-nowrap rounded-lg bg-black px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-gray-800 @md:w-auto">+ Buat pesanan</a>', $page);
        $this->assertStringNotContainsString('Pesanan dari WhatsApp: link data customer', $page);
        $this->assertStringNotContainsString('sm:flex-row sm:items-end sm:justify-between', $page);
    }

    public function test_the_product_table_needs_a_wide_list_and_keeps_the_actions_otherwise(): void
    {
        $brand = Brand::create(['name' => 'Brand Sintetis', 'is_active' => true]);
        $category = Category::create(['name' => 'EDP']);
        $product = Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'name' => 'Oud Sintetis', 'description' => 'Sintetis.',
            'base_price' => 425000, 'gender' => 'Unisex', 'is_active' => true]);
        ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => 425000, 'sku' => 'FIT-1', 'stock' => 1, 'is_active' => true]);

        $page = $this->html($this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk());

        $this->assertStringContainsString('<div class="@container bg-white border border-gray-200 rounded-lg shadow-sm overflow-hidden" data-product-list> <div class="overflow-x-auto">', $page);
        $this->assertStringContainsString('<thead class="hidden @4xl:table-header-group">', $page);
        $this->assertStringContainsString('<div class="mt-3 space-y-3 @4xl:hidden">', $page);
        $this->assertSame(4, substr_count($page, '@4xl:table-cell'));
        $this->assertStringNotContainsString('md:table-cell', str_replace('@4xl:table-cell', '', $page));
        $this->assertStringNotContainsString('md:table-header-group', str_replace('@4xl:table-header-group', '', $page));
    }

    public function test_the_customer_page_never_grows_past_a_phone_screen(): void
    {
        $customer = Customer::create(['name' => 'Pelanggan Sintetis', 'phone' => '6281200003131', 'created_by' => $this->admin->id]);

        $page = $this->html($this->actingAs($this->admin)->get(route('admin.customers.show', $customer))->assertOk());

        $this->assertStringContainsString('<div class="@container"> <div class="grid grid-cols-[minmax(0,1fr)] gap-6 @4xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] @4xl:items-start" data-customer-columns>', $page);
        $this->assertStringNotContainsString('lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]', $page);
    }

    public function test_the_checkout_bar_keeps_the_total_on_one_line_with_a_short_phone_label(): void
    {
        config(['orders.website_checkout' => true, 'orders.shipping_quotes.enabled' => true,
            'services.biteship.key' => 'biteship_test.synthetic', 'services.biteship.base_url' => 'https://api.biteship.com']);
        $brand = Brand::create(['name' => 'Brand Sintetis', 'is_active' => true]);
        $category = Category::create(['name' => 'EDP']);
        $product = Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'name' => 'Oud Sintetis', 'description' => 'Sintetis.',
            'base_price' => 799000, 'gender' => 'Unisex', 'is_active' => true, 'availability_status' => 'available', 'availability_source' => 'qammaris_app']);
        $variant = ProductVariant::create(['product_id' => $product->id, 'volume' => 50, 'price' => 799000, 'sku' => 'FIT-2', 'stock' => 5, 'is_active' => true]);

        $page = $this->html($this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 2]]])
            ->get(route('cart.checkout.show'))->assertOk());

        $this->assertStringContainsString('<span class="whitespace-nowrap tabular-nums" data-bar-total>Rp 1.598.000</span>', $page);
        $this->assertStringContainsString('shrink-0 whitespace-nowrap text-center tracking-wider lg:tracking-widest', $page);
        $this->assertStringNotContainsString('max-w-[58%]', $page);
        // Step 1 label is short already; the full label sits from lg, the phone bar shows the short form.
        $this->assertStringContainsString('<span class="hidden lg:inline"><span data-submit-label>Pilih pembayaran</span></span><span class="lg:hidden" data-submit-label-short>Pilih pembayaran</span>', $page);
        $this->assertStringContainsString('data-label-check="Pesan &amp; minta cek stok"', $page);
        // @json escapes "&" as a unicode escape; the short labels reach the page script.
        $this->assertStringContainsString('const shortOrderLabels = {"Pesan '.chr(92).'u0026 minta cek stok":"Pesan",', $page);
    }
}
