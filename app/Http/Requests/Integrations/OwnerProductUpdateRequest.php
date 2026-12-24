<?php

namespace App\Http\Requests\Integrations;

use App\Http\Requests\Admin\ProductUpdateRequest;
use App\Models\Product;
use App\Support\OwnerApi\OwnerApi;
use App\Support\OwnerApi\ProductData;
use Illuminate\Support\Arr;

/** OWNER-API-01: the admin editor's save, naming only what changes. It never publishes; that is a step of its own. */
class OwnerProductUpdateRequest extends ProductUpdateRequest
{
    use OwnerProductFields {
        editorData as private everyField;
    }

    private const OFFER = ['size_ml', 'price', 'sku'];

    private const NOTES = ['top_notes', 'middle_notes', 'base_notes'];

    /** @var list<string> the parts this request does not touch */
    private array $untouched = [];

    protected function prepareForValidation(): void
    {
        /** @var Product $product */
        $product = $this->route('product');
        $this->untouched = [...($this->hasAny(self::OFFER) ? [] : ['variants']), ...($this->hasAny(self::NOTES) ? [] : self::NOTES)];
        $offer = $product->variants->firstWhere('is_active', true) ?? $product->variants->first();
        // Naming the availability means it was checked just now; the App refuses it for the products it manages.
        $this->merge(['publication_action' => 'save'] + ($this->has('availability_status') ? ['availability_confirmed' => true] : []));
        OwnerApi::fillUnnamed($this, $product->only(['name', 'description', 'brand_id', 'category_id', 'gender', 'compare_at_price', 'is_best_seller'])
            + ProductData::notes($product) + ['size_ml' => $offer?->volume, 'price' => $offer?->price, 'sku' => $offer?->sku]);
        $this->merge(['variants' => $this->offerInput($offer === null ? [] : $offer->only(['id', 'stock']))]);

        parent::prepareForValidation();
    }

    /** Saved again, an offer would be put back on sale and a note with a comma of its own would become two. */
    public function editorData(): array
    {
        return Arr::except($this->everyField(), $this->untouched);
    }
}
