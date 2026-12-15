<?php

namespace App\Http\Requests\Admin;

use App\Models\Product;
use App\Models\ProductExternalIdentity;
use App\Models\ProductImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProductUpdateRequest extends ProductEditorRequest
{
    private ?Product $current = null;

    private bool $resolved = false;

    private ?bool $appLinked = null;

    private bool $sizeWaitsForPrice = false;

    /** STAFF-CATALOG-01: Staff Order may edit and publish, but never an archived product. */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('products.edit', $this->currentProduct());
    }

    /**
     * STAFF-CATALOG-01: prices are not Staff Order work. Whatever the request carries, the sale price stays the App's
     * (or, for a manual product, the one the Owner set) and the compare price stays the Owner's; the SKU is left as is.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $product = $this->currentProduct();
        if ($product === null) {
            return;
        }
        $locked = ! $this->setsPrices();
        // The stored compare price is put back in editorData(); nothing posted reaches it or its checks.
        $merge = $locked ? ['compare_at_price' => null] : [];
        $variants = $this->input('variants');
        // SaveProductEditor saves the first offer whatever its key, so the pin works on that one; extra entries stay
        // in the request for the max:1 rule to refuse.
        $variants = is_array($variants) ? array_values($variants) : $variants;
        $offerInput = is_array($variants) && is_array($variants[0] ?? null) ? $variants[0] : null;

        if ($offerInput !== null && $locked) {
            // Always the product's own offer (one per product), whatever id was posted.
            $offer = $product->variants->firstWhere('is_active', true) ?? $product->variants->first();
            unset($offerInput['sku'], $offerInput['id']);
            if ($offer !== null) {
                $offerInput['id'] = $offer->id;
            }
            $offerInput['price'] = $offer?->price ?? $product->base_price;
        }
        // An App product is priced by the App (SyncSingleOffer); a draft made before its App price came still shows
        // an empty field, so the App price stands in for it.
        if ($offerInput !== null && ($appPrice = $this->appPrice()) !== null) {
            $offerInput['price'] = $appPrice;
        }
        // The editor posts a read-only price (App products, Staff Order) next to the size. A draft that has no offer
        // yet, saved with no size or with no price to go with it, keeps its text and photos instead of failing on
        // fields nobody can complete here; publishing still asks for both. A draft with an offer keeps the usual checks.
        $readOnlyPrice = $locked || $this->appLinked();
        if ($offerInput !== null && $readOnlyPrice && $product->variants->isEmpty()
            && (blank($offerInput['volume'] ?? null) || blank($offerInput['price'] ?? null))
            && $this->input('publication_action') !== Product::PUBLICATION_PUBLISHED && ! $product->isPublished()) {
            $this->sizeWaitsForPrice = ! blank($offerInput['volume'] ?? null);
            $offerInput['volume'] = null;
            $offerInput['price'] = null;
        }
        if ($offerInput !== null) {
            $variants[0] = $offerInput;
            $merge['variants'] = $variants;
        }
        $this->merge($merge);
    }

    /** A size was typed on a draft save but not kept, because the product has no price yet. */
    public function sizeWaitsForPrice(): bool
    {
        return $this->sizeWaitsForPrice;
    }

    public function editorData(): array
    {
        $data = parent::editorData();
        if (! $this->setsPrices()) {
            $data['compare_at_price'] = $this->currentProduct()?->compare_at_price;
        }

        return $data;
    }

    public function setsPrices(): bool
    {
        return (bool) $this->user()?->can('catalog.manage');
    }

    public function rules(): array
    {
        $product = $this->route('product');
        $productId = is_object($product) ? $product->getKey() : $product;
        $currentProduct = $this->currentProduct();
        $currentBrandId = $currentProduct?->brand_id;
        $currentCategoryId = $currentProduct?->category_id;
        $offerId = $this->input('variants.0.id');
        $publishing = $this->input('publication_action') === Product::PUBLICATION_PUBLISHED;
        $requiresCompleteProduct = $publishing || $currentProduct?->isPublished();

        return $this->editorRules($requiresCompleteProduct) + [
            'publication_action' => ['sometimes', Rule::in(['save', Product::PUBLICATION_PUBLISHED])],
            'brand_id' => [
                Rule::requiredIf($requiresCompleteProduct),
                'nullable',
                Rule::exists('brands', 'id')->where(function ($query) use ($currentBrandId, $publishing): void {
                    $query->where('is_active', true);

                    if (! $publishing && $currentBrandId) {
                        $query->orWhere('id', $currentBrandId);
                    }
                }),
            ],
            'category_id' => [
                Rule::requiredIf($requiresCompleteProduct),
                'nullable',
                Rule::exists('categories', 'id')->where(function ($query) use ($currentCategoryId, $publishing): void {
                    $query->where('is_active', true);

                    if (! $publishing && $currentCategoryId) {
                        $query->orWhere('id', $currentCategoryId);
                    }
                }),
            ],
            'availability_status' => [
                'sometimes',
                'required',
                Rule::in([
                    Product::AVAILABILITY_UNKNOWN,
                    Product::AVAILABILITY_AVAILABLE,
                    Product::AVAILABILITY_SOLD_OUT,
                ]),
                function (string $attribute, mixed $value, \Closure $fail) use ($currentProduct): void {
                    if ($currentProduct?->availability_source === 'qammaris_app'
                        && ($value !== $currentProduct->availability_status || $this->boolean('availability_confirmed'))) {
                        $fail('Availability produk ini dikelola aplikasi Qammaris.');
                    }
                },
            ],
            'availability_confirmed' => ['sometimes', 'boolean'],
            'variants.*.id' => [
                'nullable',
                'integer',
                'distinct',
                Rule::exists('product_variants', 'id')
                    ->where(fn ($query) => $query->where('product_id', $productId)),
            ],
            'variants.*.sku' => [
                'nullable',
                'string',
                'max:255',
                'distinct',
                Rule::unique('product_variants', 'sku')->ignore($offerId),
            ],
            'new_images' => ['nullable', 'array', 'max:'.ProductImage::MAX_PER_PRODUCT],
            'new_images.*' => ['image', 'mimes:jpeg,png,jpg,webp', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        if ($this->setsPrices()) {
            return parent::messages();
        }
        $missing = $this->appLinked() ? 'Harga belum ada di Qammaris App.' : 'Harga produk ini diisi Owner.';

        return ['variants.*.price.required' => $missing, 'variants.*.price.required_with' => $missing,
            'variants.*.price.regex' => 'Harga lama masih ada pecahan. Minta Owner merapikan harganya.'] + parent::messages();
    }

    public function after(): array
    {
        // The compare-price check judges a value Staff Order cannot change, so it only runs for those who set prices.
        return [...($this->setsPrices() ? parent::after() : []),
            function (Validator $validator): void {
                $this->validateImageLimit($validator);
                $this->validatePrimaryImageForPublish($validator);
            },
        ];
    }

    private function validateImageLimit(Validator $validator): void
    {
        $newImageCount = count($this->file('new_images', []));

        if ($newImageCount === 0) {
            return;
        }

        $product = $this->route('product');
        $productId = $product instanceof Product ? $product->getKey() : $product;
        $existingImageCount = Product::whereKey($productId)->first()?->images()->count() ?? 0;

        if ($existingImageCount + $newImageCount > ProductImage::MAX_PER_PRODUCT) {
            $validator->errors()->add(
                'new_images',
                'Produk hanya boleh memiliki maksimum tiga gambar.'
            );
        }
    }

    private function validatePrimaryImageForPublish(Validator $validator): void
    {
        if ($this->input('publication_action') !== Product::PUBLICATION_PUBLISHED) {
            return;
        }

        $product = $this->route('product');
        $productId = $product instanceof Product ? $product->getKey() : $product;
        $hasPrimaryImage = Product::whereKey($productId)
            ->whereHas('primaryImage')
            ->exists();

        if (! $hasPrimaryImage && count($this->file('new_images', [])) === 0) {
            $validator->errors()->add(
                'new_images',
                'Tambahkan foto utama sebelum mempublikasikan produk.'
            );
        }
    }

    private function currentProduct(): ?Product
    {
        $product = $this->route('product');
        if ($product instanceof Product) {
            return $product;
        }
        if (! $this->resolved) {
            $this->current = Product::with('variants')->find($product);
            $this->resolved = true;
        }

        return $this->current;
    }

    private function appLinked(): bool
    {
        return $this->appLinked ??= (bool) $this->currentProduct()?->externalIdentities()
            ->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)->exists();
    }

    /** The App's current valid price for a connected product, the one SyncSingleOffer will save; otherwise null. */
    private function appPrice(): ?int
    {
        if (! $this->appLinked()) {
            return null;
        }
        $uuid = $this->currentProduct()->externalIdentities()->where('provider', ProductExternalIdentity::PROVIDER_QAMMARIS_APP)->value('external_product_id');
        $raw = DB::table('qammaris_app_products')->where('id', $uuid)->value('snapshot');
        $source = $raw ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : null;
        $price = $source['price'] ?? null;

        return $source && ! ($source['hidden'] ?? true) && is_int($price) && $price > 0 && $price <= 99999999 ? $price : null;
    }
}
