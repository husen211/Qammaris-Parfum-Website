<?php

namespace App\Http\Requests\Admin;

use App\Actions\Orders\CreateOnlineOrder;
use App\Http\Requests\Orders\OnlineOrderDetailRules;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Support\DeliveryPin;
use App\Support\MapsLink;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OnlineOrderStoreRequest extends FormRequest
{
    use OnlineOrderDetailRules, StaffDestinationRules;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('orders.manage');
    }

    public function rules(): array
    {
        // ORD-23/24: the pin from the map, or a pasted Sharelok / Google Maps link / coordinates.
        // Card #209: required and readable for Pengiriman Dalam Kota, and never a point on the store.
        $customer = $this->boolean('fill_customer') ? $this->customerDetailRules()
            + ['location_url' => DeliveryPin::staffRules(OnlineOrder::pinsDeliveries() && $this->input('fulfillment') === 'local_delivery', anywhere: $this->input('fulfillment') === 'intercity')]
            + $this->destinationRules(null) : [];

        return [
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.variant_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'fill_customer' => ['boolean'],
            // OWNER-API-01: without one, the same order asked again under another Idempotency-Key would be made twice.
            'submission_token' => [Rule::requiredIf(OwnerApi::handles($this)), 'nullable', 'uuid'],
            // ORD-02d: where the chat came from, and an explicitly chosen repeat customer / saved address.
            'source' => ['nullable', Rule::in(array_keys(CreateOnlineOrder::SOURCES))],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'customer_address_id' => ['nullable', 'integer', 'min:1'],
        ] + $customer;
    }

    /** @return array{source: string, customer_id: ?int, customer_address_id: ?int} */
    public function options(): array
    {
        $customerId = $this->validated('customer_id');

        return [
            'source' => $this->validated('source') ?? 'whatsapp',
            'customer_id' => $customerId === null ? null : (int) $customerId,
            'customer_address_id' => $customerId === null || $this->validated('customer_address_id') === null ? null : (int) $this->validated('customer_address_id'),
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->boolean('fill_customer')) {
            $this->normalizeCustomerDetails();
            // ORD-24: a readable Sharelok / link / coordinates becomes the pin itself.
            $location = is_string($this->input('location_url')) ? trim($this->input('location_url')) : null;
            // Card #209: a chosen saved address brings its own pin, checked like a pasted one.
            if (blank($location) && $this->filled('customer_id') && $this->filled('customer_address_id')) {
                $location = CustomerAddress::query()->whereKey((int) $this->input('customer_address_id'))->where('customer_id', (int) $this->input('customer_id'))
                    ->whereNull('archived_at')->value('location_url');
            }
            $this->merge(['location_url' => blank($location) ? null : (MapsLink::point($location) ? MapsLink::normalise($location) : $location)]);
            // ORD-33: a chosen saved luar kota address brings its kelurahan too (one saved before ORD-33 has none).
            if (blank($this->input('wilayah_kode')) && $this->filled('customer_id') && $this->filled('customer_address_id')) {
                $this->merge(['wilayah_kode' => CustomerAddress::query()->whereKey((int) $this->input('customer_address_id'))->where('customer_id', (int) $this->input('customer_id'))
                    ->whereNull('archived_at')->where('type', 'intercity')->value('wilayah_kode')]);
            }
            $this->prepareDestination(null);
        }
    }

    /** @return array<int, int> */
    public function lines(): array
    {
        return collect($this->validated('items'))->mapWithKeys(fn ($item) => [(int) $item['variant_id'] => (int) $item['quantity']])->all();
    }

    public function submissionToken(): ?string
    {
        return $this->validated('submission_token');
    }

    public function customer(): ?array
    {
        return $this->boolean('fill_customer')
            ? $this->safe()->only(['customer_name', 'customer_phone', 'fulfillment', 'address', 'postcode', 'wilayah_kode', 'packaging', 'customer_note', 'location_url'])
            : null;
    }

    public function attributes(): array
    {
        return $this->customerDetailAttributes() + ['wilayah_kode' => 'daerah pengiriman', 'items' => 'produk', 'items.*.quantity' => 'jumlah', 'location_url' => 'titik antar'];
    }

    public function messages(): array
    {
        return ['location_url.required' => DeliveryPin::REQUIRED] + $this->destinationMessages() + $this->customerDetailMessages() + [
            'items.required' => 'Pilih minimal satu produk.',
            'items.*.variant_id.distinct' => 'Produk yang sama dipilih dua kali; ubah jumlahnya saja.',
            'items.*.quantity.min' => 'Jumlah minimal 1.',
            'items.*.quantity.max' => 'Jumlah maksimal 99.',
        ];
    }
}
