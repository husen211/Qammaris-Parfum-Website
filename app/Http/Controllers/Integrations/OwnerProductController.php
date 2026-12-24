<?php

namespace App\Http\Controllers\Integrations;

use App\Actions\Products\ArchiveProduct;
use App\Actions\Products\ArchiveProductImage;
use App\Actions\Products\MoveProductImage;
use App\Actions\Products\PublishProduct;
use App\Actions\Products\SaveProductEditor;
use App\Actions\Products\SetPrimaryProductImage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\OwnerProductStoreRequest;
use App\Http\Requests\Integrations\OwnerProductUpdateRequest;
use App\Models\Product;
use App\Support\OwnerApi\ProductData;
use App\Support\ProductList;
use App\Support\SearchMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** OWNER-API-01: the catalog for the Owner's assistant, saved and published by the same operations as the admin editor. */
class OwnerProductController extends Controller
{
    public function __construct(private ProductData $data) {}

    public function index(Request $request, ProductList $list): JsonResponse
    {
        $filters = $request->validate([
            'publication' => ['nullable', Rule::in(ProductList::PUBLICATIONS)],
            'availability' => ['nullable', Rule::in(ProductList::AVAILABILITIES)],
            'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')],
            'sort' => ['nullable', Rule::in(ProductList::SORTS)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $products = $list->query(['search' => SearchMatcher::term($filters['search'] ?? null)] + $filters)->paginate(25);

        return response()->json([
            'products' => $this->data->rows($products->getCollection()),
            'total' => $products->total(), 'page' => $products->currentPage(), 'pages' => $products->lastPage(),
            'counts' => $list->counts(),
        ]);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['product' => $this->data->detail($product)]);
    }

    public function store(OwnerProductStoreRequest $request, SaveProductEditor $save): JsonResponse
    {
        $product = $save->handle($request->editorData(), [], false, $request->user());

        return $this->data->changed($product, 'Draft dibuat: '.$product->name.'. Tambahkan foto, lalu terbitkan.', 201);
    }

    public function update(OwnerProductUpdateRequest $request, Product $product, SaveProductEditor $save): JsonResponse
    {
        $saved = $save->handle($request->editorData(), [], false, $request->user(), $product);

        return $this->data->changed($saved, 'Perubahan tersimpan: '.$saved->name.'.'
            .($request->sizeWaitsForPrice() ? ' Ukuran belum disimpan karena harga belum ada.' : ''));
    }

    public function publish(Request $request, Product $product, PublishProduct $publish): JsonResponse
    {
        if ($product->isPublished()) {
            return $this->data->changed($product, 'Produk ini sudah tayang.');
        }

        return $this->data->changed($publish->handle($product, $request->user()), 'Produk tayang: '.$product->name.'.');
    }

    public function archive(Request $request, Product $product, ArchiveProduct $archive): JsonResponse
    {
        $archive->handle($product, $request->user());

        return $this->data->changed($product, 'Produk diarsipkan: '.$product->name.'. Data dan fotonya tetap tersimpan.');
    }

    /** One photo, sent as the request body. The save is the editor's own, so its limits and cleanup apply. */
    public function addPhoto(OwnerProductUpdateRequest $request, Product $product, SaveProductEditor $save, SetPrimaryProductImage $setPrimary): JsonResponse
    {
        $request->validate(['new_images' => ['required'], 'primary' => ['sometimes', 'boolean']], ['new_images.required' => 'Kirim file fotonya (JPG, PNG, atau WebP).']);
        $saved = $save->handle($request->editorData(), $request->file('new_images'), false, $request->user(), $product);
        if ($request->boolean('primary')) {
            $setPrimary->handle($saved, (int) $saved->images()->max('id'), $request->user());
        }

        return $this->data->changed($saved, 'Foto ditambahkan ke '.$saved->name.'.');
    }

    public function primaryPhoto(Request $request, Product $product, int $photo, SetPrimaryProductImage $setPrimary): JsonResponse
    {
        $setPrimary->handle($product, $photo, $request->user());

        return $this->data->changed($product, 'Foto utama diganti.');
    }

    public function movePhoto(Request $request, Product $product, int $photo, MoveProductImage $move): JsonResponse
    {
        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);
        $move->handle($product, $photo, $data['direction'], $request->user());

        return $this->data->changed($product, 'Urutan foto diperbarui.');
    }

    public function removePhoto(Request $request, Product $product, int $photo, ArchiveProductImage $archive): JsonResponse
    {
        $archive->handle($product, $photo, $request->user());

        return $this->data->changed($product, 'Foto dikeluarkan dari produk. Filenya tetap disimpan.');
    }
}
