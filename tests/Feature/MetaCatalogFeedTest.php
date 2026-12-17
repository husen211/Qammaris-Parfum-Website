<?php

namespace Tests\Feature;

use App\Http\Controllers\Feeds\MetaCatalogFeedController;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\ProductCatalogImages;
use App\Support\MetaCatalogFeed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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
        $this->brand = Brand::create(['name' => 'mykonos', 'slug' => 'mykonos', 'is_active' => true]);
    }

    public function test_feed_lists_sellable_products_with_page_price_availability_and_jpeg_photo(): void
    {
        $category = Category::create(['name' => 'Extrait de Parfum', 'is_active' => true]);
        $pink = $this->product('Pink Drops 50ml', [
            'category_id' => $category->id, 'gender' => 'Wanita',
            'description' => "Strawberry milk.\r\n\r\n\r\n<b>No. BPOM</b> : NA18240605702",
            'fragrance_notes' => ['top' => ['Strawberry', 'Almond'], 'middle' => ['Milk'], 'base' => []],
        ], price: 189000, volume: 50);
        $sale = $this->product('Reflection 100ml', ['compare_at_price' => 550000, 'gender' => 'Unisex'], price: 415000);
        $habis = $this->product('Inception 100ml', ['availability_status' => Product::AVAILABILITY_SOLD_OUT, 'gender' => 'Pria']);
        $ask = $this->product('Dreamscape 100ml', ['availability_status' => Product::AVAILABILITY_UNKNOWN]);
        $this->product('Mayfair 50 ml', ['compare_at_price' => 100000], price: 245000);

        $this->artisan('qammaris:catalog-images')->assertSuccessful();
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

        $this->assertSame(['Pink Drops 50ml', 'Testerossa 50ml'], array_column($this->parse($this->get('/feeds/meta-catalog.csv')->getContent()), 'title'));
        // Tester and unpublished photos are never converted.
        $files = Storage::disk(self::DISK)->allFiles('product-catalog');
        $this->assertNotContains('product-catalog/tester-khamrah-100ml.webp.jpg', $files);
        $this->assertNotContains('product-catalog/draft-product.webp.jpg', $files);
    }

    public function test_a_product_waits_for_its_catalog_photo_and_the_feed_is_rebuilt_every_ten_minutes(): void
    {
        $this->product('Pink Drops 50ml');

        $this->assertSame([], $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()));
        $this->artisan('qammaris:catalog-images')->assertSuccessful();
        $this->assertSame([], $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()), 'cached for 10 minutes');

        $this->travel(11)->minutes();
        $this->assertCount(1, $this->parse($this->get('/feeds/meta-catalog.csv')->getContent()));
        $this->assertTrue(Cache::has(MetaCatalogFeedController::CACHE_KEY));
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

    public function test_command_is_scheduled_every_minute_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'qammaris:catalog-images'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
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
    private function parse(string $csv): array
    {
        $handle = fopen('php://memory', 'r+b');
        fwrite($handle, $csv);
        rewind($handle);
        $header = fgetcsv($handle, null, ',', '"', '');
        $rows = [];
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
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
