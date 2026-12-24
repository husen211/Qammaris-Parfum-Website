<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BrandStoreRequest;
use App\Http\Requests\Admin\BrandUpdateRequest;
use App\Http\Requests\Admin\CategoryStoreRequest;
use App\Http\Requests\Admin\CategoryUpdateRequest;
use App\Jobs\SyncQammarisAppProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Services\QammarisAppClient;
use App\Support\CatalogAvailability;
use App\Support\OwnerApi\OwnerApi;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** OWNER-API-01: what products are filed under (brands, categories) and the feed that brings them from Qammaris App. */
class OwnerCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $feed = DB::table('qammaris_app_sync_states')->where('id', 'products')->first();

        return response()->json([
            'brands' => Brand::query()->withCount('products')->orderBy('name')->get()->map(fn (Brand $brand) => $this->entry($brand)),
            'categories' => Category::query()->withCount('products')->orderBy('name')->get()->map(fn (Category $category) => $this->entry($category)),
            'app_sync' => [
                'last_synced_at' => $feed?->last_synced_at === null ? null : OwnerApi::time(Carbon::parse($feed->last_synced_at)),
                'late' => CatalogAvailability::syncIsStale(),
                'error' => $feed?->last_error,
            ],
        ]);
    }

    public function storeBrand(BrandStoreRequest $request): JsonResponse
    {
        return $this->saved('brand', Brand::create($request->validated()), 'Merek dibuat', 201);
    }

    public function updateBrand(BrandUpdateRequest $request, Brand $brand): JsonResponse
    {
        $brand->update($request->validated());

        return $this->saved('brand', $brand, 'Merek disimpan');
    }

    public function storeCategory(CategoryStoreRequest $request): JsonResponse
    {
        return $this->saved('category', Category::create($request->validated()), 'Kategori dibuat', 201);
    }

    public function updateCategory(CategoryUpdateRequest $request, Category $category): JsonResponse
    {
        $category->update($request->validated());

        return $this->saved('category', $category, 'Kategori disimpan');
    }

    public function sync(QammarisAppClient $client): JsonResponse
    {
        if (! $client->configured()) {
            throw new DomainException('Koneksi aplikasi belum dikonfigurasi.');
        }
        SyncQammarisAppProducts::dispatch()->afterCommit();

        return response()->json(['message' => 'Sinkronisasi produk dari Qammaris App masuk antrean. Hasilnya terlihat dalam beberapa menit.'], 202);
    }

    private function saved(string $kind, Brand|Category $entry, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message.': '.$entry->name.'.', $kind => $this->entry($entry->loadCount('products'))], $status);
    }

    private function entry(Brand|Category $entry): array
    {
        return $entry->only(['id', 'name', 'description', 'is_active']) + ['products' => $entry->products_count];
    }
}
