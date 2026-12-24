<?php

namespace App\Http\Requests\Integrations;

/** OWNER-API-01: a product has one size and one price, so the assistant names them on the product itself. */
trait OwnerProductFields
{
    /**
     * The one offer of the admin form.
     *
     * @param  array{id?: int, stock?: int}  $kept
     */
    private function offerInput(array $kept = []): array
    {
        return [['volume' => $this->input('size_ml'), 'price' => $this->input('price'), 'sku' => $this->input('sku')] + $kept];
    }

    /** The form's checkbox is present or absent; here it is true or false. */
    public function editorData(): array
    {
        return ['is_best_seller' => $this->boolean('is_best_seller')] + parent::editorData();
    }
}
