<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Orders\OnlineOrderDetailRules;
use App\Models\OnlineOrder;
use App\Support\DeliveryPin;
use App\Support\MapsLink;
use App\Support\Rupiah;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OnlineOrderUpdateRequest extends FormRequest
{
    use OnlineOrderDetailRules;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('orders.manage');
    }

    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            // ORD-24: a pasted Sharelok, Google Maps link or coordinates; stored as the pin when it can be read.
            // Card #209: required and readable for Pengiriman Dalam Kota while a courier can still be sent to it.
            'location_url' => DeliveryPin::staffRules($this->input('fulfillment') === 'local_delivery' && $this->pinRequired(), $this->pinStillMatters() ? null : $this->route('order')?->location_url, $this->input('fulfillment') === 'intercity', $this->route('order')?->location_url),
            'courier' => ['nullable', Rule::in(array_keys(OnlineOrder::COURIERS))],
            'courier_booked_by' => ['required', Rule::in(array_keys(OnlineOrder::BOOKERS))],
            'tracking_number' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'regex:'.Rupiah::WHOLE_PRICE_PATTERN],
            'shipping_payer' => ['nullable', Rule::in(array_keys(OnlineOrder::SHIPPING_PAYERS))],
            'driver_funding' => ['nullable', Rule::in(array_keys(OnlineOrder::DRIVER_FUNDING))],
            'payment_method' => ['nullable', Rule::in(array_keys(OnlineOrder::PAYMENT_METHODS))],
            // POS-02: after the cutover the flag is never written, so saving details keeps it on older orders.
            'recorded_in_majoo' => config('orders.majoo_cashier') ? ['boolean'] : ['exclude'],
            'staff_note' => ['nullable', 'string', 'max:300'],
            // Once the customer has submitted, the core details may be corrected but not cleared.
        ] + $this->customerDetailRules($this->route('order')?->stage === OnlineOrder::STAGE_AWAITING_CUSTOMER ? 'nullable' : 'required');
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeCustomerDetails();
        $values = config('orders.majoo_cashier') ? ['recorded_in_majoo' => $this->boolean('recorded_in_majoo')] : [];
        foreach (['location_url', 'tracking_number', 'staff_note', 'shipping_fee'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $value = trim($value);
                $values[$field] = $value === '' ? null : ($field === 'shipping_fee' && preg_match('/^\d{1,3}(\.\d{3})+$/', $value) ? str_replace('.', '', $value) : $value);
            }
        }
        // ORD-24: a readable Sharelok / link / coordinates becomes the pin itself; anything else is checked as typed.
        if (isset($values['location_url']) && MapsLink::point($values['location_url'])) {
            $values['location_url'] = MapsLink::normalise($values['location_url']);
        }
        $this->merge($values);
    }

    public function attributes(): array
    {
        return $this->customerDetailAttributes() + [
            'location_url' => 'titik antar', 'courier' => 'kurir', 'tracking_number' => 'nomor resi',
            'shipping_fee' => 'ongkir', 'shipping_payer' => 'pembayar ongkir', 'driver_funding' => 'dana untuk driver',
            'payment_method' => 'metode pembayaran', 'staff_note' => 'catatan untuk staf',
        ];
    }

    public function messages(): array
    {
        return ['location_url.required' => DeliveryPin::REQUIRED] + $this->customerDetailMessages() + [
            'tracking_number.regex' => 'Nomor resi hanya berisi huruf, angka, atau tanda minus.',
            'shipping_fee.regex' => 'Ongkir harus rupiah bulat, misalnya 11500.',
            'shipping_fee.numeric' => 'Ongkir harus berupa angka, misalnya 11500.',
        ];
    }

    /** Card #209: whether a courier can still be sent to this order's pin (not handed over, closed or already booked). */
    private function pinStillMatters(): bool
    {
        return (bool) $this->route('order')?->pinStillMatters();
    }

    /** Owner 2026-12-06: not required while the customer books their own courier; a pin that is given is still checked. */
    private function pinRequired(): bool
    {
        return (bool) $this->route('order')?->staffFormNeedsPin();
    }
}
