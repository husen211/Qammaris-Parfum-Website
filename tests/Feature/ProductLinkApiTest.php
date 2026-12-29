<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\ProductImage;
use App\Services\ProductListThumbnails;
use App\Services\ProductThumbnails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/** WAIT-02: App product id → public product page URL for the Daftar Tunggu message. */
class ProductLinkApiTest extends TestCase
{
    use RefreshDatabase, SignsOrderApiRequests;

    private const LIVE = '5f0c7a8e-1b2c-4d3e-8f90-123456789abc';

    private const DRAFT = '6ebaa494-e345-4be6-8204-5e2c15050abb';

    private const HIDDEN = '36e06f89-f2c8-47b1-84b8-928211f28962';

    private const ARCHIVED = '0b1c2d3e-4f50-4617-8899-aabbccddeeff';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->enableOrderApi();
        $brand = Brand::create(['name' => 'Mykonos', 'is_active' => true]);
        $make = function (string $uuid, string $name, array $state) use ($brand): Product {
            $product = Product::create(['brand_id' => $brand->id, 'name' => $name, 'base_price' => 100000, 'is_active' => true,
                'publication_status' => Product::PUBLICATION_PUBLISHED, 'published_at' => now()]);
            $product->forceFill($state)->save();
            $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => $uuid]);

            return $product;
        };
        $make(self::LIVE, 'Mykonos Black Opera 15 ml', []);
        $make(self::DRAFT, 'Draft product', ['publication_status' => Product::PUBLICATION_DRAFT, 'is_active' => false, 'published_at' => null]);
        $make(self::HIDDEN, 'Hidden in App', ['qammaris_app_hidden' => true]);
        $make(self::ARCHIVED, 'Archived product', ['publication_status' => Product::PUBLICATION_ARCHIVED, 'is_active' => false, 'archived_at' => now()]);
    }

    public function test_only_products_a_customer_can_open_get_a_link_in_request_order(): void
    {
        $live = Product::where('name', 'Mykonos Black Opera 15 ml')->sole();
        $ids = implode(',', ['unknown-id', self::HIDDEN, self::LIVE, self::DRAFT, self::ARCHIVED, self::LIVE]);

        $this->orderApi('GET', '/product-links?app_product_ids='.$ids)->assertOk()
            ->assertExactJson(['data' => [['app_product_id' => self::LIVE, 'url' => route('products.show', $live->slug), 'image_url' => null, 'thumbnail_url' => null, 'thumbnail_small_url' => null]]])
            ->assertHeader('X-Qammaris-Request-Id');
        $this->get(route('products.show', $live->slug))->assertOk();
        $this->get(route('products.show', Product::where('name', 'Hidden in App')->sole()->slug))->assertNotFound();

        $this->orderApi('GET', '/product-links?app_product_ids='.self::DRAFT)->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_rows_carry_the_primary_photo_and_its_thumbnails_once_generated(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD WebP is required.');
        }
        config(['media.product_disk' => 'product-link-photos']);
        $disk = Storage::fake('product-link-photos');
        $brand = Product::where('name', 'Mykonos Black Opera 15 ml')->sole()->brand_id;
        $make = function (string $uuid, string $name, array $photos) use ($brand, $disk): Product {
            $product = Product::create(['brand_id' => $brand, 'name' => $name, 'base_price' => 100000, 'is_active' => true,
                'publication_status' => Product::PUBLICATION_PUBLISHED, 'published_at' => now()]);
            $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => $uuid]);
            foreach ($photos as $index => [$path, $stored]) {
                if ($stored) {
                    $image = imagecreatetruecolor(640, 640);
                    ob_start();
                    imagepng($image);
                    $disk->put($path, (string) ob_get_clean());
                    imagedestroy($image);
                }
                ProductImage::create(['product_id' => $product->id, 'image_path' => $path, 'is_primary' => $index === 1, 'sort_order' => $index]);
            }

            return $product;
        };
        $make('a1111111-1111-4111-8111-111111111111', 'With thumbnail', [['products/side.png', true], ['products/front.png', true]]);
        $waiting = $make('b2222222-2222-4222-8222-222222222222', 'Thumbnail not made yet', [['products/x.png', false], ['products/waiting.png', true]]);
        $make('c3333333-3333-4333-8333-333333333333', 'Photo file missing', [['products/y.png', false], ['products/gone.png', false]]);
        app(ProductThumbnails::class)->generate('products/front.png');
        app(ProductThumbnails::class)->generate('products/side.png');
        app(ProductListThumbnails::class)->generate('products/front.png');

        $rows = collect($this->orderApi('GET', '/product-links?app_product_ids=a1111111-1111-4111-8111-111111111111,b2222222-2222-4222-8222-222222222222,c3333333-3333-4333-8333-333333333333,'.self::LIVE)
            ->assertOk()->json('data'))->keyBy('app_product_id');

        $photos = fn (string $id) => [$rows[$id]['image_url'], $rows[$id]['thumbnail_url'], $rows[$id]['thumbnail_small_url']];
        $this->assertSame([$disk->url('products/front.png'), $disk->url('product-thumbs/front.png.webp'), $disk->url('product-thumbs-128/front.png.webp')],
            $photos('a1111111-1111-4111-8111-111111111111'));
        $this->assertSame([$disk->url('products/waiting.png'), null, null], $photos('b2222222-2222-4222-8222-222222222222'));
        $this->assertSame([null, null, null], $photos('c3333333-3333-4333-8333-333333333333'));
        $this->assertSame([null, null, null], $photos(self::LIVE));
        $this->assertSame(route('products.show', $waiting->slug), $rows['b2222222-2222-4222-8222-222222222222']['url']);
        // Nothing is generated while answering.
        $this->assertFalse($disk->exists('product-thumbs/waiting.png.webp'));
        $this->assertFalse($disk->exists('product-thumbs-128/waiting.png.webp'));
    }

    public function test_include_description_adds_plain_description_and_filled_note_groups(): void
    {
        $live = Product::where('name', 'Mykonos Black Opera 15 ml')->sole();
        $live->forceFill(['description' => "  Wangi segar.\r\nCocok untuk siang.  ",
            'fragrance_notes' => ['top' => ['Bergamot', ' ', 7], 'middle' => [], 'base' => ' Musk ']])->save();
        $brand = $live->brand_id;
        $plain = Product::create(['brand_id' => $brand, 'name' => 'No text yet', 'base_price' => 100000, 'is_active' => true,
            'publication_status' => Product::PUBLICATION_PUBLISHED, 'published_at' => now(), 'description' => '']);
        $plain->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => 'plain-1']);
        $long = Product::create(['brand_id' => $brand, 'name' => 'Long text', 'base_price' => 100000, 'is_active' => true,
            'publication_status' => Product::PUBLICATION_PUBLISHED, 'published_at' => now(), 'description' => str_repeat('a', 3100)]);
        $long->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => 'long-1']);

        $rows = collect($this->orderApi('GET', '/product-links?include=description&app_product_ids='.implode(',', [self::LIVE, 'plain-1', 'long-1', self::DRAFT]))
            ->assertOk()->json('data'))->keyBy('app_product_id');

        $this->assertSame([self::LIVE, 'plain-1', 'long-1'], $rows->keys()->all());
        $this->assertSame(['app_product_id' => self::LIVE, 'url' => route('products.show', $live->slug), 'image_url' => null, 'thumbnail_url' => null, 'thumbnail_small_url' => null,
            'description' => "Wangi segar.\nCocok untuk siang.", 'notes' => ['top' => ['Bergamot'], 'base' => ['Musk']]], $rows[self::LIVE]);
        $this->assertSame([null, null], [$rows['plain-1']['description'], $rows['plain-1']['notes']]);
        $this->assertSame(str_repeat('a', 3000).'...', $rows['long-1']['description']);

        // Without the parameter (or with it empty) the rows stay as the POS photo sync reads them.
        foreach (['?', '?include=&'] as $prefix) {
            $this->assertSame(['app_product_id', 'url', 'image_url', 'thumbnail_url', 'thumbnail_small_url'],
                array_keys($this->orderApi('GET', '/product-links'.$prefix.'app_product_ids='.self::LIVE)->assertOk()->json('data.0')), $prefix);
        }

        foreach (['?include=notes', '?include=Description', '?include[]=description'] as $query) {
            $error = $this->assertApiError($this->orderApi('GET', '/product-links'.$query.'&app_product_ids='.self::LIVE), 422, 'validation_failed');
            $this->assertObjectHasProperty('include', $error->error->details->fields, $query);
        }
    }

    public function test_requests_are_signed_and_ids_are_validated(): void
    {
        $this->getJson(self::API.'/product-links?app_product_ids='.self::LIVE)->assertUnauthorized();
        $this->orderApi('GET', '/product-links?app_product_ids='.self::LIVE, secret: 'wrong-secret')->assertUnauthorized();

        foreach (['', '?app_product_ids=', '?app_product_ids=a,,b', '?app_product_ids='.str_repeat('a', 129),
            '?app_product_ids='.implode(',', range(1, 51)), '?app_product_ids[]='.self::LIVE, '?app_product_ids=a%20b'] as $query) {
            $error = $this->assertApiError($this->orderApi('GET', '/product-links'.$query), 422, 'validation_failed');
            $this->assertObjectHasProperty('app_product_ids', $error->error->details->fields, $query);
        }
        $this->orderApi('GET', '/product-links?app_product_ids='.implode(',', range(1, 50)))->assertOk()->assertExactJson(['data' => []]);
    }
}
