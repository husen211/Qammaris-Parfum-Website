<?php

namespace Tests\Feature;

use App\Actions\Products\ArchiveProductImage;
use App\Actions\Products\SaveProductEditor;
use App\Actions\Products\SetPrimaryProductImage;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** STAFF-CATALOG-01: Staff Order fills in and publishes products; prices and archive stay with the Owner/App. */
class AdminStaffProductEditingTest extends TestCase
{
    use RefreshDatabase;

    private const DISK = 'staff-product-editing-test';

    private User $staff;

    private Brand $brand;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['media.product_disk' => self::DISK]);
        Storage::fake(self::DISK);

        $this->staff = User::factory()->create(['role' => User::ROLE_STAFF_ORDER, 'name' => 'Staf Toko'])->fresh();
        $this->brand = Brand::create(['name' => 'Staff Brand', 'is_active' => true]);
        $this->category = Category::create(['name' => 'EDP']);
    }

    public function test_staff_order_completes_and_publishes_an_app_draft_while_the_price_stays_the_apps(): void
    {
        $product = $this->appDraft(['base_price' => 250000]);

        $this->actingAs($this->staff)->get(route('admin.products.edit', $product->id))
            ->assertOk()
            ->assertSee('Publish produk')
            ->assertDontSee('name="compare_at_price"', false);

        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), $this->filled([
            'variants' => [['volume' => 50, 'price' => 1, 'sku' => 'STAFF-SKU']],
            'compare_at_price' => 999999,
            'new_images' => [UploadedFile::fake()->image('botol.jpg', 800, 800)],
            'publication_action' => Product::PUBLICATION_PUBLISHED,
        ]))->assertSessionHasNoErrors()->assertSessionHas('success');

        $product->refresh();
        $this->assertSame(Product::PUBLICATION_PUBLISHED, $product->publication_status);
        $this->assertTrue($product->is_active);
        $this->assertSame('Wangi kayu hangat.', $product->description);
        $this->assertSame(['top' => ['Bergamot'], 'middle' => ['Mawar'], 'base' => ['Oud', 'Musk']], $product->fragrance_notes);
        $this->assertSame('Pria', $product->gender);
        $this->assertSame(50, (int) $product->activeOffer->volume);
        $this->assertSame('250000.00', $product->activeOffer->price);
        $this->assertNull($product->activeOffer->sku);
        $this->assertNull($product->compare_at_price);
        $this->assertSame(1, $product->images()->where('is_primary', true)->count());
        $this->get(route('products.show', $product))->assertOk();

        $change = DB::table('product_admin_changes')->where('product_id', $product->id)->latest('id')->first();
        $this->assertSame($this->staff->id, (int) $change->actor_id);
        $this->actingAs($this->staff)->get(route('admin.products.edit', $product->id))->assertSee('Diedit Staf Toko');
    }

    public function test_staff_order_cannot_change_a_manual_products_price_compare_price_or_sku(): void
    {
        $product = $this->manualProduct(['compare_at_price' => 300000]);
        $offer = $product->variants()->create(['volume' => 100, 'price' => 200000, 'stock' => 3, 'sku' => 'OWNER-SKU', 'is_active' => true]);

        $page = $this->actingAs($this->staff)->get(route('admin.products.edit', $product->id))->assertOk();
        $page->assertSee('Harga coret')->assertDontSee('name="compare_at_price"', false);

        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), $this->filled([
            'variants' => [['id' => $offer->id, 'volume' => 100, 'price' => 1000, 'sku' => 'HACK', 'stock' => 3]],
            'compare_at_price' => 5000000,
        ]))->assertSessionHasNoErrors();

        $offer->refresh();
        $this->assertSame('200000.00', $offer->price);
        $this->assertSame('OWNER-SKU', $offer->sku);
        $this->assertSame('300000.00', $product->fresh()->compare_at_price);
        $this->assertSame('Wangi kayu hangat.', $product->fresh()->description);
    }

    public function test_staff_order_saves_text_on_an_unpriced_product_and_learns_why_it_cannot_publish(): void
    {
        $app = $this->appDraft(['base_price' => null], price: null);
        $this->actingAs($this->staff)->put(route('admin.products.update', $app->id), $this->filled(['variants' => [['volume' => 50, 'price' => 90000]]]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Wangi kayu hangat.', $app->fresh()->description);
        $this->actingAs($this->staff)->put(route('admin.products.update', $app->id), $this->filled([
            'variants' => [['volume' => 50, 'price' => 90000]], 'new_images' => [UploadedFile::fake()->image('a.jpg')], 'publication_action' => 'published',
        ]))->assertSessionHasErrors(['variants.0.price' => 'Harga belum ada di Qammaris App.']);

        $manual = $this->manualProduct();
        $this->actingAs($this->staff)->put(route('admin.products.update', $manual->id), $this->filled([
            'variants' => [['volume' => 50, 'price' => 90000]], 'new_images' => [UploadedFile::fake()->image('b.jpg')], 'publication_action' => 'published',
        ]))->assertSessionHasErrors(['variants.0.price' => 'Harga produk ini diisi Owner.']);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertSame(Product::PUBLICATION_DRAFT, $manual->fresh()->publication_status);
    }

    public function test_staff_order_price_pin_cannot_be_skipped_with_another_offer_key(): void
    {
        $manual = $this->manualProduct();
        $offer = $manual->variants()->create(['volume' => 100, 'price' => 200000, 'stock' => 0, 'sku' => 'OWNER-SKU', 'is_active' => true]);

        $this->actingAs($this->staff)->put(route('admin.products.update', $manual->id), $this->filled([
            'variants' => [1 => ['id' => $offer->id, 'volume' => 100, 'price' => 1, 'sku' => 'HACK']],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('200000.00', $offer->fresh()->price);
        $this->assertSame('OWNER-SKU', $offer->fresh()->sku);

        // A second offer is still refused, not silently dropped.
        $this->actingAs($this->staff)->put(route('admin.products.update', $manual->id), $this->filled([
            'variants' => [['id' => $offer->id, 'volume' => 100, 'price' => 1], ['volume' => 50, 'price' => 1]],
        ]))->assertSessionHasErrors('variants');
        $this->assertSame(1, $manual->variants()->count());
    }

    public function test_staff_order_keeps_working_on_a_product_with_an_old_fractional_price(): void
    {
        $manual = $this->manualProduct(['compare_at_price' => '750000.50']);
        $offer = $manual->variants()->create(['volume' => 100, 'price' => 200000, 'stock' => 0, 'is_active' => true]);

        $this->actingAs($this->staff)->put(route('admin.products.update', $manual->id), $this->filled([
            'variants' => [['id' => $offer->id, 'volume' => 100, 'price' => 200000]],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('750000.50', $manual->fresh()->compare_at_price);
        $this->assertSame('Wangi kayu hangat.', $manual->fresh()->description);
        $this->actingAs($this->staff)->get(route('admin.products.edit', $manual->id))
            ->assertSee('Harga masih ada pecahan. Minta Owner merapikan.')->assertDontSee('harga baru harus rupiah bulat');

        $offer->update(['price' => '150000.50']);
        $this->actingAs($this->staff)->put(route('admin.products.update', $manual->id), $this->filled([
            'variants' => [['id' => $offer->id, 'volume' => 100, 'price' => 150000]],
        ]))->assertSessionHasErrors(['variants.0.price' => 'Harga lama masih ada pecahan. Minta Owner merapikan harganya.']);
        $this->assertSame('150000.50', $offer->fresh()->price);
    }

    public function test_an_owner_price_change_made_during_a_staff_save_stands(): void
    {
        $manual = $this->manualProduct(['compare_at_price' => 300000]);
        $offer = $manual->variants()->create(['volume' => 100, 'price' => 200000, 'stock' => 0, 'is_active' => true]);

        // The staff request pinned the prices it read; the Owner saves new ones before the staff save takes the lock.
        $stale = ['name' => 'Manual Scent', 'is_best_seller' => false, 'compare_at_price' => '300000',
            'variants' => [['id' => $offer->id, 'volume' => 100, 'price' => '200000', 'stock' => 0]]];
        $offer->update(['price' => 220000]);
        $manual->update(['base_price' => 220000, 'compare_at_price' => 350000]);

        app(SaveProductEditor::class)->handle($stale, [], false, $this->staff, $manual);

        $this->assertSame('220000.00', $offer->fresh()->price);
        $this->assertSame('350000.00', $manual->fresh()->compare_at_price);
        $this->assertSame('220000.00', $manual->fresh()->base_price);
    }

    public function test_clearing_the_size_of_a_draft_that_has_an_offer_is_refused_not_ignored(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $product = $this->appDraft(['base_price' => 250000]);
        $offer = $product->variants()->create(['volume' => 50, 'price' => 250000, 'stock' => 0, 'is_active' => true]);

        foreach ([$this->staff, $owner] as $user) {
            $this->actingAs($user)->put(route('admin.products.update', $product->id), $this->filled([
                'variants' => [['id' => $offer->id, 'volume' => '', 'price' => '250000.00', 'stock' => 0]],
            ]))->assertSessionHasErrors('variants.0.volume');
            $this->assertSame(50, (int) $offer->fresh()->volume);
        }
    }

    public function test_staff_order_publishes_a_draft_whose_app_price_came_later(): void
    {
        // ORD-12 case: the draft was made without a price, the App has one now, the Website has no offer yet.
        $product = $this->appDraft(['base_price' => null], price: 450000);

        $this->actingAs($this->staff)->get(route('admin.products.edit', $product->id))->assertSee('value="450000"', false);
        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), $this->filled([
            'variants' => [['volume' => 50, 'price' => '']],
            'new_images' => [UploadedFile::fake()->image('c.jpg')],
            'publication_action' => Product::PUBLICATION_PUBLISHED,
        ]))->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame(Product::PUBLICATION_PUBLISHED, $product->publication_status);
        $this->assertSame('450000.00', $product->activeOffer->price);
        $this->assertSame(50, (int) $product->activeOffer->volume);
    }

    public function test_staff_order_gets_the_current_app_price_over_an_old_stored_one(): void
    {
        $product = $this->appDraft(['base_price' => 200000], price: 260000);

        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), $this->filled([
            'variants' => [['volume' => 50, 'price' => '200000']],
            'new_images' => [UploadedFile::fake()->image('d.jpg')],
            'publication_action' => Product::PUBLICATION_PUBLISHED,
        ]))->assertSessionHasNoErrors();

        $this->assertSame('260000.00', $product->fresh()->activeOffer->price);
    }

    public function test_staff_order_hears_when_a_typed_size_waits_for_a_price(): void
    {
        $manual = $this->manualProduct();

        $this->actingAs($this->staff)->put(route('admin.products.update', $manual->id), $this->filled(['variants' => [['volume' => 50, 'price' => '']]]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Perubahan tersimpan: Staff Scent EDP. Ukuran belum disimpan karena harga belum ada.');
    }

    public function test_a_product_archived_while_staff_saves_is_not_touched(): void
    {
        $product = $this->manualProduct(['publication_status' => Product::PUBLICATION_ARCHIVED]);
        $image = $this->image($product, 0, true);

        foreach ([
            fn () => app(SaveProductEditor::class)->handle(['name' => 'X', 'is_best_seller' => false], [], true, $this->staff, $product),
            fn () => app(SetPrimaryProductImage::class)->handle($product, $image->id, $this->staff),
            fn () => app(ArchiveProductImage::class)->handle($product, $image->id, $this->staff),
        ] as $call) {
            try {
                $call();
                $this->fail('Staff Order changed an archived product.');
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame(Product::PUBLICATION_ARCHIVED, $product->fresh()->publication_status);
        $this->assertSame('Manual Scent', $product->fresh()->name);
        $this->assertNotSoftDeleted($image);
    }

    public function test_staff_order_saves_a_draft_with_only_its_text_filled(): void
    {
        $product = $this->appDraft(['base_price' => 250000]);

        // The editor posts the read-only App price with an empty size; that must still save the text.
        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), [
            'name' => $product->name, 'description' => 'Baru sebagian.', 'variants' => [['volume' => '', 'price' => '250000.00', 'stock' => 0]],
            'publication_action' => 'save',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Baru sebagian.', $product->fresh()->description);
        $this->assertSame(Product::PUBLICATION_DRAFT, $product->fresh()->publication_status);
        $this->assertDatabaseCount('product_variants', 0);

        // Publishing still asks for the size, not for a price the App already has.
        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), $this->filled([
            'variants' => [['volume' => '', 'price' => '250000.00', 'stock' => 0]], 'publication_action' => Product::PUBLICATION_PUBLISHED,
        ]))->assertSessionHasErrors(['variants.0.volume' => 'Isi ukuran produk sebelum mempublikasikan produk.'])
            ->assertSessionDoesntHaveErrors('variants.0.price');
        $this->assertSame(Product::PUBLICATION_DRAFT, $product->fresh()->publication_status);
    }

    public function test_staff_order_manages_photos_of_open_products_but_not_archived_ones(): void
    {
        $product = $this->manualProduct();
        [$first, $second] = [$this->image($product, 0, true), $this->image($product, 1)];

        $this->actingAs($this->staff)->patch(route('admin.products.images.primary', [$product, $second]))->assertRedirect();
        $this->assertTrue($second->fresh()->is_primary);
        $this->actingAs($this->staff)->patch(route('admin.products.images.move', [$product, $second]), ['direction' => 'up'])->assertRedirect();
        $this->assertSame([$second->id, $first->id], $product->images()->pluck('id')->all());
        $this->actingAs($this->staff)->delete(route('admin.products.images.destroy', [$product, $first]))->assertRedirect();
        $this->assertSoftDeleted($first);

        $product->update(['publication_status' => Product::PUBLICATION_ARCHIVED, 'is_active' => false]);
        $this->actingAs($this->staff)->get(route('admin.products.edit', $product->id))->assertForbidden();
        $this->actingAs($this->staff)->put(route('admin.products.update', $product->id), $this->filled(['publication_action' => 'published']))->assertForbidden();
        $this->actingAs($this->staff)->patch(route('admin.products.images.primary', [$product, $second]))->assertForbidden();
        $this->actingAs($this->staff)->delete(route('admin.products.images.destroy', [$product, $second]))->assertForbidden();
        $this->assertSame(Product::PUBLICATION_ARCHIVED, $product->fresh()->publication_status);
        $this->assertNotSoftDeleted($second);
    }

    public function test_staff_order_product_list_hides_owner_only_tools(): void
    {
        $this->manualProduct(['name' => 'Produk Terbuka']);
        $this->manualProduct(['name' => 'Produk Arsip', 'publication_status' => Product::PUBLICATION_ARCHIVED]);

        $page = $this->actingAs($this->staff)->get(route('admin.products.index'))->assertOk();
        $page->assertSee('Produk Terbuka')->assertDontSee('Produk Arsip')
            ->assertDontSee('Tambah manual')->assertDontSee('Diarsipkan')->assertDontSee('Import CSV pelengkap')->assertDontSee('Data aplikasi')
            ->assertDontSee('aria-label="Arsipkan', false)
            ->assertSee('aria-label="Navigasi pesanan"', false)->assertSee('grid-cols-5', false);

        // The archive tab is the Owner's: Staff Order asking for it gets the normal list.
        $this->actingAs($this->staff)->get(route('admin.products.index', ['publication' => 'archived']))
            ->assertOk()->assertSee('Produk Terbuka')->assertDontSee('Produk Arsip');

        // Staff Order still has no Brand, Kategori, Import or Blog menu.
        foreach (['admin.brands.index', 'admin.categories.index', 'admin.shopee-imports.index', 'admin.blog-posts.index'] as $hidden) {
            $page->assertDontSee('href="'.route($hidden).'"', false);
        }
        $page->assertSee('href="'.route('admin.products.index').'"', false);
    }

    public function test_super_admin_keeps_price_and_archive_tools(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN])->fresh();
        $product = $this->manualProduct();
        $offer = $product->variants()->create(['volume' => 100, 'price' => 200000, 'stock' => 0, 'is_active' => true]);

        $this->actingAs($owner)->get(route('admin.products.index'))->assertSee('Tambah manual')->assertSee('Diarsipkan')
            ->assertSee('aria-label="Arsipkan', false);
        $this->actingAs($owner)->get(route('admin.products.edit', $product->id))->assertSee('name="compare_at_price"', false);

        $this->actingAs($owner)->put(route('admin.products.update', $product->id), $this->filled([
            'variants' => [['id' => $offer->id, 'volume' => 100, 'price' => 210000, 'stock' => 0]],
            'compare_at_price' => 260000,
        ]))->assertSessionHasNoErrors();

        $this->assertSame('210000.00', $offer->fresh()->price);
        $this->assertSame('260000.00', $product->fresh()->compare_at_price);
    }

    private function filled(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Staff Scent EDP', 'brand_id' => $this->brand->id, 'category_id' => $this->category->id,
            'description' => 'Wangi kayu hangat.', 'gender' => 'Pria',
            'top_notes' => 'Bergamot', 'middle_notes' => 'Mawar', 'base_notes' => 'Oud, Musk',
            'publication_action' => 'save',
        ], $overrides);
    }

    private function manualProduct(array $attributes = []): Product
    {
        return Product::create($attributes + [
            'name' => 'Manual Scent', 'publication_status' => Product::PUBLICATION_DRAFT, 'is_active' => false,
            'availability_source' => 'manual', 'availability_status' => Product::AVAILABILITY_AVAILABLE, 'availability_checked_at' => now(),
            'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []],
        ]);
    }

    private function appDraft(array $attributes = [], ?int $price = 250000): Product
    {
        $uuid = (string) Str::uuid();
        $product = Product::create($attributes + [
            'name' => 'App Scent EDP', 'brand_id' => $this->brand->id, 'publication_status' => Product::PUBLICATION_DRAFT, 'is_active' => false,
            'availability_source' => 'qammaris_app', 'availability_status' => Product::AVAILABILITY_AVAILABLE,
            'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []],
        ]);
        $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => $uuid]);
        DB::table('qammaris_app_products')->insert([
            'id' => $uuid, 'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
            'snapshot' => json_encode(['id' => $uuid, 'name' => 'App Scent EDP', 'brand' => 'Staff Brand', 'price' => $price,
                'availability' => 'available', 'hidden' => false, 'active' => true, 'source' => 'app']),
        ]);

        return $product;
    }

    private function image(Product $product, int $order, bool $primary = false): ProductImage
    {
        $path = 'products/staff-'.$order.'.jpg';
        Storage::disk(self::DISK)->put($path, 'image');

        return $product->images()->create(['image_path' => $path, 'is_primary' => $primary, 'sort_order' => $order]);
    }
}
