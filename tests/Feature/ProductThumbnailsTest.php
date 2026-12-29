<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\ProductImage;
use App\Services\ProductListThumbnails;
use App\Services\ProductThumbnails;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** POS-PHOTO-01 (issue #208): 320 px WebP copies for the Qammaris POS grid; POS-PHOTO-02: 128 px copies for the App rows. */
class ProductThumbnailsTest extends TestCase
{
    use RefreshDatabase;

    private const DISK = 'product-thumbnails-test';

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD WebP is required.');
        }
        config(['media.product_disk' => self::DISK]);
        Storage::fake(self::DISK);
    }

    public function test_creates_a_small_webp_and_leaves_the_original_untouched(): void
    {
        $original = $this->png(1080, 720);
        Storage::disk(self::DISK)->put('products/abc.png', $original);
        $thumbnails = app(ProductThumbnails::class);

        $this->assertNull($thumbnails->url('products/abc.png'));
        $this->assertSame(ProductThumbnails::CREATED, $thumbnails->generate('products/abc.png'));

        $thumbnail = Storage::disk(self::DISK)->get('product-thumbs/abc.png.webp');
        [$width, $height, $type] = getimagesizefromstring($thumbnail);
        $this->assertSame([320, 213, IMAGETYPE_WEBP], [$width, $height, $type]);
        $this->assertLessThan(strlen($original), strlen($thumbnail));
        $this->assertSame($original, Storage::disk(self::DISK)->get('products/abc.png'));
        $this->assertStringEndsWith('/product-thumbs/abc.png.webp', $thumbnails->url('products/abc.png'));
        // A legacy stored path with the storage prefix reads the same thumbnail.
        $this->assertSame($thumbnails->url('products/abc.png'), $thumbnails->url('/storage/products/abc.png'));

        $this->assertSame(ProductThumbnails::EXISTS, $thumbnails->generate('products/abc.png'));
        // Written aside and renamed: nothing but the finished thumbnail is left behind.
        $this->assertSame(['product-thumbs/abc.png.webp'], Storage::disk(self::DISK)->allFiles('product-thumbs'));
    }

    public function test_list_thumbnail_is_a_128_px_webp_in_its_own_directory(): void
    {
        Storage::disk(self::DISK)->put('products/abc.png', $this->png(1080, 720));
        Storage::disk(self::DISK)->put('products/tall.png', $this->png(600, 1200));
        Storage::disk(self::DISK)->put('products/tiny.png', $this->png(100, 60));
        $list = app(ProductListThumbnails::class);

        foreach (['abc', 'tall', 'tiny'] as $name) {
            $this->assertSame(ProductListThumbnails::CREATED, $list->generate("products/{$name}.png"));
        }

        $size = fn (string $name) => array_slice(getimagesizefromstring(Storage::disk(self::DISK)->get("product-thumbs-128/{$name}.png.webp")), 0, 3);
        $this->assertSame([128, 85, IMAGETYPE_WEBP], $size('abc'));
        $this->assertSame([64, 128, IMAGETYPE_WEBP], $size('tall'));
        // Never enlarged.
        $this->assertSame([100, 60, IMAGETYPE_WEBP], $size('tiny'));
        $this->assertStringEndsWith('/product-thumbs-128/abc.png.webp', $list->url('products/abc.png'));
        // The POS copy is separate: the list copy neither makes nor replaces it.
        $this->assertNull(app(ProductThumbnails::class)->url('products/abc.png'));
        $this->assertSame([], Storage::disk(self::DISK)->allFiles('product-thumbs'));
    }

    public function test_a_failed_list_thumbnail_does_not_block_the_pos_thumbnail(): void
    {
        Storage::disk(self::DISK)->put('products/abc.png', $this->png(400, 300));
        config(['media.product_list_thumbnail_directory' => '../outside']);

        $this->assertNull(app(ProductListThumbnails::class)->url('products/abc.png'));
        $this->assertSame(ProductThumbnails::CREATED, app(ProductThumbnails::class)->generate('products/abc.png'));
    }

    public function test_product_directory_configured_with_slashes_or_spaces_names_thumbnails_the_same(): void
    {
        config(['media.product_directory' => ' /products/ ']);
        Storage::disk(self::DISK)->put('products/abc.png', $this->png(400, 300));
        $thumbnails = app(ProductThumbnails::class);

        $this->assertSame('product-thumbs/abc.png.webp', $thumbnails->pathFor('products/abc.png'));
        $this->assertSame(ProductThumbnails::CREATED, $thumbnails->generate('products/abc.png'));
        $this->assertStringEndsWith('/product-thumbs/abc.png.webp', $thumbnails->url('products/abc.png'));
    }

    public function test_an_unsafe_thumbnail_directory_only_drops_the_thumbnail_url(): void
    {
        Storage::disk(self::DISK)->put('products/abc.png', $this->png(400, 300));
        config(['media.product_thumbnail_directory' => '../outside']);

        $this->assertNull(app(ProductThumbnails::class)->url('products/abc.png'));
    }

    public function test_command_restores_the_previous_time_limit(): void
    {
        $previous = ini_get('max_execution_time');
        set_time_limit(0);

        try {
            $this->artisan('qammaris:product-thumbnails')->assertSuccessful();
            $this->assertSame('0', ini_get('max_execution_time'));
        } finally {
            set_time_limit((int) $previous);
        }
    }

    public function test_phone_jpeg_rotation_flag_is_applied(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF is required.');
        }
        Storage::disk(self::DISK)->put('products/phone.jpg', $this->jpegWithOrientation(400, 200, 6));

        $this->assertSame(ProductThumbnails::CREATED, app(ProductThumbnails::class)->generate('products/phone.jpg'));

        // Stored landscape with "rotate 90° clockwise": the thumbnail is portrait, as browsers show the original.
        $this->assertSame([160, 320], array_slice(getimagesizefromstring(Storage::disk(self::DISK)->get('product-thumbs/phone.jpg.webp')), 0, 2));
    }

    public function test_tall_and_small_photos_keep_their_shape_and_are_never_enlarged(): void
    {
        Storage::disk(self::DISK)->put('products/tall.jpg', $this->png(600, 1200));
        Storage::disk(self::DISK)->put('products/nested/small.png', $this->png(200, 100));
        $thumbnails = app(ProductThumbnails::class);

        $thumbnails->generate('products/tall.jpg');
        $thumbnails->generate('products/nested/small.png');

        $this->assertSame([160, 320], array_slice(getimagesizefromstring(Storage::disk(self::DISK)->get('product-thumbs/tall.jpg.webp')), 0, 2));
        $nested = 'product-thumbs/nested__small.png-'.substr(sha1('nested/small.png'), 0, 8).'.webp';
        $this->assertSame($nested, $thumbnails->pathFor('products/nested/small.png'));
        $this->assertSame([200, 100], array_slice(getimagesizefromstring(Storage::disk(self::DISK)->get($nested)), 0, 2));
        // A flat file whose name happens to contain "__" cannot take the nested photo's thumbnail.
        $this->assertSame('product-thumbs/nested__small.png.webp', $thumbnails->pathFor('products/nested__small.png'));
    }

    public function test_broken_missing_and_foreign_photos_are_skipped_without_retrying_every_run(): void
    {
        Storage::disk(self::DISK)->put('products/broken.jpg', 'not an image');
        $thumbnails = app(ProductThumbnails::class);

        $this->assertSame(ProductThumbnails::FAILED, $thumbnails->generate('products/broken.jpg'));
        $this->assertSame(ProductThumbnails::SKIPPED, $thumbnails->generate('products/broken.jpg'));
        $this->assertSame(ProductThumbnails::FAILED, $thumbnails->generate('products/missing.jpg'));
        $this->assertSame(ProductThumbnails::SKIPPED, $thumbnails->generate('products/missing.jpg'));
        Cache::flush();
        $this->assertSame(ProductThumbnails::FAILED, $thumbnails->generate('products/broken.jpg'));

        foreach (['blog/a.jpg', 'https://cdn.example.test/products/a.jpg', 'products/../a.jpg', ''] as $foreign) {
            $this->assertSame(ProductThumbnails::SKIPPED, $thumbnails->generate($foreign), $foreign);
            $this->assertNull($thumbnails->url($foreign), $foreign);
        }
        $this->assertSame([], Storage::disk(self::DISK)->allFiles('product-thumbs'));
    }

    public function test_files_stay_readable_for_the_web_server_under_the_scheduler_umask(): void
    {
        $root = sys_get_temp_dir().'/qammaris-thumbs-'.Str::random(8);
        config(['filesystems.disks.thumbnail-modes' => ['driver' => 'local', 'root' => $root, 'url' => 'https://qammarisparfum.test/storage', 'visibility' => 'public', 'throw' => false]]);
        config(['media.product_disk' => 'thumbnail-modes']);
        Storage::disk('thumbnail-modes')->put('products/abc.png', $this->png(400, 400));
        $previous = umask(077);

        try {
            $this->assertSame(ProductThumbnails::CREATED, app(ProductThumbnails::class)->generate('products/abc.png'));
        } finally {
            umask($previous);
        }

        clearstatcache();
        $this->assertSame(0755, fileperms($root.'/product-thumbs') & 0777);
        $this->assertSame(0644, fileperms($root.'/product-thumbs/abc.png.webp') & 0777);
        $this->assertSame('https://qammarisparfum.test/storage/product-thumbs/abc.png.webp', app(ProductThumbnails::class)->url('products/abc.png'));
        (new Filesystem)->deleteDirectory($root);
    }

    public function test_command_backfills_primary_photos_of_app_linked_products_within_its_limit(): void
    {
        $make = fn (string $name, ?string $appId, array $photos): Product => $this->productWithPhotos($name, $appId, $photos);
        $make('Linked one', 'app-1', ['products/one.png', 'products/one-side.png']);
        $make('Linked two', 'app-2', ['products/two.png']);
        $make('Linked without photo', 'app-3', []);
        $make('Website only', null, ['products/web.png']);
        $make('Shopee only', null, ['products/shopee.png'])->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_SHOPEE, 'external_product_id' => '123']);

        // The limit counts both sizes: one photo's 320 px copy, then its 128 px copy and the next photo's 320 px copy.
        $this->artisan('qammaris:product-thumbnails', ['--limit' => 1])
            ->expectsOutput('Thumbnails 320 px: 1 created, 0 already there, 0 skipped, 0 failed.')
            ->expectsOutput('Thumbnails 128 px: 0 created, 0 already there, 0 skipped, 0 failed.')->assertSuccessful();
        $this->artisan('qammaris:product-thumbnails', ['--limit' => 2])
            ->expectsOutput('Thumbnails 320 px: 1 created, 1 already there, 0 skipped, 0 failed.')
            ->expectsOutput('Thumbnails 128 px: 1 created, 0 already there, 0 skipped, 0 failed.')->assertSuccessful();
        $this->artisan('qammaris:product-thumbnails')
            ->expectsOutput('Thumbnails 320 px: 0 created, 2 already there, 0 skipped, 0 failed.')
            ->expectsOutput('Thumbnails 128 px: 1 created, 1 already there, 0 skipped, 0 failed.')->assertSuccessful();
        $this->artisan('qammaris:product-thumbnails')
            ->expectsOutput('Thumbnails 320 px: 0 created, 2 already there, 0 skipped, 0 failed.')
            ->expectsOutput('Thumbnails 128 px: 0 created, 2 already there, 0 skipped, 0 failed.')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['product-thumbs/one.png.webp', 'product-thumbs/two.png.webp'], Storage::disk(self::DISK)->allFiles('product-thumbs'));
        $this->assertEqualsCanonicalizing(['product-thumbs-128/one.png.webp', 'product-thumbs-128/two.png.webp'], Storage::disk(self::DISK)->allFiles('product-thumbs-128'));
    }

    public function test_command_keeps_making_pos_thumbnails_when_the_128_px_size_cannot_work(): void
    {
        config(['media.product_list_thumbnail_directory' => '../outside']);
        $this->productWithPhotos('Linked one', 'app-1', ['products/one.png']);
        $this->productWithPhotos('Linked two', 'app-2', ['products/two.png']);

        $this->artisan('qammaris:product-thumbnails')
            ->expectsOutput('Thumbnails 320 px: 2 created, 0 already there, 0 skipped, 0 failed.')
            ->expectsOutput('Thumbnails 128 px: 0 created, 0 already there, 0 skipped, 1 failed.')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['product-thumbs/one.png.webp', 'product-thumbs/two.png.webp'], Storage::disk(self::DISK)->allFiles('product-thumbs'));
        $this->assertSame([], Storage::disk(self::DISK)->allFiles('outside'));
    }

    public function test_command_is_scheduled_every_minute_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'qammaris:product-thumbnails'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    /** A GD JPEG with a minimal EXIF block (big-endian TIFF, one Orientation tag) inserted after the SOI marker. */
    private function productWithPhotos(string $name, ?string $appId, array $photos): Product
    {
        $brand = Brand::firstOrCreate(['name' => 'Mykonos'], ['is_active' => true]);
        $product = Product::create(['brand_id' => $brand->id, 'name' => $name, 'base_price' => 100000, 'is_active' => true]);
        if ($appId !== null) {
            $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => $appId]);
        }
        foreach ($photos as $index => $path) {
            Storage::disk(self::DISK)->put($path, $this->png(500, 500));
            ProductImage::create(['product_id' => $product->id, 'image_path' => $path, 'is_primary' => $index === 0, 'sort_order' => $index]);
        }

        return $product;
    }

    private function jpegWithOrientation(int $width, int $height, int $orientation): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 60, 30));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);
        $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnNn', 0x0112, 3, 1, $orientation)."\x00\x00".pack('N', 0);
        $exif = "Exif\x00\x00".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 30, 60, 200, 40));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, 240, 200, 40));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
