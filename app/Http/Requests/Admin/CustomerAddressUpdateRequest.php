<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Orders\OnlineOrderDetailRules;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Support\DeliveryPin;
use App\Support\MapsLink;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ORD-31: staff edit a saved address. The address and kode pos follow the order forms' rules (OnlineOrderDetailRules),
 * the label the rule of saving an address (OnlineOrderCustomers::saveAddress), and the pin the admin forms' rule
 * (DeliveryPin::staffRules). The pin stays optional, as when an address is saved at handover: an order that reuses
 * the address still asks for a pin for Pengiriman Dalam Kota.
 */
class CustomerAddressUpdateRequest extends FormRequest
{
    use OnlineOrderDetailRules, StaffDestinationRules;

    /** Its own bag, so the page's other forms (and their alert) do not show this form's errors. */
    protected $errorBag = 'address';

    public function authorize(): bool
    {
        $customer = $this->route('customer');
        $address = $this->route('address');
        // Scoped to its customer before anything is validated: another customer's address is not found.
        abort_unless($customer instanceof Customer && $address instanceof CustomerAddress
            && $customer->anonymized_at === null && $address->customer_id === $customer->id, 404);

        return (bool) $this->user()?->can('orders.manage');
    }

    public function rules(): array
    {
        $details = $this->customerDetailRules();
        // A saved address always has text (an address saved at handover from a pin alone reads "Lokasi Sharelok").
        $address = array_values(array_diff($details['address'], ['nullable']));

        return [
            'label' => ['required', 'string', 'max:40'],
            'fulfillment' => ['required', Rule::in(array_values(CustomerAddress::TYPES))],
            'address' => ['required', ...$address],
            'location_url' => DeliveryPin::staffRules(false),
        ] + $this->destinationRules($this->stored());
    }

    protected function prepareForValidation(): void
    {
        $this->fillUnnamed();
        $this->normalizeCustomerDetails();
        $values = [];
        foreach (['label', 'location_url'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
                $values[$field] = $value === '' ? null : $value;
            }
        }
        // ORD-24: a readable Sharelok / link / coordinates becomes the pin itself, as in the order forms.
        if (isset($values['location_url']) && MapsLink::point($values['location_url'])) {
            $values['location_url'] = MapsLink::normalise($values['location_url']);
        }
        $this->merge($values);
        $this->prepareDestination($this->stored());
    }

    /** OWNER-API-01: an address that moves between Palu and another city needs its own text, area and pin. */
    private function fillUnnamed(): void
    {
        $address = $this->route('address');
        $type = CustomerAddress::TYPES[$address->type] ?? null;
        OwnerApi::fillUnnamed($this, ['label' => $address->label, 'fulfillment' => $type]
            + ($this->input('fulfillment', $type) === $type ? $address->only(['address', 'wilayah_kode', 'location_url']) : []));
    }

    /** ORD-33: the address as saved, so one from before the kelurahan list keeps its postcode while its text stays. */
    private function stored(): ?array
    {
        $address = $this->route('address');

        return $address instanceof CustomerAddress ? ['fulfillment' => CustomerAddress::TYPES[$address->type] ?? null, 'address' => $address->address,
            'postcode' => $address->postcode, 'wilayah_kode' => $address->wilayah_kode] : null;
    }

    /**
     * A refused save goes back to the customer page, where its form reopens and its first invalid field takes the
     * focus (and scrolls into view). No `#alamat-…` here: the browser's jump to a fragment would take that focus away.
     */
    protected function getRedirectUrl(): string
    {
        return route('admin.customers.show', $this->route('customer'));
    }

    /** @return array{label: string, type: string, address: string, postcode: ?string, wilayah_kode: ?string, location_url: ?string} */
    public function address(): array
    {
        $data = $this->validated();

        return [
            'label' => $data['label'],
            'type' => (string) array_search($data['fulfillment'], CustomerAddress::TYPES, true),
            'address' => $data['address'],
            'postcode' => $data['fulfillment'] === 'intercity' ? ($data['postcode'] ?? null) : null,
            'wilayah_kode' => $data['fulfillment'] === 'intercity' ? ($data['wilayah_kode'] ?? null) : null,
            'location_url' => $data['location_url'] ?? null,
        ];
    }

    public function attributes(): array
    {
        return $this->customerDetailAttributes() + ['wilayah_kode' => 'daerah pengiriman', 'label' => 'nama alamat', 'fulfillment' => 'jenis alamat', 'location_url' => 'titik antar'];
    }

    public function messages(): array
    {
        return $this->destinationMessages() + $this->customerDetailMessages() + [
            'label.required' => 'Beri nama alamat, misalnya Rumah atau Kantor.',
            'fulfillment.required' => 'Pilih Dalam kota atau Luar kota.',
            'fulfillment.in' => 'Pilih Dalam kota atau Luar kota.',
            'address.required' => 'Isi alamat.',
            'address.min' => 'Alamat minimal :min karakter.',
            'label.max' => 'Nama alamat maksimal :max karakter.',
        ];
    }
}
