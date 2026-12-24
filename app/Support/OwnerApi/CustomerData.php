<?php

namespace App\Support\OwnerApi;

use App\Actions\Orders\MemberBenefits;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OnlineOrder;
use App\Support\DeliveryPin;
use App\Support\PhoneNumber;
use App\Support\Wilayah;
use Illuminate\Support\Carbon;

/** OWNER-API-01: a saved customer (ORD-05) as the admin pages show them. */
final class CustomerData
{
    public static function row(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => PhoneNumber::local($customer->phone),
            'orders' => (int) $customer->orders_count,
            'last_order_at' => $customer->orders_max_created_at === null ? null : OwnerApi::time(Carbon::parse($customer->orders_max_created_at)),
        ];
    }

    /** Who an order is linked to, with the addresses it can reuse. */
    public static function brief(Customer $customer): array
    {
        $places = Wilayah::findMany($customer->addresses->pluck('wilayah_kode')->filter()->unique()->values()->all());

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => PhoneNumber::local($customer->phone),
            'note' => $customer->note,
            'addresses' => $customer->addresses->map(fn (CustomerAddress $address) => [
                'id' => $address->id,
                'label' => $address->label,
                'fulfillment' => CustomerAddress::TYPES[$address->type] ?? $address->type,
                'address' => $address->address,
                'area' => isset($places[$address->wilayah_kode]) ? Wilayah::label($places[$address->wilayah_kode]) : null,
                'wilayah_kode' => $address->wilayah_kode,
                'postcode' => $address->postcode,
                'maps_link' => DeliveryPin::withoutStorePin($address->location_url),
            ])->values()->all(),
        ];
    }

    public static function detail(Customer $customer): array
    {
        return self::brief($customer) + [
            'member_tier' => app(MemberBenefits::class)->tierLabel($customer->phone),
            'orders' => $customer->orders()->with('items')->withCount(['issues as open_issues_count' => fn ($issues) => $issues->where('status', 'open')])
                ->limit(50)->get()->map(fn (OnlineOrder $order) => OrderData::row($order))->all(),
            'links' => ['admin' => route('admin.customers.show', $customer)],
        ];
    }
}
