<?php

namespace App\Http\Requests\Admin;

use App\Support\OwnerApi\OwnerApi;
use Illuminate\Foundation\Http\FormRequest;

/** ORD-05: the name and note kept on a saved customer. */
class CustomerUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_if($this->route('customer')->anonymized_at !== null, 404);

        return (bool) $this->user()?->can('orders.manage');
    }

    protected function prepareForValidation(): void
    {
        OwnerApi::fillUnnamed($this, $this->route('customer')->only(['name', 'note']));
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama', 'note' => 'catatan'];
    }
}
