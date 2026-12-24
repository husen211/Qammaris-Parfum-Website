<?php

namespace App\Actions\Orders;

use App\Exceptions\InvalidOrderTransition;
use App\Models\OnlineOrder;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\DeliveryPin;
use App\Support\Wilayah;
use RuntimeException;

/**
 * Courier prices staff ask for one order: as it stands (ORD-26) or as it would be after "Ubah pesanan" (ORD-27). The admin
 * pages and the Owner API share it; ShippingQuotes keeps every option on the server until one is chosen.
 */
class StaffShippingQuotes
{
    /** Validation of the order's lines after a change. */
    public const LINE_RULES = [
        'items' => ['required', 'array', 'min:1', 'max:30'],
        'items.*.line_id' => ['nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        'items.*.variant_id' => ['nullable', 'integer', 'min:1'],
        'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
    ];

    public function __construct(private readonly ShippingQuotes $quotes) {}

    /**
     * ORD-26 (Owner 2026-11-16, A): Biteship prices for an order staff filled: instant to the pin, J&T to the kelurahan
     * (ORD-33).
     *
     * @return non-empty-list<array<string, mixed>> what staff may see of each option
     *
     * @throws InvalidOrderTransition
     */
    public function forOrder(OnlineOrder $order, User $staff): array
    {
        if (! $order->staffPricesShipping() || ! $staff->can('orders.charge-shipping', $order)) {
            throw new InvalidOrderTransition('Ongkir pesanan ini tidak bisa dihitung otomatis (sudah ada pembayaran, kurir dipesan, atau titik/daerah pengiriman belum ada).');
        }
        // Card #209: an older order may still hold a pin on the store; it is never priced.
        if ($order->fulfillment === 'local_delivery' && $order->pinAtStore()) {
            throw new InvalidOrderTransition(DeliveryPin::AT_STORE_STAFF);
        }
        $scoped = $this->quotes->forOrder($order);
        $items = ShippingQuotes::orderItems($order);
        $cart = ShippingQuotes::orderCart($order);
        try {
            $pin = $order->deliveryPin();
            $options = $order->fulfillment === 'local_delivery'
                ? $scoped->instant($items, $cart, $pin['latitude'], $pin['longitude'])
                : $scoped->jntToDestination($items, $cart, $order->wilayah_kode, $order->postcode);
        } catch (RuntimeException) {
            throw new InvalidOrderTransition('Biteship belum menjawab. Coba lagi sebentar, atau isi ongkir manual.');
        }
        if ($options === []) {
            throw new InvalidOrderTransition('Tidak ada kurir yang menjangkau tujuan ini. Isi ongkir manual.');
        }

        return array_map([ShippingQuotes::class, 'public'], $options);
    }

    /**
     * ORD-27: Biteship prices for the edited products and destination, kept for this order only.
     *
     * @param  list<array{line_id: ?string, variant_id: ?int, quantity: int}>  $lines  as ChangeOrderRequest::lines() reads them
     * @param  array{latitude: float, longitude: float}|null  $pin  where the instant courier goes; null = J&T
     * @param  ?string  $kode  ORD-33: the kelurahan J&T goes to; an older order without one is priced to its stored postcode
     * @return array{options: list<array<string, mixed>>, reason: ?string}
     */
    public function forChange(OnlineOrder $order, array $lines, ?array $pin, ?string $kode = null): array
    {
        $none = fn (string $reason) => ['options' => [], 'reason' => $reason];
        $kept = $order->items()->get()->keyBy('line_id');
        $variants = ProductVariant::with('product')->whereIn('id', array_filter(array_column($lines, 'variant_id')))->get()->keyBy('id');
        $items = [];
        foreach ($lines as $line) {
            $source = $line['line_id'] ? $kept->get($line['line_id']) : $variants->get($line['variant_id']);
            if (! $source) {
                return $none('cart');
            }
            $items[] = [
                'product_name' => $line['line_id'] ? $source->product_name : $source->product->name,
                'price' => (string) ($line['line_id'] ? $source->unit_price : $source->price),
                'quantity' => $line['quantity'],
            ];
        }
        $cart = ShippingQuotes::changedCart($lines);
        $scoped = $this->quotes->forOrder($order);
        if ($pin !== null) {
            return $scoped->answer(['mode' => 'instant'] + $pin, $items, $cart);
        }
        if ($kode !== null ? Wilayah::find($kode) === null : ($order->wilayah_kode !== null || preg_match('/^[0-9]{5}$/', (string) $order->postcode) !== 1)) {
            return $none('area');
        }
        try {
            $options = $scoped->jntToDestination($items, $cart, $kode, $kode === null ? $order->postcode : null);
        } catch (RuntimeException) {
            return $none('unavailable');
        }

        return ['options' => array_map([ShippingQuotes::class, 'public'], $options), 'reason' => $options ? null : 'no_courier'];
    }
}
