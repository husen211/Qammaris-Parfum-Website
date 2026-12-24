<?php

namespace App\Http\Requests\Admin;

use App\Models\OnlineOrder;
use App\Support\OwnerApi\OwnerApi;
use Illuminate\Support\Arr;

/**
 * V2 order details form: the ORD-01 rules without courier, tracking and payment fields, which V2 changes only
 * through its own operations (and which are therefore never in `validated()`).
 */
class OnlineOrderV2DetailsRequest extends OnlineOrderUpdateRequest
{
    use StaffDestinationRules;

    public function rules(): array
    {
        // ORD-33: luar kota names its kelurahan ("Daerah pengiriman") instead of a typed postcode.
        return $this->destinationRules($this->stored()) + Arr::except(parent::rules(), ['courier', 'courier_booked_by', 'tracking_number', 'payment_method']);
    }

    protected function prepareForValidation(): void
    {
        if (($order = $this->route('order')) instanceof OnlineOrder) {
            // The fields the rules read together; any other one may simply be left out.
            $sameDelivery = $this->input('fulfillment', $order->fulfillment) === $order->fulfillment;
            OwnerApi::fillUnnamed($this, $order->only(['customer_name', 'customer_phone', 'fulfillment', 'packaging', 'recorded_in_majoo', ...($sameDelivery ? ['address', 'wilayah_kode', 'location_url'] : [])]));
        }
        parent::prepareForValidation();
        $this->prepareDestination($this->stored());
    }

    public function attributes(): array
    {
        return ['wilayah_kode' => 'daerah pengiriman'] + parent::attributes();
    }

    public function messages(): array
    {
        return $this->destinationMessages() + parent::messages();
    }

    private function stored(): ?array
    {
        $order = $this->route('order');

        return $order instanceof OnlineOrder ? $order->only(['fulfillment', 'address', 'postcode', 'wilayah_kode']) : null;
    }
}
