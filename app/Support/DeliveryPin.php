<?php

namespace App\Support;

use App\Actions\Orders\ShippingQuotes;
use App\Models\OnlineOrder;
use Closure;

/**
 * Card #209 (Owner 2026-12-06): one place for what makes a delivery pin acceptable. The written address and the pin
 * are separate fields and nothing geocodes the address, so a pin left on the store sent a courier to the store itself.
 * Every entry point (admin forms, order link, checkout quote, Biteship booking) asks here.
 */
final class DeliveryPin
{
    public const AT_STORE_STAFF = 'Titik antar jatuh di lokasi toko. Tempel Sharelok dari customer atau geser peta ke lokasi customer.';

    public const AT_STORE_CUSTOMER = 'Titik antar jatuh di lokasi toko. Geser peta ke lokasi Anda.';

    public const REQUIRED = 'Titik antar wajib untuk Pengiriman Dalam Kota. Tempel Sharelok dari customer, atau pasang titik di peta.';

    public const UNREADABLE = 'Link ini belum terbaca sebagai titik. Buka linknya di Google Maps lalu salin koordinatnya ke sini, atau pasang titik di peta.';

    public const MAP_HINT_STAFF = 'Peta masih di lokasi toko. Geser ke lokasi customer dulu.';

    public const MAP_HINT_CUSTOMER = 'Peta masih di lokasi toko. Geser ke lokasi Anda dulu.';

    /** ORD-30: within this distance of the store (km) a pin is described by its nearest Palu kecamatan (logic.js NEAR_STORE_KM). */
    public const NEAR_STORE_KM = 30;

    /**
     * For the map dialog's config (admin, order link, checkout): the radius, the hint while the map's centre is still
     * on the store, and the message when that centre is picked anyway.
     *
     * @return array{storeRadius: int, storeHint: string, storeMessage: string}
     */
    public static function mapGuard(bool $staff = false): array
    {
        return [
            'storeRadius' => (int) config('orders.shipping_quotes.store_pin_radius_metres'),
            'storeHint' => $staff ? self::MAP_HINT_STAFF : self::MAP_HINT_CUSTOMER,
            'storeMessage' => $staff ? self::AT_STORE_STAFF : self::AT_STORE_CUSTOMER,
        ];
    }

    /** Whether the point lies on the store: inside the configured radius around the pickup point. */
    public static function atStore(?array $point): bool
    {
        if (! is_numeric($point['latitude'] ?? null) || ! is_numeric($point['longitude'] ?? null)) {
            return false;
        }

        return self::metresFromStore((float) $point['latitude'], (float) $point['longitude']) <= (int) config('orders.shipping_quotes.store_pin_radius_metres');
    }

    public static function metresFromStore(float $latitude, float $longitude): float
    {
        $origin = config('orders.shipping_quotes.origin');
        $rad = M_PI / 180;
        $a = sin(($latitude - $origin['latitude']) * $rad / 2) ** 2
            + cos($origin['latitude'] * $rad) * cos($latitude * $rad) * sin(($longitude - $origin['longitude']) * $rad / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** The kecamatan whose (approximate) centre is closest to the point: "sekitar Palu Selatan", never an address. */
    public static function nearestArea(array $point): ?string
    {
        $best = null;
        $bestDistance = INF;
        foreach (config('orders.shipping_quotes.kecamatan') as $name => [$latitude, $longitude]) {
            $distance = ($point['latitude'] - $latitude) ** 2 + ($point['longitude'] - $longitude) ** 2;
            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$name, $distance];
            }
        }

        return $best;
    }

    /** "±6,2 km dari toko · sekitar Palu Selatan": what staff compare with the written address. */
    public static function summary(array $point): string
    {
        $km = ShippingQuotes::distanceKm(config('orders.shipping_quotes.origin'), (float) $point['latitude'], (float) $point['longitude']);
        $area = $km <= self::NEAR_STORE_KM ? self::nearestArea($point) : null;

        return '±'.number_format($km, 1, ',', '.').' km dari toko'.($area ? ' · sekitar '.$area : '');
    }

    /**
     * Rules for the location field of the admin forms. With `$localDelivery` (Pengiriman Dalam Kota while a courier
     * can still be sent to the pin) the pin is required and must be readable as a point in Palu; otherwise the field
     * stays optional as before. A point on the store is refused in both cases, except the value `$kept`: what an
     * order that can no longer send a courier already holds, so correcting its other details never fails on an old
     * pin. The request normalises the value with MapsLink::normalise() first, so a Sharelok short link that could be
     * read arrives here as coordinates.
     *
     * @return list<mixed>
     */
    public static function staffRules(bool $localDelivery, ?string $kept = null, bool $anywhere = false): array
    {
        // ORD-30: with Kirim ke luar kota ($anywhere) the optional pin may lie outside the Palu service area.
        return [$localDelivery ? 'required' : 'nullable', 'string', 'max:500', $anywhere ? MapsLink::anywhereRule() : MapsLink::rule(), self::staffRule($localDelivery, $kept)];
    }

    private static function staffRule(bool $mustBeReadable, ?string $kept): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($mustBeReadable, $kept): void {
            $text = trim((string) $value);
            if ($kept !== null && ($text === trim($kept) || (MapsLink::fromText($text) ?? false) === MapsLink::fromText($kept))) {
                return;
            }
            $point = MapsLink::fromText($text);
            if ($point === null) {
                // Unknown text already fails in MapsLink::rule(); what is left is a Google link without a point: a
                // Sharelok short link Google did not answer, or a place link that carries no coordinates.
                if ($mustBeReadable && MapsLink::isGoogleUrl($text)) {
                    $fail(self::UNREADABLE);
                }

                return;
            }
            if (self::atStore($point)) {
                $fail(self::AT_STORE_STAFF);
            }
        };
    }

    /** Rule for a latitude field sent with its `$longitudeField` by a customer (order link, order form). */
    public static function customerRule(string $longitudeField): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($longitudeField): void {
            if (self::atStore(['latitude' => $value, 'longitude' => request()->input($longitudeField)])) {
                $fail(self::AT_STORE_CUSTOMER);
            }
        };
    }

    /** A saved link is kept or copied into another order only when it is not a pin on the store. */
    public static function withoutStorePin(?string $url): ?string
    {
        return self::atStore(OnlineOrder::pinFromUrl($url)) ? null : $url;
    }
}
