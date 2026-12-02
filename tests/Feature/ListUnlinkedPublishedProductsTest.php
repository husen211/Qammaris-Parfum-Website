<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductExternalIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\BuildsV2Orders;
use Tests\TestCase;

/** POS-03: read-only list of products customers can order that have no Qammaris App UUID. */
class ListUnlinkedPublishedProductsTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('app/private/test-unlinked-'.uniqid());
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_it_lists_only_published_products_without_an_app_uuid_and_writes_nothing(): void
    {
        // v2Order makes two published products ("API Alpha", "API Beta") and one order holding both.
        $order = $this->v2Order('pickup');
        [$alpha, $beta] = $order->items->map(fn ($item) => Product::find($item->product_id))->all();
        $alpha->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => '6f1c2d3e-4a5b-4c6d-8e7f-90a1b2c3d4e5']);
        $beta->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_SHOPEE, 'external_product_id' => 'SHP-1']);
        $beta->images()->create(['image_path' => 'products/beta.webp', 'is_primary' => true, 'sort_order' => 0]);
        $this->v2Order('pickup'); // a second order with Beta
        $draft = $this->product('Draft Gamma', ['publication_status' => Product::PUBLICATION_DRAFT, 'is_active' => false]);
        $hidden = $this->product('Hidden Delta');
        DB::table('products')->where('id', $hidden->id)->update(['qammaris_app_hidden' => true]);
        $soldOut = $this->product('=Epsilon Sold Out', ['availability_status' => Product::AVAILABILITY_SOLD_OUT]);

        $before = $this->snapshot();
        $csv = $this->dir.'/unlinked.csv';
        $this->artisan('qammaris-app:unlinked-published', ['--csv' => $csv])
            ->expectsTable(['id', 'name', 'brand', 'size_ml', 'slug', 'availability', 'photo', 'website_orders'], [
                [$beta->id, 'API Beta', 'API Brand', '50', $beta->slug, 'tersedia', 'ya', 2],
                [$soldOut->id, '=Epsilon Sold Out', 'API Brand', '50', $soldOut->slug, 'habis', 'tidak', 0],
            ])
            ->expectsOutputToContain('2 produk tayang tanpa UUID Qammaris App')
            ->assertSuccessful();
        $this->assertSame($before, $this->snapshot(), 'Read-only');

        $lines = array_map('str_getcsv', explode("\n", trim(substr(file_get_contents($csv), 3))));
        $this->assertSame('id', $lines[0][0]);
        $this->assertCount(3, $lines);
        $this->assertSame([(string) $soldOut->id, "'=Epsilon Sold Out"], array_slice($lines[2], 0, 2), 'Spreadsheet formulas are neutralised');
        $this->assertNotContains((string) $draft->id, array_column($lines, 0));
        $this->assertNotContains((string) $hidden->id, array_column($lines, 0));
    }

    public function test_it_refuses_a_csv_outside_storage_private_or_an_existing_file(): void
    {
        $this->artisan('qammaris-app:unlinked-published', ['--csv' => base_path('unlinked.csv')])->assertFailed();
        File::put($this->dir.'/exists.csv', 'x');
        $this->artisan('qammaris-app:unlinked-published', ['--csv' => $this->dir.'/exists.csv'])->assertFailed();
        $this->assertSame('x', File::get($this->dir.'/exists.csv'));
        $this->assertFileDoesNotExist(base_path('unlinked.csv'));
    }

    public function test_an_all_linked_catalog_says_so(): void
    {
        $this->artisan('qammaris-app:unlinked-published')
            ->expectsOutputToContain('Semua produk yang tayang sudah terhubung ke Qammaris App.')
            ->assertSuccessful();
    }

    private function product(string $name, array $attributes = []): Product
    {
        $existing = Product::first();
        $product = Product::create($attributes + [
            'name' => $name, 'brand_id' => $existing->brand_id, 'category_id' => $existing->category_id, 'description' => 'Synthetic',
            'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []], 'gender' => 'Unisex', 'base_price' => 10000,
            'publication_status' => Product::PUBLICATION_PUBLISHED, 'is_active' => true, 'availability_source' => 'manual',
            'availability_status' => Product::AVAILABILITY_AVAILABLE, 'availability_checked_at' => now(),
        ]);
        $product->variants()->create(['volume' => 50, 'price' => 10000, 'stock' => 0, 'is_active' => true]);

        return $product;
    }

    private function snapshot(): array
    {
        return array_map(fn (string $table) => json_encode(DB::table($table)->orderBy('id')->get()), ['products', 'product_external_identities', 'product_images', 'online_orders', 'online_order_items']);
    }
}
