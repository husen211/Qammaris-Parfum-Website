<?php

namespace App\Actions\Orders;

use App\Exceptions\CourierRequestUnanswered;
use App\Exceptions\InvalidOrderTransition;
use App\Models\OnlineOrder;
use App\Models\OnlineOrderItem;
use App\Models\StoreInfo;
use App\Models\User;
use App\Services\BiteshipClient;
use App\Support\OrderActor;
use App\Support\PhoneNumber;
use RuntimeException;

/**
 * ORD-14: the instant courier booked through Biteship from the admin order page. The order lock is held only to
 * reserve and to record the answer, never while Biteship is called. Status changes come from Biteship itself
 * (webhook or "Perbarui status") and are always re-read from Biteship's order, never from the webhook body.
 */
class BiteshipCourier
{
    public function __construct(
        private readonly BiteshipClient $client,
        private readonly OnlineOrderFulfillment $fulfillment,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('orders.shipping_quotes.enabled') && $this->client->configured();
    }

    public function book(OnlineOrder $order, int $revision, User $user, string $courier, bool $checkedDashboard = false): OnlineOrder
    {
        if (! $this->enabled()) {
            throw new InvalidOrderTransition('Pemesanan kurir lewat Biteship belum aktif. Pesan manual di aplikasinya.');
        }
        $actor = OrderActor::user($user);
        $reserved = $this->fulfillment->startBiteshipBooking($order, $revision, $actor, $courier, $checkedDashboard);
        $attempt = (int) $reserved->courier_booking['attempt'];
        try {
            $result = $this->client->createOrder(self::complete($this->payload($reserved, $courier, $attempt)));
        } catch (RuntimeException $failure) {
            $reason = self::reason($failure->getMessage());
            $unsure = self::unanswered($failure);
            $this->fulfillment->finishBiteshipBooking($reserved, $actor, $attempt, null, $reason, $unsure);
            throw $unsure ? new CourierRequestUnanswered('Hasil pemesanan belum pasti: '.$reason) : new InvalidOrderTransition('Kurir belum terpesan: '.$reason);
        }

        return $this->fulfillment->finishBiteshipBooking($reserved, $actor, $attempt, $result);
    }

    /** Re-reads the booked order from Biteship and applies its status (webhook and the "Perbarui status" button). */
    public function refresh(OnlineOrder $order): OnlineOrder
    {
        $id = $order->courier_booking['id'] ?? null;
        if (! is_string($id) || ($order->courier_booking['state'] ?? null) !== 'active') {
            return $order;
        }

        return $this->fulfillment->applyBiteshipStatus($order, $this->client->order($id));
    }

    /** Cancels the driver before pickup; Biteship returns the balance. */
    public function cancel(OnlineOrder $order, User $user, string $reason): OnlineOrder
    {
        $booking = $order->courier_booking ?? [];
        if (($booking['state'] ?? null) !== 'active' || $order->handover_status !== 'pending' || ! is_string($booking['id'] ?? null)) {
            throw new InvalidOrderTransition('Tidak ada kurir Biteship yang bisa dibatalkan.');
        }
        try {
            $result = $this->client->cancelOrder($booking['id'], $reason);
        } catch (RuntimeException $failure) {
            throw self::unanswered($failure) ? new CourierRequestUnanswered('Pembatalan kurir belum pasti: Biteship tidak menjawab. Perbarui status dulu.')
                : new InvalidOrderTransition('Kurir belum dibatalkan: '.self::reason($failure->getMessage()));
        }
        // Biteship answers "cancelled"; the same rule as a webhook frees the courier step, attributed to this admin.
        $result['status'] = 'cancelled';

        return $this->fulfillment->applyBiteshipStatus($order, $result, OrderActor::user($user));
    }

    /** No answer (or an unreadable one) may still mean that Biteship did what was asked. */
    private static function unanswered(RuntimeException $failure): bool
    {
        return in_array($failure->getMessage(), ['biteship_unavailable', 'biteship_invalid_order'], true);
    }

    /** What staff read when Biteship refuses or cannot be reached. */
    public static function reason(string $message): string
    {
        return match ($message) {
            'biteship_unavailable' => 'Biteship tidak menjawab. Cek dashboard Biteship sebelum memesan ulang, supaya tidak dobel.',
            'biteship_not_configured' => 'Kunci API Biteship belum diatur.',
            'biteship_invalid_order' => 'Jawaban Biteship tidak lengkap. Cek dashboard Biteship sebelum memesan ulang.',
            default => self::translate($message),
        };
    }

    /** Live 2026-11-12: Biteship answers in English; known refusals read in Indonesian, with Biteship's words kept. */
    private static function translate(string $message): string
    {
        $known = [
            '/not been activated/i' => 'Order API kunci Biteship belum aktif. Aktifkan di dashboard Biteship: Integrasi → Kunci API → Aktivasi Order API.',
            '/insufficient|balance/i' => 'Saldo Biteship tidak cukup. Isi saldo di dashboard Biteship.',
            '/origin.*(phone|address|name)|shipper/i' => 'Data toko untuk kurir (nama, nomor, alamat) belum lengkap.',
            '/destination.*coordinate|coordinate/i' => 'Titik antar tidak terbaca. Minta customer memasang ulang titik di link pesanan.',
            '/destination.*phone/i' => 'Nomor HP penerima tidak valid. Perbaiki di Data penerima.',
            '/destination.*(address|name)/i' => 'Nama atau alamat penerima belum lengkap. Perbaiki di Data penerima.',
            '/no courier|not available|unavailable|operational|outside/i' => 'Kurir ini sedang tidak melayani titik atau jam ini. Coba kurir lain atau pesan manual.',
        ];
        foreach ($known as $pattern => $indonesian) {
            if (preg_match($pattern, $message)) {
                return $indonesian.' (Biteship: '.$message.')';
            }
        }

        return $message;
    }

    /** Fields Biteship refuses to book without; an empty one stops here with a reason staff can fix. */
    private static function complete(array $payload): array
    {
        $missing = array_filter([
            'origin_contact_name' => 'nama toko',
            'origin_contact_phone' => 'nomor HP toko',
            'origin_address' => 'alamat toko',
            'destination_contact_name' => 'nama penerima',
            'destination_contact_phone' => 'nomor HP penerima',
            'destination_address' => 'alamat penerima',
            'items' => 'produk',
        ], fn (string $label, string $field) => empty($payload[$field]), ARRAY_FILTER_USE_BOTH);
        if ($missing !== []) {
            throw new RuntimeException('Data untuk kurir belum lengkap: '.implode(', ', $missing).'. Lengkapi dulu, lalu pesan lagi.');
        }

        return $payload;
    }

    private function payload(OnlineOrder $order, string $courier, int $attempt): array
    {
        $origin = config('orders.shipping_quotes.origin');
        $store = StoreInfo::getSetting();
        $destination = $order->deliveryPin();
        $weight = (int) config('orders.shipping_quotes.item_weight_grams');
        $phone = fn (?string $number) => preg_replace('/\D+/', '', (string) $number);
        // Biteship refuses a booking without a pickup name, phone or address. Info Toko may leave them empty (live has no
        // phone or address there), so the store profile the website publishes (config/store.php) is the fallback.
        $profile = config('store.profile');
        $adminPhone = $phone(PhoneNumber::local($origin['contact_phone'] ?: $store->getRawOriginal('phone_number') ?: $profile['telephone']));
        $originName = trim((string) ($origin['contact_name'] ?: $store->store_name ?: $profile['name']));
        $originAddress = trim((string) ($origin['address'] ?: $store->address))
            ?: implode(', ', [$profile['street'], $profile['locality'], $profile['region'].' '.$profile['postal_code']]);

        return [
            'shipper_contact_name' => $originName,
            'shipper_contact_phone' => $adminPhone,
            'origin_contact_name' => $originName,
            'origin_contact_phone' => $adminPhone,
            'origin_address' => mb_substr($originAddress, 0, 300),
            'origin_postal_code' => (int) $origin['postal_code'],
            'origin_coordinate' => ['latitude' => $origin['latitude'], 'longitude' => $origin['longitude']],
            // ORD-14: the driver can always reach the store, whatever number the courier app shows.
            'origin_note' => mb_substr('Pesanan '.$order->code.'.'.($adminPhone !== '' ? ' Ada kendala? WhatsApp admin toko '.PhoneNumber::local($adminPhone).'.' : ''), 0, 100),
            'destination_contact_name' => mb_substr((string) $order->customer_name, 0, 100),
            'destination_contact_phone' => $phone($order->customer_phone),
            'destination_address' => mb_substr((string) $order->address, 0, 300),
            'destination_note' => mb_substr(trim((string) $order->customer_note), 0, 100) ?: null,
            'destination_coordinate' => ['latitude' => $destination['latitude'], 'longitude' => $destination['longitude']],
            'courier_company' => $courier,
            'courier_type' => 'instant',
            'delivery_type' => 'now',
            'order_note' => 'Pesanan '.$order->code,
            'reference_id' => $order->code.'-'.$attempt,
            'items' => $order->items->map(fn (OnlineOrderItem $item) => [
                'name' => mb_substr($item->label(), 0, 80),
                'value' => (int) round((float) $item->unit_price),
                'quantity' => $item->quantity,
                'weight' => $weight,
            ])->values()->all(),
        ];
    }
}
