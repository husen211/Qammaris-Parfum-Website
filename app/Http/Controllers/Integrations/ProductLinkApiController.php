<?php

namespace App\Http\Controllers\Integrations;

use App\Exceptions\OrderApi\OrderApiException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Services\ProductListThumbnails;
use App\Services\ProductMediaStorage;
use App\Services\ProductThumbnails;
use App\Support\OrderApi\OrderApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * WAIT-02: public product page URLs for App product ids, so the App Daftar Tunggu message links to the product.
 * Read-only and outside the frozen Order API OpenAPI baseline; ids that no customer can open are left out.
 * POS-PHOTO-01: each row also carries the primary photo (`image_url`) and its 320 px WebP (`thumbnail_url`) for the
 * Qammaris POS grid; null when there is no photo or the thumbnail is not generated yet. Nothing is generated here.
 * POS-PHOTO-02: `thumbnail_small_url` is the 128 px WebP for the Qammaris App product rows, null on the same terms.
 * QAASI-DESC-01: with `include=description` each row also carries the public description as plain text (`description`, cut
 * at 3,000 characters) and the filled fragrance note groups (`notes`), so the App assistant can answer aroma questions from
 * the product page text. Both are null when empty. Without the parameter the rows are unchanged (the POS photo sync).
 */
class ProductLinkApiController extends Controller
{
    private const MAX_IDS = 50;

    private const DESCRIPTION_MAX = 3000;

    private const NOTE_GROUPS = ['top', 'middle', 'base'];

    public function __construct(private ProductMediaStorage $media, private ProductThumbnails $thumbnails, private ProductListThumbnails $listThumbnails) {}

    public function __invoke(Request $request): JsonResponse
    {
        $raw = $request->query('app_product_ids');
        $ids = is_string($raw) && $raw !== '' ? explode(',', $raw) : [];
        if ($ids === [] || count($ids) > self::MAX_IDS
            || array_filter($ids, fn ($id) => preg_match('/^[A-Za-z0-9_-]{1,128}$/', $id) !== 1) !== []) {
            throw new OrderApiException(422, 'validation_failed', 'Parameter tidak valid.', [
                'fields' => ['app_product_ids' => '1–50 id dipisah koma, masing-masing 1–128 karakter (huruf, angka, - atau _)'],
            ]);
        }
        $include = $request->query('include');
        if ($include !== null && $include !== 'description') {
            throw new OrderApiException(422, 'validation_failed', 'Parameter tidak valid.', [
                'fields' => ['include' => 'Hanya "description".'],
            ]);
        }
        $withDescription = $include === 'description';
        $ids = array_values(array_unique($ids));

        $products = ProductExternalIdentity::query()
            ->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)
            ->whereIn('external_product_id', $ids)
            ->whereHas('product', fn ($query) => $query->published())
            ->with([$withDescription ? 'product:id,slug,description,fragrance_notes' : 'product:id,slug', 'product.primaryImage:id,product_id,image_path'])
            ->get()
            ->mapWithKeys(fn ($identity) => [$identity->external_product_id => $identity->product]);

        return OrderApiResponse::json($request, ['data' => collect($ids)
            ->filter(fn ($id) => $products->has($id))
            ->map(fn ($id) => ['app_product_id' => $id, 'url' => route('products.show', $products[$id]->slug), ...$this->photo($products[$id]->primaryImage?->image_path),
                ...($withDescription ? $this->description($products[$id]) : [])])
            ->values()->all()]);
    }

    /** @return array{image_url: ?string, thumbnail_url: ?string, thumbnail_small_url: ?string} */
    private function photo(?string $imagePath): array
    {
        $image = $this->media->url($imagePath);

        return [
            'image_url' => $image,
            'thumbnail_url' => $image === null ? null : $this->thumbnails->url($imagePath),
            'thumbnail_small_url' => $image === null ? null : $this->listThumbnails->url($imagePath),
        ];
    }

    /** @return array{description: ?string, notes: ?array<string, list<string>>} */
    private function description(Product $product): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $product->description));
        $stored = is_array($product->fragrance_notes) ? $product->fragrance_notes : [];
        $notes = [];
        foreach (self::NOTE_GROUPS as $group) {
            $values = collect(is_array($stored[$group] ?? null) ? $stored[$group] : [$stored[$group] ?? null])
                ->filter(fn ($value) => is_string($value))->map(fn (string $value) => trim($value))
                ->filter(fn (string $value) => $value !== '')->values()->all();
            if ($values !== []) {
                $notes[$group] = $values;
            }
        }

        return ['description' => $text === '' ? null : Str::limit($text, self::DESCRIPTION_MAX), 'notes' => $notes === [] ? null : $notes];
    }
}
