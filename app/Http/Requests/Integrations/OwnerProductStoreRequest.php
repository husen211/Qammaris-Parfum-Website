<?php

namespace App\Http\Requests\Integrations;

use App\Http\Requests\Admin\ProductStoreRequest;
use App\Models\Product;

/** OWNER-API-01: a new product starts as a draft; its photos and publishing it are steps of their own. */
class OwnerProductStoreRequest extends ProductStoreRequest
{
    use OwnerProductFields;

    protected function prepareForValidation(): void
    {
        $this->merge(['publication_action' => Product::PUBLICATION_DRAFT, 'variants' => $this->offerInput()]);

        parent::prepareForValidation();
    }
}
