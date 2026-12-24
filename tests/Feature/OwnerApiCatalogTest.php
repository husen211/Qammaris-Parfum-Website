<?php

namespace Tests\Feature;

use App\Jobs\SyncQammarisAppProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\User;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CallsOwnerApi;
use Tests\TestCase;

/** OWNER-API-01: the Owner's assistant reads, fills in, photographs and publishes products like the admin editor does. */
class OwnerApiCatalogTest extends TestCase
{
    use CallsOwnerApi, RefreshDatabase;

    private const DISK = 'owner-api-catalog-test';

    private User $owner;

    private Brand $brand;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['media.product_disk' => self::DISK]);
        Storage::fake(self::DISK);
        $this->enableOwnerApi();
        $this->owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'name' => 'Pemilik'])->fresh();
        $this->brand = Brand::create(['name' => 'Merek Uji', 'is_active' => true]);
        $this->category = Category::create(['name' => 'EDP']);
    }

    public function test_an_app_draft_is_filled_in_photographed_and_published(): void
    {
        $product = $this->appDraft();
        $draft = $this->ownerApi('GET', '/products?publication=draft')->assertOk()->json();
        $this->assertSame([1, ['all' => 1, 'draft' => 1, 'published' => 0, 'check' => 1, 'archived' => 0]], [$draft['total'], $draft['counts']]);
        $this->assertSame([
            'id' => $product->id, 'name' => 'App Scent EDP', 'brand' => 'Merek Uji', 'category' => null, 'size_ml' => null, 'price' => 250000, 'compare_at_price' => null,
            'publication' => 'draft', 'availability' => 'Habis', 'photo_count' => 0, 'variant_id' => null,
            'from_app' => true, 'check' => 'Ukuran belum diisi', 'missing' => ['kategori', 'deskripsi', 'peruntukan', 'ukuran & harga', 'foto'],
        ], $draft['products'][0]);

        // Not ready yet: the refusal names everything that is missing, and nothing goes live. It is an answer, not an error.
        Exceptions::fake();
        $refused = $this->assertApiError($this->ownerApi('POST', "/products/{$product->id}/publish"), 422, 'validation_failed');
        Exceptions::assertNothingReported();
        $this->assertStringContainsString('Deskripsi produk belum diisi.', $refused->error->message);
        $this->assertObjectHasProperty('primary_image', $refused->error->details->fields);

        // The price of an App product stays the App's, whatever is named here.
        $saved = $this->ownerApi('PATCH', "/products/{$product->id}", [
            'description' => 'Wangi kayu hangat.', 'category_id' => $this->category->id, 'gender' => 'Pria', 'size_ml' => 50, 'price' => 1,
            'top_notes' => 'Bergamot', 'base_notes' => 'Oud, Musk', 'is_best_seller' => true,
        ])->assertOk()->assertJsonPath('message', 'Perubahan tersimpan: App Scent EDP.')->json('product');
        $this->assertSame([50, 250000, 'Pria', true, 'Bergamot', '', 'Oud, Musk', 'draft'], [$saved['size_ml'], $saved['price'], $saved['gender'], $saved['is_best_seller'], $saved['top_notes'], $saved['middle_notes'], $saved['base_notes'], $saved['publication']]);
        $this->assertSame(['Produk harus mempunyai tepat satu foto utama.'], $saved['blockers']);

        $added = $this->photo($product, 'botol.jpg')->assertOk()->json('product');
        $this->assertSame([[], 1, true], [$added['blockers'], count($added['photos']), $added['photos'][0]['primary']]);
        $this->assertStringStartsWith('http', $added['photos'][0]['url']);
        $live = $this->ownerApi('POST', "/products/{$product->id}/publish")->assertOk()->assertJsonPath('message', 'Produk tayang: App Scent EDP.')->json('product');
        $this->assertSame(['published', route('products.show', $product), $product->variants()->value('id')], [$live['publication'], $live['links']['website'], $live['variant_id']]);
        $this->get(route('products.show', $product))->assertOk()->assertSee('Wangi kayu hangat.');
        $this->ownerApi('POST', "/products/{$product->id}/publish")->assertOk()->assertJsonPath('message', 'Produk ini sudah tayang.');

        // The product history names the Owner, as for a save in the admin editor.
        $changes = DB::table('product_admin_changes')->where('product_id', $product->id)->orderBy('id')->get();
        $this->assertSame(['product_updated', 'product_updated', 'product_published'], $changes->pluck('action')->all());
        $this->assertSame([$this->owner->id], $changes->pluck('actor_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    public function test_a_change_keeps_everything_it_does_not_name(): void
    {
        $product = $this->publishedProduct();
        $before = $this->ownerApi('GET', "/products/{$product->id}")->assertOk()->json('product');
        $after = $this->ownerApi('PATCH', "/products/{$product->id}", ['description' => 'Deskripsi baru.'])->assertOk()->json('product');
        $this->assertSame('Deskripsi baru.', $after['description']);
        $this->assertEquals(array_diff_key($before, array_flip(['description', 'updated_at'])), array_diff_key($after, array_flip(['description', 'updated_at'])));
        $this->assertSame(['Citrus, segar'], [$product->fresh()->fragrance_notes['top'][0].', '.$product->fresh()->fragrance_notes['top'][1]]);
        $this->assertSame([7, 'SKU-1'], [$product->variants()->value('stock'), $product->variants()->value('sku')]);

        // A manual product has its own price; a price reduction names both prices, and clearing one is naming it empty.
        $sale = $this->ownerApi('PATCH', "/products/{$product->id}", ['price' => 400000, 'compare_at_price' => 500000, 'is_best_seller' => false])->assertOk()->json('product');
        $this->assertSame([400000, 500000, 100, false], [$sale['price'], $sale['compare_at_price'], $sale['size_ml'], $sale['is_best_seller']]);
        $this->ownerApi('PATCH', "/products/{$product->id}", ['compare_at_price' => null])->assertOk()->assertJsonPath('product.compare_at_price', null);
        $this->ownerApi('PATCH', "/products/{$product->id}", ['availability_status' => 'available'])->assertOk()->assertJsonPath('product.availability_status', 'available');
        $this->assertSame('manual', $product->fresh()->availability_source);

        // The editor's own rules answer in words, and a refused save changes nothing.
        $invalid = $this->assertApiError($this->ownerApi('PATCH', "/products/{$product->id}", ['price' => 400000.5, 'description' => 'Tidak jadi']), 422, 'validation_failed');
        $this->assertStringContainsString('Harga jual harus rupiah bulat', $invalid->error->message);
        $this->assertSame('Deskripsi baru.', $product->fresh()->description);
        $this->assertApiError($this->ownerApi('PATCH', '/products/999999', ['name' => 'x']), 404, 'not_found');
        $this->assertApiError($this->ownerApi('PATCH', '/products/99999999999999999999', ['name' => 'x']), 404, 'not_found');
    }

    /** Going through the form's text would turn one note into two, and saving an offer puts it on sale. */
    public function test_notes_and_an_offer_that_is_off_sale_are_left_as_they_are(): void
    {
        $product = $this->publishedProduct();
        $product->update(['fragrance_notes' => ['top' => ['Jeruk, kulit'], 'middle' => [], 'base' => ['Musk'], 'heart' => ['Iris']]]);
        $product->variants()->update(['is_active' => false]);
        $kept = fn () => [$product->fresh()->fragrance_notes, (bool) $product->variants()->value('is_active')];
        $before = $kept();

        $this->ownerApi('PATCH', "/products/{$product->id}", ['description' => 'Deskripsi baru.'])->assertOk();
        $this->photo($product, 'baru.png')->assertOk();
        $this->assertSame($before, $kept());

        // Named, both are saved like in the editor.
        $this->ownerApi('PATCH', "/products/{$product->id}", ['base_notes' => 'Musk, Oud', 'price' => 460000])->assertOk();
        $this->assertSame([['Musk', 'Oud'], true], [$product->fresh()->fragrance_notes['base'], (bool) $product->variants()->value('is_active')]);
    }

    public function test_a_product_that_is_not_in_the_app_starts_as_a_draft(): void
    {
        $made = $this->ownerApi('POST', '/products', ['name' => 'Titipan Uji 30ml', 'brand_id' => $this->brand->id, 'size_ml' => 30, 'price' => '125.000', 'publication_action' => 'published'])->assertCreated()->json('product');
        $this->assertSame(['draft', 30, 125000, false, null], [$made['publication'], $made['size_ml'], $made['price'], $made['from_app'], $made['app']]);
        // A draft outside the App cannot be ordered yet, so it offers no line for an order.
        $this->assertNull($made['variant_id']);
        $this->ownerApi('POST', '/products', ['name' => 'Baru nama saja'])->assertCreated()->assertJsonPath('product.price', null);
        $this->assertApiError($this->ownerApi('POST', '/products', ['brand_id' => $this->brand->id]), 422, 'validation_failed');
    }

    public function test_photos_are_replaced_ordered_and_limited_like_in_the_editor(): void
    {
        $product = $this->publishedProduct();
        $first = $product->images()->value('id');
        // The last photo of a live product stays until another one takes over.
        $last = $this->assertApiError($this->ownerApi('DELETE', "/products/{$product->id}/photos/{$first}"), 409, 'invalid_transition');
        $this->assertStringContainsString('Foto terakhir', $last->error->message);

        $photos = $this->photo($product, 'baru.png', '?primary=1')->assertOk()->json('product.photos');
        $this->assertSame([[$first, false], [$photos[1]['id'], true]], array_map(fn (array $photo) => [$photo['id'], $photo['primary']], $photos));
        $this->ownerApi('POST', "/products/{$product->id}/photos/{$photos[1]['id']}/move", ['direction' => 'up'])->assertOk()->assertJsonPath('product.photos.0.id', $photos[1]['id']);
        $this->ownerApi('POST', "/products/{$product->id}/photos/{$first}/primary")->assertOk()->assertJsonPath('product.photos.1.primary', true);
        $this->photo($product, 'ketiga.webp')->assertOk()->assertJsonPath('product.photo_count', 3);
        $full = $this->assertApiError($this->photo($product, 'keempat.jpg'), 422, 'validation_failed');
        $this->assertStringContainsString('maksimum tiga gambar', $full->error->message);
        $this->ownerApi('DELETE', "/products/{$product->id}/photos/{$first}")->assertOk()->assertJsonCount(2, 'product.photos');

        // Not an image, too large, or no file at all.
        $this->assertApiError($this->ownerApi('POST', "/products/{$product->id}/photos", 'bukan gambar', ['Content-Type' => 'image/jpeg']), 422, 'validation_failed');
        $this->assertApiError($this->ownerApi('POST', "/products/{$product->id}/photos", str_repeat('x', 3 * 1024 * 1024), ['Content-Type' => 'image/jpeg']), 413, 'payload_too_large');
        $this->assertStringContainsString('Kirim file fotonya', $this->assertApiError($this->ownerApi('POST', "/products/{$product->id}/photos", []), 422, 'validation_failed')->error->message);
        $other = $this->publishedProduct('Produk Lain');
        $this->assertApiError($this->ownerApi('DELETE', "/products/{$product->id}/photos/".$other->images()->value('id')), 404, 'not_found');
        // Every stored file belongs to a photo; refused uploads left nothing behind.
        $this->assertCount(4, Storage::disk(self::DISK)->allFiles());
    }

    public function test_archiving_takes_a_product_down_and_publishing_brings_it_back(): void
    {
        $product = $this->publishedProduct();
        $this->ownerApi('POST', "/products/{$product->id}/archive")->assertOk()->assertJsonPath('product.publication', 'archived')->assertJsonPath('product.links.website', null);
        $this->get(route('products.show', $product))->assertNotFound();
        $this->ownerApi('GET', '/products')->assertJsonCount(0, 'products');
        $this->ownerApi('GET', '/products?publication=archived&search=segar')->assertJsonPath('products.0.id', $product->id);
        $this->ownerApi('POST', "/products/{$product->id}/publish")->assertOk()->assertJsonPath('product.publication', 'published');
        $this->assertSame(['product_archived', 'product_published'], DB::table('product_admin_changes')->orderBy('id')->pluck('action')->all());
        $this->assertApiError($this->ownerApi('GET', '/products?publication=semua'), 422, 'validation_failed');
    }

    public function test_an_app_product_keeps_the_apps_availability(): void
    {
        $product = $this->appDraft();
        $refused = $this->assertApiError($this->ownerApi('PATCH', "/products/{$product->id}", ['availability_status' => 'available']), 422, 'validation_failed');
        $this->assertStringContainsString('dikelola aplikasi Qammaris', $refused->error->message);
        $this->ownerApi('GET', "/products/{$product->id}")->assertJsonPath('product.app.name', 'App Scent EDP')->assertJsonPath('product.app.price', 250000)
            ->assertJsonPath('product.app.product_id', ProductExternalIdentity::value('external_product_id'));
    }

    public function test_brands_and_categories_are_kept_and_the_app_feed_can_be_asked_again(): void
    {
        $this->publishedProduct();
        $catalog = $this->ownerApi('GET', '/catalog')->assertOk()->json();
        $this->assertSame([['id' => $this->brand->id, 'name' => 'Merek Uji', 'description' => null, 'is_active' => true, 'products' => 1]], $catalog['brands']);
        $this->assertSame(['last_synced_at' => null, 'late' => true, 'error' => null], $catalog['app_sync']);

        $brand = $this->ownerApi('POST', '/brands', ['name' => 'Merek Baru'])->assertCreated()->assertJsonPath('brand.is_active', true)->json('brand.id');
        $this->ownerApi('PATCH', "/brands/{$brand}", ['is_active' => false])->assertOk()->assertJsonPath('brand.name', 'Merek Baru')->assertJsonPath('brand.is_active', false);
        $this->assertApiError($this->ownerApi('POST', '/brands', ['name' => 'Merek Uji']), 422, 'validation_failed');
        $category = $this->ownerApi('POST', '/categories', ['name' => 'Bibit', 'description' => 'Refill'])->assertCreated()->json('category.id');
        $this->ownerApi('PATCH', "/categories/{$category}", ['name' => 'Bibit Parfum'])->assertOk()->assertJsonPath('category.description', 'Refill');
        // The admin form still has to say whether a brand is active.
        $this->actingAs($this->owner)->post(route('admin.brands.store'), ['name' => 'Dari Form'])->assertSessionHasErrors('is_active');

        Queue::fake();
        $this->assertApiError($this->ownerApi('POST', '/app-products/sync'), 409, 'invalid_transition');
        config(['qammaris_app.api_key' => 'synthetic-read-key', 'qammaris_app.webhook_secret' => 'synthetic-hmac-secret']);
        $this->ownerApi('POST', '/app-products/sync')->assertStatus(202);
        Queue::assertPushed(SyncQammarisAppProducts::class, 1);
    }

    public function test_every_write_of_the_owner_api_is_signed_and_runs_once(): void
    {
        $product = $this->publishedProduct();
        $key = ['Idempotency-Key' => 'claude-photo-000000001'];
        $image = UploadedFile::fake()->image('sekali.jpg', 40, 40)->getContent();
        $this->ownerApi('POST', "/products/{$product->id}/photos", $image, $key + ['Content-Type' => 'image/jpeg'])->assertOk();
        $this->ownerApi('POST', "/products/{$product->id}/photos", $image, $key + ['Content-Type' => 'image/jpeg'])->assertOk()->assertHeader('X-Qammaris-Idempotent-Replay', 'true');
        $this->assertSame(2, $product->images()->count());
        $this->assertApiError($this->orderApi('POST', '/'.OwnerApi::PATH."/products/{$product->id}/archive?actor=".self::APP_OWNER, [], ['Idempotency-Key' => 'claude-archive-00000001'], secret: 'salah'), 401, 'invalid_signature');
        $this->assertTrue($product->fresh()->isPublished());
    }

    private function photo(Product $product, string $name, string $query = '')
    {
        return $this->ownerApi('POST', "/products/{$product->id}/photos{$query}", UploadedFile::fake()->image($name, 60, 60)->getContent(), ['Content-Type' => 'image/'.str_replace('jpg', 'jpeg', pathinfo($name, PATHINFO_EXTENSION))]);
    }

    private function appDraft(): Product
    {
        $uuid = (string) Str::uuid();
        $product = Product::create([
            'name' => 'App Scent EDP', 'brand_id' => $this->brand->id, 'base_price' => 250000, 'publication_status' => Product::PUBLICATION_DRAFT, 'is_active' => false,
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_SOLD_OUT, 'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []],
        ]);
        $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => $uuid]);
        DB::table('qammaris_app_products')->insert([
            'id' => $uuid, 'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
            'snapshot' => json_encode(['id' => $uuid, 'name' => 'App Scent EDP', 'brand' => 'Merek Uji', 'price' => 250000, 'availability' => 'sold_out', 'hidden' => false, 'active' => true, 'source' => 'app']),
        ]);

        return $product;
    }

    private function publishedProduct(string $name = 'Segar Pagi'): Product
    {
        $product = Product::create([
            'name' => $name, 'brand_id' => $this->brand->id, 'category_id' => $this->category->id, 'description' => 'Segar.', 'gender' => 'Unisex', 'base_price' => 450000,
            'fragrance_notes' => ['top' => ['Citrus', 'segar'], 'middle' => ['Mawar'], 'base' => ['Musk']], 'is_best_seller' => true,
            'publication_status' => Product::PUBLICATION_PUBLISHED, 'published_at' => now(), 'is_active' => true, 'availability_status' => Product::AVAILABILITY_UNKNOWN,
        ]);
        $product->variants()->create(['volume' => 100, 'price' => 450000, 'stock' => 7, 'sku' => $name === 'Segar Pagi' ? 'SKU-1' : null, 'is_active' => true]);
        Storage::disk(self::DISK)->put($path = 'products/'.Str::slug($name).'.jpg', 'image');
        $product->images()->create(['image_path' => $path, 'is_primary' => true, 'sort_order' => 0]);

        return $product;
    }
}
