<?php

namespace Tests\Feature;

use App\Console\Commands\GenerateMetaCatalogFeed;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\ProductCatalogImages;
use App\Support\MetaCatalogFeed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** CAT-META-01 (Owner 2026-12-17): WhatsApp Business catalog filled from the Website through a Meta feed. */
class MetaCatalogFeedTest extends TestCase
{
    use RefreshDatabase;

    private const DISK = 'meta-catalog-test';

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        config(['media.product_disk' => self::DISK]);
        Storage::fake(self::DISK);
        Storage::fake(GenerateMetaCatalogFeed::DISK);
        $this->brand = Brand::create(['name' => 'mykonos', 'slug' => 'mykonos', 'is_active' => true]);
    }

    public function test_feed_lists_sellable_products_with_page_price_availability_and_jpeg_photo(): void
    {
        $category = Category::create(['name' => 'Extrait de Parfum', 'is_active' => true]);
        $pink = $this->product('Pink Drops 50ml', [
            'category_id' => $category->id, 'gender' => 'Wanita',
            'description' => "Strawberry milk.\r\n\r\n\r\nNo. BPOM : NA18240605702",
            'fragrance_notes' => ['top' => ['Strawberry', 'Almond'], 'middle' => ['Milk'], 'base' => []],
        ], price: 189000, volume: 50);
        $sale = $this->product('Reflection 100ml', ['compare_at_price' => 550000, 'gender' => 'Unisex'], price: 415000);
        $habis = $this->product('Inception 100ml', ['availability_status' => Product::AVAILABILITY_SOLD_OUT, 'gender' => 'Pria']);
        $ask = $this->product('Dreamscape 100ml', ['availability_status' => Product::AVAILABILITY_UNKNOWN]);
        $this->product('Mayfair 50 ml', ['compare_at_price' => 100000], price: 245000);

        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->expectsOutput('Catalog feed: 5 products.')->assertSuccessful();
        // Production headers (outside production every response is "noindex, nofollow").
        $this->app['env'] = 'production';
        $response = $this->get('/feeds/meta-catalog.csv')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertCookieMissing(config('session.cookie'));
        $this->app['env'] = 'testing';
        $rows = $this->parse($response->getContent());

        $this->assertSame(MetaCatalogFeed::COLUMNS, array_keys($rows[0]));
        $this->assertSame(['Pink Drops 50ml', 'Reflection 100ml', 'Inception 100ml', 'Dreamscape 100ml', 'Mayfair 50 ml'], array_column($rows, 'title'));
        $this->assertSame([
            'id' => (string) $pink->id,
            'title' => 'Pink Drops 50ml',
            'description' => "Mykonos, 50 ml.\n\nStrawberry milk.\n\nNo. BPOM : NA18240605702\n\nTop notes: Strawberry, Almond\nMiddle notes: Milk",
            'availability' => 'in stock',
            'condition' => 'new',
            'price' => '189000 IDR',
            'sale_price' => '',
            'link' => route('products.show', $pink->slug),
            'image_link' => app(ProductCatalogImages::class)->url('products/pink-drops-50ml.webp'),
            'brand' => 'Mykonos',
            'gender' => 'female',
            'size' => '50 ml',
            'product_type' => 'Extrait de Parfum',
            'google_product_category' => 'Health & Beauty > Personal Care > Cosmetics > Perfume & Cologne',
        ], $rows[0]);
        $this->assertStringEndsWith('/product-catalog/pink-drops-50ml.webp.jpg', $rows[0]['image_link']);
        // A higher compare price becomes the regular price and the page price the sale price; a lower one is ignored.
        $this->assertSame(['550000 IDR', '415000 IDR', 'unisex'], [$rows[1]['price'], $rows[1]['sale_price'], $rows[1]['gender']]);
        $this->assertSame(['245000 IDR', ''], [$rows[4]['price'], $rows[4]['sale_price']]);
        // Habis stays listed as out of stock; "Tanyakan ketersediaan" claims no stock either.
        $this->assertSame([(string) $habis->id, 'out of stock', 'male'], [$rows[2]['id'], $rows[2]['availability'], $rows[2]['gender']]);
        $this->assertSame([(string) $ask->id, 'out of stock', ''], [$rows[3]['id'], $rows[3]['availability'], $rows[3]['gender']]);
        $this->assertSame((string) $sale->id, $rows[1]['id']);
    }

    public function test_google_merchant_file_lists_the_same_products_tab_delimited(): void
    {
        $this->product('Pink Drops 50ml', ['description' => "Strawberry \"milk\".\n\nNotes\there", 'compare_at_price' => 200000], price: 189000, volume: 50);
        $this->product('Inception 100ml', ['availability_status' => Product::AVAILABILITY_SOLD_OUT]);
        $this->product(str_repeat('Panjang ', 25).'100ml');
        $this->product('Tester Khamrah 100ml');

        $this->get('/feeds/google-merchant.txt')->assertStatus(503)->assertHeader('Retry-After', '600');
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->app['env'] = 'production';
        $response = $this->get('/feeds/google-merchant.txt')->assertOk()
            ->assertHeader('Content-Type', 'text/tab-separated-values; charset=UTF-8')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertCookieMissing(config('session.cookie'));
        $this->app['env'] = 'testing';
        $google = $this->parse($response->getContent(), "\t");
        $meta = $this->parse($this->get('/feeds/meta-catalog.csv')->getContent());

        $this->assertSame(MetaCatalogFeed::GOOGLE_COLUMNS, array_keys($google[0]));
        $this->assertSame(array_column($meta, 'id'), array_column($google, 'id'));
        $this->assertCount(3, $google, 'testers stay out of Google as well');
        // Google's availability spelling, no GTIN/MPN; one line per product, only a value with a quote is quoted.
        $this->assertSame(['in_stock', 'out_of_stock', 'in_stock'], array_column($google, 'availability'));
        $this->assertSame(['no', 'no', 'no'], array_column($google, 'identifier_exists'));
        $this->assertSame('Mykonos, 50 ml. Strawberry "milk". Notes here.', $google[0]['description']);
        $this->assertCount(4, explode("\n", trim($response->getContent())));
        $this->assertStringContainsString("\tPink Drops 50ml\t", $response->getContent());
        $this->assertStringContainsString("\t\"Mykonos, 50 ml. Strawberry \"\"milk\"\". Notes here.\"\t", $response->getContent());
        foreach (['price', 'sale_price', 'link', 'image_link', 'brand', 'google_product_category'] as $column) {
            $this->assertSame($meta[0][$column], $google[0][$column], $column);
        }
        // Google allows 150 characters in a title, Meta 200.
        $this->assertSame(150, mb_strlen($google[2]['title']));
        $this->assertGreaterThan(150, mb_strlen($meta[2]['title']));
        $this->assertStringStartsWith($google[2]['title'], $meta[2]['title']);
    }

    public function test_local_inventory_file_lists_the_same_products_for_the_store(): void
    {
        config(['services.google_merchant.store_code' => '07106405677633959709']);
        $this->product('Pink Drops 50ml', ['availability_source' => 'qammaris_app']);
        $this->product('Inception 100ml', ['availability_status' => Product::AVAILABILITY_SOLD_OUT, 'availability_source' => 'qammaris_app']);
        $this->product('Online only 50ml', ['availability_source' => 'manual', 'availability_checked_at' => now()]);
        $this->product('Tester Khamrah 100ml', ['availability_source' => 'qammaris_app']);
        // CAT-GOOGLE-03: an unknown status claims nothing on the product page, so it claims nothing for the store either.
        $this->product('Unknown shelf 50ml', ['availability_status' => Product::AVAILABILITY_UNKNOWN, 'availability_source' => 'qammaris_app']);

        $this->get('/feeds/google-local-inventory.txt')->assertStatus(503);
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->app['env'] = 'production';
        $response = $this->get('/feeds/google-local-inventory.txt')->assertOk()
            ->assertHeader('Content-Type', 'text/tab-separated-values; charset=UTF-8')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertCookieMissing(config('session.cookie'));
        $this->app['env'] = 'testing';
        $local = $this->parse($response->getContent(), "\t");
        $google = $this->parse($this->get('/feeds/google-merchant.txt')->getContent(), "\t");

        $this->assertSame(MetaCatalogFeed::GOOGLE_LOCAL_COLUMNS, array_keys($local[0]));
        $this->assertCount(4, $google);
        // Only App-linked products: their status is the store shelf; a manual Website product may not be in the store.
        $this->assertSame(array_slice(array_column($google, 'id'), 0, 2), array_column($local, 'id'), 'testers stay out');
        $this->assertSame(['in_stock', 'out_of_stock'], array_column($local, 'availability'));
        $this->assertSame(['07106405677633959709', '07106405677633959709'], array_column($local, 'store_code'));
    }

    public function test_local_inventory_file_follows_the_build_even_when_it_shrinks(): void
    {
        config(['services.google_merchant.store_code' => 'S1']);
        foreach (['One 50ml', 'Two 50ml', 'Three 50ml'] as $name) {
            $this->product($name);
        }
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();

        // Fewer lines only means fewer products "in store"; keeping the old file would keep claiming stale stock.
        Product::query()->update(['availability_source' => 'manual', 'availability_checked_at' => now()]);
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->assertSame("store_code\tid\tavailability\n", $this->get('/feeds/google-local-inventory.txt')->getContent());
        $this->assertCount(3, $this->parse($this->get('/feeds/google-merchant.txt')->getContent(), "\t"));
    }

    public function test_no_store_code_writes_no_local_inventory_file(): void
    {
        config(['services.google_merchant.store_code' => 'S1']);
        $this->product('Pink Drops 50ml', ['availability_source' => 'qammaris_app']);
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->get('/feeds/google-local-inventory.txt')->assertOk();

        // Clearing the code removes the old file instead of serving stale store stock.
        config(['services.google_merchant.store_code' => '']);
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();

        $this->get('/feeds/google-merchant.txt')->assertOk();
        $this->get('/feeds/google-local-inventory.txt')->assertStatus(503);
    }

    public function test_testers_hidden_unpriced_unbranded_and_photo_less_products_stay_out(): void
    {
        $this->product('Pink Drops 50ml');
        $this->product('Tester Khamrah 100ml');
        $this->product('Lattafa Asad (testers)');
        $this->product('Draft product', ['publication_status' => Product::PUBLICATION_DRAFT, 'is_active' => false, 'published_at' => null]);
        $this->product('Hidden in App', ['qammaris_app_hidden' => true]);
        $this->product('No offer', offer: false);
        $this->product('Zero price', price: 0);
        $this->product('No brand', ['brand_id' => null]);
        $this->product('No photo', photo: false);
        $this->product('Broken photo', photo: 'not an image');
        $this->product('Testerossa 50ml');

        $this->artisan('qammaris:catalog-images')
            ->expectsOutput('Catalog photos: 5 created, 0 already there, 0 skipped, 1 failed.')->assertSuccessful();

        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->assertSame(['Pink Drops 50ml', 'Testerossa 50ml'], array_column($this->parse($this->get('/feeds/meta-catalog.csv')->getContent()), 'title'));
        // Tester and unpublished photos are never converted.
        $files = Storage::disk(self::DISK)->allFiles('product-catalog');
        $this->assertNotContains('product-catalog/tester-khamrah-100ml.webp.jpg', $files);
        $this->assertNotContains('product-catalog/draft-product.webp.jpg', $files);
    }

    public function test_a_build_that_would_drop_most_products_keeps_the_previous_file(): void
    {
        $this->product('Pink Drops 50ml');

        // No file yet and no catalog photo yet: nothing is written and the URL asks Meta to come back later.
        $this->artisan('qammaris:catalog-feed')->assertFailed();
        $this->get('/feeds/meta-catalog.csv')->assertStatus(503)->assertHeader('Retry-After', '600');
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->assertCount(1, $this->parse($this->get('/feeds/meta-catalog.csv')->assertOk()->getContent()));

        // Two new products whose photos are not converted yet would leave 1 of 3: Meta keeps getting the old file.
        $this->product('Reflection 100ml');
        $this->product('Mayfair 50 ml');
        $this->artisan('qammaris:catalog-feed')->assertFailed();
        $this->assertCount(1, $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()));
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $this->assertCount(3, $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()));
    }

    public function test_a_feed_that_suddenly_lists_far_fewer_products_needs_force(): void
    {
        config(['services.google_merchant.store_code' => 'S1']);
        foreach (['One 50ml', 'Two 50ml', 'Three 50ml'] as $name) {
            $this->product($name);
        }
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->expectsOutput('Catalog feed: 3 products.')->assertSuccessful();

        Product::where('name', '!=', 'One 50ml')->update(['qammaris_app_hidden' => true]);
        $this->artisan('qammaris:catalog-feed')->assertFailed();
        $this->assertCount(3, $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()));
        $this->assertCount(3, $this->parse($this->get('/feeds/google-merchant.txt')->getContent(), "\t"));
        $this->assertCount(3, $this->parse($this->get('/feeds/google-local-inventory.txt')->getContent(), "\t"));
        $this->artisan('qammaris:catalog-feed', ['--force' => true])->expectsOutput('Catalog feed: 1 products.')->assertSuccessful();

        Product::query()->update(['qammaris_app_hidden' => true]);
        $this->artisan('qammaris:catalog-feed', ['--force' => true])->assertFailed();
        $this->assertCount(1, $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()), 'an empty feed is never written');
    }

    public function test_legacy_remote_photo_urls_do_not_count_against_the_photo_share(): void
    {
        $this->product('Pink Drops 50ml');
        foreach (['Remote one', 'Remote two'] as $name) {
            $remote = $this->product($name, photo: false);
            ProductImage::create(['product_id' => $remote->id, 'image_path' => 'https://cdn.example.test/'.$remote->slug.'.webp', 'is_primary' => true, 'sort_order' => 0]);
        }
        $this->artisan('qammaris:catalog-images')->assertSuccessful();

        $this->artisan('qammaris:catalog-feed')->expectsOutput('Catalog feed: 1 products.')->assertSuccessful();
    }

    public function test_each_run_continues_after_the_last_checked_photo(): void
    {
        foreach (['One 50ml', 'Two 50ml', 'Three 50ml'] as $name) {
            $this->product($name);
        }

        $this->artisan('qammaris:catalog-images', ['--limit' => 1])->expectsOutput('Catalog photos: 1 created, 0 already there, 0 skipped, 0 failed.');
        $this->artisan('qammaris:catalog-images', ['--limit' => 1])->expectsOutput('Catalog photos: 1 created, 0 already there, 0 skipped, 0 failed.');
        // The third run starts at the third photo instead of checking the first two again, then wraps around.
        $this->artisan('qammaris:catalog-images', ['--limit' => 1])->expectsOutput('Catalog photos: 1 created, 0 already there, 0 skipped, 0 failed.');
        $this->artisan('qammaris:catalog-images')->expectsOutput('Catalog photos: 0 created, 3 already there, 0 skipped, 0 failed.');
        $this->assertCount(3, Storage::disk(self::DISK)->allFiles('product-catalog'));
    }

    public function test_a_storage_failure_refuses_the_feed_instead_of_dropping_photos(): void
    {
        $this->product('Pink Drops 50ml');
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $before = $this->get('/feeds/meta-catalog.csv')->getContent();
        config(['media.product_catalog_image_directory' => '../outside']);

        $this->artisan('qammaris:catalog-feed')->assertFailed();
        $this->assertSame($before, $this->get('/feeds/meta-catalog.csv')->assertOk()->getContent());
    }

    public function test_a_jpeg_original_stands_in_until_its_copy_exists(): void
    {
        $product = $this->product('Pink Drops 50ml', photo: false);
        Storage::disk(self::DISK)->put('products/pink.jpg', $this->image(800, 800, 'png'));
        ProductImage::create(['product_id' => $product->id, 'image_path' => 'products/pink.jpg', 'is_primary' => true, 'sort_order' => 0]);

        $this->artisan('qammaris:catalog-feed')->assertSuccessful();
        $rows = $this->parse($this->get('/feeds/meta-catalog.csv')->assertOk()->getContent());

        $this->assertStringEndsWith('/products/pink.jpg', $rows[0]['image_link']);
    }

    public function test_links_use_the_configured_site_address_and_text_cannot_start_a_formula(): void
    {
        config(['app.url' => 'https://qammarisparfum.test']);
        $product = $this->product('= =HYPERLINK("http://x","Klik")', ['description' => "-\t+cmd <6 jam> & lebih"]);
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->artisan('qammaris:catalog-feed')->assertSuccessful();

        $rows = $this->parse($this->get('/feeds/meta-catalog.csv')->assertOk()->getContent());

        $this->assertSame('https://qammarisparfum.test/products/'.$product->slug, $rows[0]['link']);
        $this->assertSame('HYPERLINK("http://x","Klik")', $rows[0]['title']);
        // The cell starts with the brand line; the description text loses its own leading formula characters too.
        // Plain text as the page shows it: "<" and "&" stay.
        $this->assertSame("Mykonos, 100 ml.\n\ncmd <6 jam> & lebih", $rows[0]['description']);
    }

    public function test_catalog_photo_is_a_square_white_jpeg_between_500_and_1024_px(): void
    {
        $images = app(ProductCatalogImages::class);
        $cases = ['products/wide.png' => [2000, 1000, 1024], 'products/small.webp' => [300, 400, 500], 'products/mid.jpg' => [800, 800, 800]];

        foreach ($cases as $path => [$width, $height, $side]) {
            $original = $this->image($width, $height, str_ends_with($path, '.webp') ? 'webp' : 'png');
            Storage::disk(self::DISK)->put($path, $original);
            $this->assertSame(ProductCatalogImages::CREATED, $images->generate($path), $path);
            $copy = Storage::disk(self::DISK)->get($images->pathFor($path));
            [$copyWidth, $copyHeight, $type] = getimagesizefromstring($copy);
            $this->assertSame([$side, $side, IMAGETYPE_JPEG], [$copyWidth, $copyHeight, $type], $path);
            $this->assertSame($original, Storage::disk(self::DISK)->get($path), 'the original is only read');
        }

        // The transparent margin of the wide photo becomes white, not black.
        $gd = imagecreatefromstring(Storage::disk(self::DISK)->get('product-catalog/wide.png.jpg'));
        $corner = imagecolorsforindex($gd, imagecolorat($gd, 5, 5));
        imagedestroy($gd);
        $this->assertGreaterThan(245, min($corner['red'], $corner['green'], $corner['blue']));
        $this->assertSame(ProductCatalogImages::EXISTS, $images->generate('products/wide.png'));
    }

    public function test_photos_every_minute_and_the_feed_every_ten_minutes_without_overlap(): void
    {
        foreach (['qammaris:catalog-images' => '* * * * *', 'qammaris:catalog-feed' => '*/10 * * * *'] as $command => $expression) {
            $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, $command));

            $this->assertNotNull($event, $command);
            $this->assertSame($expression, $event->expression);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertSame(10, $event->expiresAt);
        }
    }

    private function product(string $name, array $state = [], int $price = 150000, int $volume = 100, bool $offer = true, bool|string $photo = true): Product
    {
        $product = Product::create([
            'brand_id' => $this->brand->id, 'name' => $name, 'base_price' => $price, 'is_active' => true,
            'publication_status' => Product::PUBLICATION_PUBLISHED, 'published_at' => now(),
            'availability_status' => Product::AVAILABILITY_AVAILABLE, 'availability_source' => 'qammaris_app',
        ]);
        $product->forceFill($state)->save();
        if ($offer) {
            ProductVariant::create(['product_id' => $product->id, 'volume' => $volume, 'price' => $price, 'stock' => 0, 'is_active' => true]);
        }
        if ($photo !== false) {
            $path = 'products/'.$product->slug.'.webp';
            Storage::disk(self::DISK)->put($path, is_string($photo) ? $photo : $this->image(640, 640, 'webp'));
            ProductImage::create(['product_id' => $product->id, 'image_path' => $path, 'is_primary' => true, 'sort_order' => 0]);
        }

        return $product;
    }

    /** @return list<array<string, string>> */
    private function parse(string $csv, string $separator = ','): array
    {
        $handle = fopen('php://memory', 'r+b');
        fwrite($handle, $csv);
        rewind($handle);
        $header = fgetcsv($handle, null, $separator, '"', '');
        $rows = [];
        while (($line = fgetcsv($handle, null, $separator, '"', '')) !== false) {
            $rows[] = array_combine($header, $line);
        }
        fclose($handle);

        return $rows;
    }

    private function image(int $width, int $height, string $format): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width * 3, 4), intdiv($height * 3, 4), imagecolorallocate($image, 200, 40, 90));
        ob_start();
        $format === 'webp' ? imagewebp($image, null, 80) : imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
