<?php

namespace App\Actions\Orders;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Models\User;
use App\Support\DeliveryPin;
use Illuminate\Support\Str;

/**
 * ORD-05: customers are remembered automatically. The same WhatsApp number is the same customer (Owner
 * 2026-10-21); staff can still move an order to another customer by hand. MEMBER-03: the customer is the buyer, not a
 * recipient who did not order. Runs inside the caller's order transaction, and the caller saves the order.
 */
final class RememberCustomer
{
    /** History note; none names the customer, because the history outlives a customer whose data is removed. */
    public const CREATED = 'Pelanggan baru tersimpan';

    /**
     * Links a V2 order with a name and a valid number to its customer, creating the customer when new. A buyer known only
     * by number is linked to a customer who already has it; a new one waits for a name.
     * $actorType names who caused it in the history when there is no signed-in actor (the backfill uses "admin").
     */
    public function link(OnlineOrder $order, ?User $actor, ?string $actorType = null): ?Customer
    {
        $phone = MemberBenefits::memberPhone($order);
        $name = $order->buyerName();
        if (! $order->isV2() || $order->customer_id !== null || $phone === null || (blank($name) && ! $order->hasOtherBuyer())) {
            return null;
        }
        $customer = Customer::where('phone', $phone)->whereNull('anonymized_at')->orderByDesc('updated_at')->orderByDesc('id')->first();
        if ($customer === null && blank($name)) {
            return null;
        }
        $created = $customer === null;
        $customer ??= Customer::create(['name' => Str::limit($name, 100, ''), 'phone' => $phone, 'created_by' => $actor?->id ?? $order->created_by]);
        $customer->touch();
        $order->customer_id = $customer->id;
        $order->customer_address_id = null;
        $order->events()->create([
            'kind' => 'customer_linked', 'stage' => $order->stage, 'actor_type' => $actorType ?? ($actor ? 'admin' : 'customer'), 'actor_user_id' => $actor?->id,
            // MEMBER-03: without the name. When the buyer is recorded later, the first one linked here was only the recipient.
            'note' => $created ? self::CREATED : 'Pelanggan lama, nomornya sama',
        ]);

        return $customer;
    }

    /**
     * Saves the delivery address once the order is handed over, when it has proven correct. An identical address
     * is reused (only its last use moves); a new one gets a short label from the order. MEMBER-03: an order sent to
     * someone else went to the recipient's address, which is not the buyer's.
     */
    public function rememberAddress(OnlineOrder $order): void
    {
        $text = trim((string) $order->address);
        // Card #209: a pin on the store is not the customer's location and is not kept for the next order.
        $location = DeliveryPin::withoutStorePin($order->location_url);
        if ($order->customer_id === null || $order->hasOtherBuyer() || $order->fulfillment === 'pickup' || ($text === '' && blank($location))) {
            return;
        }
        $type = $order->fulfillment === 'intercity' ? 'intercity' : 'local';
        $text = Str::limit($text !== '' ? $text : 'Lokasi Sharelok', 500, '');
        $address = CustomerAddress::where('customer_id', $order->customer_id)->whereNull('archived_at')->where('type', $type)
            ->where('address', $text)->where(fn ($query) => $order->postcode === null ? $query->whereNull('postcode') : $query->where('postcode', $order->postcode))
            ->first();
        if ($address === null) {
            $address = new CustomerAddress([
                'label' => Str::limit(($type === 'intercity' ? 'Luar kota' : 'Dalam kota').' · '.$order->code, 40, ''),
                'type' => $type, 'address' => $text, 'postcode' => $order->postcode, 'location_url' => $location,
                'wilayah_kode' => $type === 'intercity' ? $order->wilayah_kode : null,
            ]);
            $address->customer_id = $order->customer_id;
            $order->events()->create(['kind' => 'address_saved', 'stage' => $order->stage, 'actor_type' => 'admin', 'note' => Str::limit($address->label, 197)]);
        }
        $address->last_used_at = now();
        $address->location_url ??= $location;
        $address->save();
        $order->customer_address_id = $address->id;
    }
}
