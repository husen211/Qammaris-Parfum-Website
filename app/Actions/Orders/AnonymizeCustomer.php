<?php

namespace App\Actions\Orders;

use App\Exceptions\OrderActionNotAllowed;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\IntegrationOutbox;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderChangeRequest;
use App\Models\User;
use App\Support\OrderApi\OrderApiIdempotency;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ORD-05: a Super Admin removes a customer's personal data on request (Owner 2026-10-21; never automatic).
 * Name, number, addresses and notes are cleared on the customer, on every linked order and on orders someone else sent to
 * them; order codes, items, money and history stay for the books. Each order gets a new revision, so the App receives the cleared copy.
 * Refused while an order is still in progress or a webhook for it is still being delivered.
 */
final class AnonymizeCustomer
{
    public const NAME = 'Pelanggan dihapus';

    public function handle(Customer $customer, User $actor): void
    {
        abort_unless($actor->exists && Gate::forUser($actor)->allows('customers.delete'), 403);

        DB::transaction(function () use ($customer, $actor): void {
            $customer = Customer::whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            if ($customer->anonymized_at !== null) {
                return;
            }
            $bought = OnlineOrder::where('customer_id', $customer->id)->lockForUpdate()->get();
            // Another saved customer can have the same number; an order linked to that one is theirs.
            $sameNumber = Customer::where('phone', $customer->phone)->whereKeyNot($customer->id)->pluck('id')->all();
            $ordered = fn (OnlineOrder $order): bool => $order->customer_id === $customer->id
                || ($order->buyer_phone === $customer->phone && ! in_array($order->customer_id, $sameNumber, true));
            // MEMBER-03: orders with two people can hold this customer without being linked to them: as the recipient, or as a
            // buyer known only by number. Found first and then locked, so the other orders stay free.
            $others = OnlineOrder::whereNotNull('buyer_phone')->where(fn ($query) => $query->whereNull('customer_id')->orWhere('customer_id', '!=', $customer->id))
                ->get(['id', 'customer_id', 'customer_phone', 'buyer_phone'])
                ->filter(fn (OnlineOrder $order) => PhoneNumber::normalize($order->customer_phone) === $customer->phone || $ordered($order));
            $orders = $bought->concat(OnlineOrder::whereKey($others->modelKeys())->lockForUpdate()->get());
            if ($orders->contains(fn (OnlineOrder $order) => ! in_array($order->lifecycle, ['completed', 'cancelled'], true))) {
                throw new OrderActionNotAllowed('Pelanggan ini masih punya pesanan yang berjalan. Selesaikan atau batalkan dulu, lalu hapus datanya.');
            }
            $ids = $orders->map->getKey()->all();
            if (IntegrationOutbox::whereIn('online_order_id', $ids)->whereNull('delivered_at')->whereNull('failed_at')->exists()) {
                throw new OrderActionNotAllowed('Pesanan pelanggan ini masih dikirim ke Qammaris App. Coba lagi beberapa menit lagi.');
            }

            foreach ($orders as $order) {
                $order->forceFill([
                    'customer_name' => self::NAME, 'customer_phone' => null, 'address' => null, 'postcode' => null, 'district' => null,
                    'subdistrict' => null, 'wilayah_kode' => null, 'location_url' => null, 'customer_note' => null, 'customer_address_id' => null,
                ]);
                $linked = $order->events()->where('kind', 'customer_linked');
                if ($ordered($order)) {
                    $order->forceFill(['buyer_name' => null, 'buyer_phone' => null, 'member_phone_proof' => null]);
                } else {
                    // The buyer's own note stays; an older one can name the recipient, from before the buyer was recorded.
                    $linked->where('note', 'like', '%'.addcslashes($customer->name, '%_\\'));
                }
                $linked->update(['note' => self::NAME]);
                $order->revision++;
                $order->save();
                $order->events()->create(['kind' => 'customer_anonymized', 'stage' => $order->stage, 'actor_type' => 'admin', 'actor_user_id' => $actor->id, 'note' => 'Data pelanggan dihapus atas permintaan']);
            }
            OnlineOrderChangeRequest::whereIn('online_order_id', $ids)->update(['changes' => '{}']);
            // Earlier webhook bodies carried the recipient; delivered and failed ones are never resent as they are.
            IntegrationOutbox::whereIn('online_order_id', $ids)
                ->where(fn ($rows) => $rows->whereNotNull('delivered_at')->orWhereNotNull('failed_at'))
                ->update(['body' => json_encode(['redacted' => 'customer_anonymized'])]);
            OrderApiIdempotency::redact([PhoneNumber::local($customer->phone), "/customers/{$customer->id}/", "/customers/{$customer->id}?", ...$orders->pluck('public_id')]);
            CustomerAddress::where('customer_id', $customer->id)->get()->each(fn (CustomerAddress $address) => $address->forceFill([
                'label' => 'Dihapus', 'address' => '-', 'postcode' => null, 'wilayah_kode' => null, 'location_url' => null, 'archived_at' => $address->archived_at ?? now(),
            ])->save());
            $customer->forceFill(['name' => self::NAME, 'phone' => '', 'note' => null, 'anonymized_at' => now(), 'anonymized_by' => $actor->id])->save();
        });
    }
}
