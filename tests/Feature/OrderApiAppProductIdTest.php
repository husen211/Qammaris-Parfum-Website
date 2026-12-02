<?php

namespace Tests\Feature;

use App\Actions\Products\FollowQammarisAppMerge;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Support\OrderApi\OrderSerializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsV2Orders;
use Tests\Concerns\SignsOrderApiRequests;
use Tests\TestCase;

/** Contract r4.6 (Owner 2026-12-02, POS cutover): each order line carries the App UUID its product holds now. */
class OrderApiAppProductIdTest extends TestCase
{
    use BuildsV2Orders, RefreshDatabase, SignsOrderApiRequests;

    private const UUID_A = '6f1c2d3e-4a5b-4c6d-8e7f-90a1b2c3d4e5';

    private const UUID_B = '0b9a8c7d-6e5f-4a3b-9c2d-1e0f2a3b4c5d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableOrderApi();
    }

    public function test_a_linked_line_carries_its_app_uuid_and_unlinked_lines_carry_null(): void
    {
        $order = $this->v2Order('pickup');
        [$linked, $shopeeOnly] = $order->items->map(fn ($item) => Product::find($item->product_id))->all();
        $linked->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => self::UUID_A]);
        $shopeeOnly->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_SHOPEE, 'external_product_id' => 'SHP-1']);
        $manual = $this->extraLine($order, 'API Manual');

        $data = $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');

        $byProduct = collect($data->items)->mapWithKeys(fn ($line) => [$line->product_id => $line->app_product_id]);
        $this->assertSame([$linked->id => self::UUID_A, $shopeeOnly->id => null, $manual->id => null], $byProduct->all());
    }

    public function test_a_line_whose_product_was_deleted_carries_null(): void
    {
        $order = $this->v2Order('pickup');
        $productId = $order->items->first()->product_id;
        DB::table('product_variants')->where('product_id', $productId)->delete();
        DB::table('products')->where('id', $productId)->delete();

        $data = $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');

        $this->assertNull(collect($data->items)->firstWhere('product_id', $productId)->app_product_id);
    }

    public function test_a_merged_product_serves_the_identity_it_holds_now(): void
    {
        $order = $this->v2Order('pickup');
        $product = Product::find($order->items->first()->product_id);
        $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => self::UUID_A]);
        $this->assertSame(self::UUID_A, $this->lineUuid($order, $product->id));

        // ORD-12: an App draft can be ordered; the App later merges it into another App product.
        $product->forceFill(['publication_status' => Product::PUBLICATION_DRAFT])->save();
        $this->assertSame('followed_merge', app(FollowQammarisAppMerge::class)->handle($product, ['id' => self::UUID_A, 'merged_into' => self::UUID_B]));

        $this->assertSame(self::UUID_B, $this->lineUuid($order, $product->id));
    }

    public function test_the_order_detail_runs_the_same_number_of_queries_for_two_or_thirty_lines(): void
    {
        $small = $this->v2Order('pickup');
        $large = $this->v2Order('pickup');
        foreach (range(1, 28) as $i) {
            $product = $this->extraLine($large, "API Line {$i}");
            $product->externalIdentities()->create(['provider' => ProductExternalIdentity::PROVIDER_QAMMARIS_APP, 'external_product_id' => sprintf('6f1c2d3e-4a5b-4c6d-8e7f-%012d', $i)]);
        }

        $count = function (OnlineOrder $order): int {
            $fresh = OnlineOrder::query()->findOrFail($order->id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $data = OrderSerializer::order($fresh);
            DB::disableQueryLog();
            $this->assertNotNull($data['items']);

            return count(DB::getQueryLog());
        };

        $this->assertSame($count($small), $count($large));
        $this->assertCount(30, OrderSerializer::order(OnlineOrder::query()->findOrFail($large->id))['items']);
    }

    private function lineUuid(OnlineOrder $order, int $productId): ?string
    {
        $data = $this->assertMatchesApiSchema($this->orderApi('GET', '/orders/'.$order->public_id)->assertOk(), 'Order');

        return collect($data->items)->firstWhere('product_id', $productId)->app_product_id;
    }

    /** Adds a line for a new catalog product without App identity (a manual product). */
    private function extraLine(OnlineOrder $order, string $name): Product
    {
        $product = Product::create([
            'name' => $name, 'brand_id' => Product::first()->brand_id, 'category_id' => Product::first()->category_id, 'description' => 'Synthetic',
            'fragrance_notes' => ['top' => [], 'middle' => [], 'base' => []], 'gender' => 'Unisex', 'base_price' => 10000,
            'publication_status' => 'published', 'is_active' => true, 'availability_source' => 'manual',
            'availability_status' => 'available', 'availability_checked_at' => now(),
        ]);
        $variant = $product->variants()->create(['volume' => 50, 'price' => 10000, 'stock' => 0, 'is_active' => true]);
        $order->items()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id, 'brand_name' => 'API Brand', 'product_name' => $name,
            'volume' => 50, 'unit_price' => 10000, 'quantity' => 1, 'weight_grams' => 100,
        ]);

        return $product;
    }
}
