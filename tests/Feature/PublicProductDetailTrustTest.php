<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicProductDetailTrustTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        // ORD-04: connected labels say plain "Tersedia" only while the App feed is fresh.
        DB::table('qammaris_app_sync_states')->where('id', 'products')->update(['last_synced_at' => now(), 'last_error' => null]);

        $this->withoutVite();
        Storage::fake('public');
        config(['media.product_disk' => 'public']);

        $this->brand = Brand::create([
            'name' => 'Maison Detail',
            'is_active' => true,
        ]);
        $this->category = Category::create([
            'name' => 'Eau de Parfum',
            'is_active' => true,
        ]);
    }

    public function test_detail_presents_one_active_offer_and_effective_availability_without_variant_selector(): void
    {
        $product = $this->createProduct('Trusted Detail', [
            'base_price' => 999999,
            'compare_at_price' => 500000,
            'availability_status' => Product::AVAILABILITY_AVAILABLE,
            'availability_checked_at' => now()->subHour(),
        ]);
        $offer = $this->createOffer($product, volume: 75, price: 425000, stock: 4);

        $response = $this->get(route('products.show', [
            'product' => $product,
            'search' => 'Trusted',
            'sort' => 'popular',
            'page' => 2,
            'ignored' => 'drop-me',
        ]));

        $response->assertOk()
            ->assertSee('75 ml')
            ->assertSee('Rp 425.000')
            ->assertSee('Rp 500.000')
            ->assertSee('Tersedia · dicek')
            ->assertSee('Pemeriksaan terakhir')
            ->assertSee('data-detail-availability="available"', false)
            ->assertSee('data-variant-id="'.$offer->id.'"', false)
            ->assertSee('data-catalog-return', false)
            ->assertDontSee('Kembali ke hasil')
            ->assertSee(route('products.index', [
                'search' => 'Trusted',
                'sort' => 'popular',
                'page' => 2,
            ]))
            ->assertDontSee('Rp 999.999')
            ->assertDontSee('Select Size')
            ->assertDontSee('In Stock')
            ->assertDontSee('ignored');

        $this->assertSame(1, substr_count($response->getContent(), '<h1'));
    }

    public function test_detail_without_offer_or_image_uses_neutral_local_states_and_disables_cart_action(): void
    {
        $product = $this->createProduct('Incomplete Detail', [
            'base_price' => 765432,
            'description' => null,
            'availability_status' => Product::AVAILABILITY_UNKNOWN,
        ]);

        $response = $this->get(route('products.show', $product));

        $response->assertOk()
            ->assertSee('Data sedang dilengkapi')
            ->assertSee('Ukuran dan harga belum tersedia untuk ditampilkan.')
            ->assertSee('Data produk belum lengkap')
            ->assertSee('Foto sedang dilengkapi')
            ->assertDontSee('data-gallery-step', false)
            ->assertSee('Deskripsi sedang dilengkapi.')
            ->assertSee('Informasi notes sedang dilengkapi.')
            ->assertSee('Konfirmasi stok')
            ->assertSee(asset('images/product-placeholder.svg'), false)
            ->assertDontSee('Rp 765.432')
            ->assertDontSee('<button type="button" data-add-to-cart', false)
            ->assertDontSee('placehold.co', false);
    }

    public function test_detail_maps_stale_available_to_unknown_and_keeps_sold_out_discoverable(): void
    {
        $stale = $this->createProduct('Stale Detail', [
            'availability_status' => Product::AVAILABILITY_AVAILABLE,
            'availability_checked_at' => now()->subHours(37),
        ]);
        $soldOut = $this->createProduct('Sold Out Detail', [
            'availability_status' => Product::AVAILABILITY_SOLD_OUT,
            'availability_checked_at' => now()->subDay(),
        ]);
        $this->createOffer($stale);
        $this->createOffer($soldOut);

        $this->get(route('products.show', $stale))
            ->assertOk()
            ->assertSee('data-detail-availability="unknown"', false)
            ->assertSee('Konfirmasi stok')
            ->assertDontSee('Pemeriksaan terakhir');

        $this->get(route('products.show', $soldOut))
            ->assertOk()
            ->assertSee('data-detail-availability="sold_out"', false)
            ->assertSee('Sold out')
            ->assertSee('Tanya restock via WhatsApp')
            ->assertDontSee('Tambah ke keranjang')
            ->assertDontSee('<button type="button" data-add-to-cart', false);
    }

    public function test_gallery_renders_each_image_once_as_a_thumbnail_with_accessible_selected_state(): void
    {
        $product = $this->createProduct('Gallery Detail');
        $this->createOffer($product);
        Storage::disk('public')->put('products/primary.jpg', 'primary');
        Storage::disk('public')->put('products/second.jpg', 'second');

        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/second.jpg',
            'is_primary' => false,
            'sort_order' => 2,
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/primary.jpg',
            'is_primary' => true,
            'sort_order' => 1,
        ]);

        $response = $this->get(route('products.show', $product));
        $html = $response->getContent();

        $response->assertOk()
            ->assertSee('aria-label="Pilihan foto produk"', false)
            ->assertSee('aria-pressed="true"', false)
            ->assertSee('aria-pressed="false"', false)
            ->assertSee('aria-label="Foto sebelumnya" disabled', false)
            ->assertSee('aria-label="Foto berikutnya"', false)
            ->assertSee('justify-center', false);

        $this->assertSame(2, substr_count($html, '<button type="button" data-gallery-thumbnail'));
        $this->assertSame(1, substr_count($html, 'aria-pressed="true"'));
        $this->assertMatchesRegularExpression('/id="mainImage"[\s\S]*?class="(?![^"]*p-8)[^"]*object-contain[^"]*"/', $html);
    }

    public function test_mobile_detail_places_a_compact_gallery_before_the_product_summary(): void
    {
        $product = $this->createProduct('Media First Detail');
        $this->createOffer($product);

        $response = $this->get(route('products.show', $product));
        $html = $response->getContent();

        $response->assertOk()
            ->assertSee('class="order-1 min-w-0" aria-label="Galeri Media First Detail" data-product-gallery', false)
            ->assertSee('max-w-[15rem]', false)
            ->assertSee('lg:max-w-sm', false)
            ->assertSee('aspect-[4/5]', false)
            ->assertSee('object-contain', false)
            ->assertSee('p-8', false)
            ->assertSee('lg:p-12', false)
            ->assertDontSee('lg:object-cover', false)
            ->assertSee('class="order-2 min-w-0 lg:sticky lg:top-28" aria-labelledby="product-title"', false);

        $galleryPosition = strpos($html, '<section class="order-1 min-w-0"');
        $summaryPosition = strpos($html, '<section class="order-2 min-w-0 lg:sticky lg:top-28"');

        $this->assertNotFalse($galleryPosition);
        $this->assertNotFalse($summaryPosition);
        $this->assertLessThan($summaryPosition, $galleryPosition);
    }

    public function test_notes_render_only_nonempty_groups_and_escape_imported_content(): void
    {
        $product = $this->createProduct('Notes Detail', [
            'fragrance_notes' => [
                'top' => ['Bergamot', '<script>notesAttack()</script>'],
                'middle' => [],
                'base' => ['Musk'],
            ],
        ]);
        $this->createOffer($product);

        $response = $this->get(route('products.show', $product));

        $response->assertOk()
            ->assertSee('Top notes')
            ->assertSee('Base notes')
            ->assertDontSee('Middle notes')
            ->assertSee('&lt;script&gt;notesAttack()&lt;/script&gt;', false)
            ->assertDontSee('<script>notesAttack()</script>', false);
    }

    public function test_related_products_reuse_card_trust_layer_and_preserve_detail_context(): void
    {
        $product = $this->createProduct('Main Detail');
        $this->createOffer($product, price: 300000);
        $related = $this->createProduct('Related Detail', ['base_price' => 888888]);
        $this->createOffer($related, volume: 50, price: 225000);

        $response = $this->get(route('products.show', [
            'product' => $product,
            'search' => 'Detail',
            'page' => 2,
        ]));

        $response->assertOk()
            ->assertSee('Produk terkait')
            ->assertSee('Related Detail')
            ->assertSee('50 ml')
            ->assertSee('Rp 225.000')
            ->assertSee(route('products.show', [
                'product' => $related,
                'search' => 'Detail',
                'page' => 2,
            ]))
            ->assertDontSee('Rp 888.888')
            ->assertDontSee('placehold.co', false);

        $section = $this->relatedSection($response->getContent());
        $this->assertSame(1, substr_count($section, '<article'));
        $this->assertSame(1, substr_count($section, 'aria-label="Lihat detail'));
        $this->assertStringContainsString('<h3', $section);
        $this->assertStringContainsString('data-catalog-product="'.$related->id.'"', $section);
        $this->assertStringContainsString('loading="lazy"', $section);
        $this->assertStringContainsString('width="480" height="480"', $section);
        $this->assertStringContainsString('Foto sedang dilengkapi', $section);
        $this->assertStringNotContainsString('<button', $section);
        $this->assertStringNotContainsString('fetchpriority="high"', $section);
    }

    public function test_related_card_keeps_primary_media_offer_and_escaped_long_name_with_image_recovery(): void
    {
        $product = $this->createProduct('Main Media Detail');
        $this->createOffer($product);
        $related = $this->createProduct('Related long bottle and packaging name <script>attack()</script>', [
            'is_best_seller' => true,
            'base_price' => 999999,
        ]);
        $this->createOffer($related, volume: 30, price: 175000);
        Storage::disk('public')->put('products/related-primary.jpg', 'primary');
        ProductImage::create([
            'product_id' => $related->id,
            'image_path' => 'products/related-primary.jpg',
            'is_primary' => true,
            'sort_order' => 1,
        ]);

        $response = $this->get(route('products.show', $product))->assertOk();
        $section = $this->relatedSection($response->getContent());

        $this->assertStringContainsString($related->primaryImage->image_url, $section);
        $this->assertStringContainsString('data-catalog-image', $section);
        $this->assertStringContainsString('data-fallback-src="'.asset('images/product-placeholder.svg').'"', $section);
        $this->assertMatchesRegularExpression('/data-image-fallback\s+hidden/', $section);
        $this->assertStringContainsString(e($related->name), $section);
        $this->assertStringNotContainsString('<script>attack()</script>', $section);
        $this->assertStringContainsString('Terlaris', $section);
        $this->assertStringContainsString('30 ml', $section);
        $this->assertStringContainsString('Rp 175.000', $section);
        $this->assertStringNotContainsString('Rp 999.999', $section);
    }

    public function test_related_cards_keep_source_aware_stock_labels_and_exclude_hidden_or_draft_products(): void
    {
        $product = $this->createProduct('Main Source Detail');
        $this->createOffer($product);
        foreach ([Product::AVAILABILITY_AVAILABLE, Product::AVAILABILITY_SOLD_OUT, Product::AVAILABILITY_UNKNOWN] as $status) {
            $related = $this->createProduct('App Related '.$status, [
                'availability_source' => 'qammaris_app',
                'availability_status' => $status,
                'availability_checked_at' => now()->subDays(14),
            ]);
            if ($status === Product::AVAILABILITY_SOLD_OUT) {
                $related->forceFill(['availability_restock_eta' => now()->addWeek()->toDateString()])->save();
            }
            $this->createOffer($related);
        }
        $this->createProduct('Legacy Related', [
            'availability_status' => Product::AVAILABILITY_AVAILABLE,
            'availability_checked_at' => now()->subHours(37),
        ]);
        $this->createProduct('Draft Related', ['publication_status' => Product::PUBLICATION_DRAFT]);
        $hidden = $this->createProduct('Hidden App Related');
        $hidden->forceFill(['qammaris_app_hidden' => true])->save();

        $response = $this->get(route('products.show', $product))->assertOk();
        $section = $this->relatedSection($response->getContent());

        $this->assertSame(4, substr_count($section, '<article'));
        $this->assertStringContainsString('>Tersedia<', $section);
        $this->assertStringContainsString('Habis · Restok segera', $section);
        $this->assertStringContainsString('Tanyakan ketersediaan', $section);
        $this->assertStringContainsString('Konfirmasi stok', $section);
        $this->assertStringContainsString('Data sedang dilengkapi', $section);
        $this->assertStringNotContainsString('Draft Related', $section);
        $this->assertStringNotContainsString('Hidden App Related', $section);
        $this->assertStringNotContainsString('Pemeriksaan terakhir', $section);
    }

    public function test_app_linked_product_states_the_store_stock_and_links_the_store(): void
    {
        $available = $this->createProduct('Store Shelf Detail', [
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_AVAILABLE,
        ]);
        $soldOut = $this->createProduct('Store Empty Detail', [
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_SOLD_OUT,
        ]);
        $this->createOffer($available);
        $this->createOffer($soldOut);

        $this->get(route('products.show', $available))->assertOk()
            ->assertSee('data-detail-store="Tersedia"', false)
            ->assertSeeInOrder(['Tersedia juga di', 'href="'.route('store.location').'"', 'toko Qammaris Palu'], false);
        $this->get(route('products.show', $soldOut))->assertOk()
            ->assertSee('data-detail-store="Habis"', false)
            ->assertSee('Habis juga di');
    }

    public function test_store_stock_line_is_only_shown_where_the_status_is_the_store_shelf(): void
    {
        $manual = $this->createProduct('Manual Shelf Detail', [
            'availability_status' => Product::AVAILABILITY_AVAILABLE, 'availability_checked_at' => now(),
        ]);
        $tester = $this->createProduct('Tester Shelf Detail', [
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_AVAILABLE,
        ]);
        $unknown = $this->createProduct('Unknown Shelf Detail', [
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_UNKNOWN,
        ]);
        foreach ([$manual, $tester, $unknown] as $product) {
            $this->createOffer($product);
            $this->get(route('products.show', $product))->assertOk()->assertDontSee('data-detail-store', false);
        }
    }

    public function test_store_stock_line_stays_while_the_app_feed_is_stale_like_the_google_file(): void
    {
        $stale = $this->createProduct('Stale Shelf Detail', [
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_AVAILABLE,
        ]);
        $this->createOffer($stale);

        DB::table('qammaris_app_sync_states')->where('id', 'products')->update(['last_synced_at' => now()->subDay()]);
        $this->get(route('products.show', $stale))->assertOk()
            ->assertSee('Tersedia · stok belum diperbarui')
            ->assertSee('data-detail-store="Tersedia"', false);
    }

    public function test_related_section_is_absent_when_no_other_visible_same_brand_product_exists(): void
    {
        $product = $this->createProduct('Only Visible Detail');
        $this->createOffer($product);
        $this->createProduct('Draft Same Brand', ['publication_status' => Product::PUBLICATION_DRAFT]);
        $otherBrand = Brand::create(['name' => 'Other Brand', 'is_active' => true]);
        $this->createProduct('Visible Other Brand', ['brand_id' => $otherBrand->id]);

        $this->get(route('products.show', $product))->assertOk()
            ->assertDontSee('aria-labelledby="related-title"', false);
    }

    /** UI-AUDIT-03: the phone bar exists only where the page itself offers the add button. */
    public function test_phone_add_bar_shows_only_for_a_product_that_can_be_added(): void
    {
        $available = $this->createProduct('Bar Available Detail', [
            'availability_status' => Product::AVAILABILITY_AVAILABLE,
            'availability_checked_at' => now()->subHour(),
        ]);
        $soldOut = $this->createProduct('Bar Sold Out Detail', [
            'availability_status' => Product::AVAILABILITY_SOLD_OUT,
            'availability_checked_at' => now()->subHour(),
        ]);
        $stale = $this->createProduct('Bar Stale Detail', [
            'availability_status' => Product::AVAILABILITY_AVAILABLE,
            'availability_checked_at' => now()->subHours(37),
        ]);
        $this->createOffer($available, price: 425000);
        $this->createOffer($soldOut);
        $this->createOffer($stale);
        $withoutOffer = $this->createProduct('Bar No Offer Detail');

        $html = $this->get(route('products.show', $available))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<div data-sticky-cart hidden class="[^"]*\blg:hidden\b[^"]*">(.*?)<\/button>/s', $html, $bar));
        $this->assertStringContainsString('Bar Available Detail', $bar[1]);
        $this->assertStringContainsString('Rp 425.000', $bar[1]);
        $this->assertStringContainsString('<button type="button" data-sticky-cart-button', $bar[1]);

        foreach ([$soldOut, $stale, $withoutOffer] as $product) {
            $this->get(route('products.show', $product))->assertOk()->assertDontSee('data-sticky-cart', false);
        }
    }

    public function test_section_titles_stand_without_a_repeating_label_above_them(): void
    {
        $product = $this->createProduct('Plain Titles Detail', [
            'fragrance_notes' => ['top' => ['Bergamot']],
        ]);
        $this->createOffer($product);
        $this->createOffer($this->createProduct('Plain Titles Related'));

        $html = $this->get(route('products.show', $product))->assertOk()
            ->assertSee('<h2 id="description-title" class="font-mayluxa', false)
            ->assertSee('<h2 id="notes-title" class="font-mayluxa', false)
            ->assertSee('<h2 id="related-title" class="font-mayluxa', false)
            ->assertDontSee('Tentang parfum')
            ->assertDontSee('Karakter aroma')
            ->assertDontSee('Dari brand yang sama')
            ->getContent();

        $this->assertSame(0, preg_match('/<p[^>]*text-brand-gold[^>]*>/', $html));
    }

    private function relatedSection(string $html): string
    {
        $this->assertSame(1, preg_match('/<section[^>]*aria-labelledby="related-title"[^>]*>(.*?)<\/section>/s', $html, $matches));

        return $matches[1];
    }

    private function createProduct(string $name, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'brand_id' => $this->brand->id,
            'category_id' => $this->category->id,
            'name' => $name,
            'description' => 'Deskripsi '.$name,
            'base_price' => 100000,
            'gender' => 'Unisex',
            'is_best_seller' => false,
            'is_active' => true,
            'publication_status' => Product::PUBLICATION_PUBLISHED,
            'published_at' => now(),
            'availability_status' => Product::AVAILABILITY_UNKNOWN,
            'view_count' => 0,
        ], $overrides));
    }

    private function createOffer(
        Product $product,
        int $volume = 100,
        int $price = 250000,
        int $stock = 1,
    ): ProductVariant {
        return ProductVariant::create([
            'product_id' => $product->id,
            'volume' => $volume,
            'price' => $price,
            'sku' => null,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }
}
