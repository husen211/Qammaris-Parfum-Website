<?php

namespace App\Support;

use App\Actions\Orders\ShippingQuotes;
use App\Actions\Orders\WilayahAreas;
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

    public const AT_STORE_CUSTOMER = 'Titik antar jatuh di lokasi toko. Geser peta ke alamat tujuan.';

    public const REQUIRED = 'Titik antar wajib untuk Pengiriman Dalam Kota. Tempel Sharelok dari customer, atau pasang titik di peta.';

    public const UNREADABLE = 'Link ini belum terbaca sebagai titik. Buka linknya di Google Maps lalu salin koordinatnya ke sini, atau pasang titik di peta.';

    public const MAP_HINT_STAFF = 'Peta masih di lokasi toko. Geser ke lokasi customer dulu.';

    public const MAP_HINT_CUSTOMER = 'Peta masih di lokasi toko. Geser ke alamat tujuan dulu.';

    /** ORD-30: a delivery to a covered kelurahan (config pin_required_areas) has no pin. */
    public const REQUIRED_IN_AREA = 'Tandai titik alamat di peta.';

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
    public static function staffRules(bool $localDelivery, ?string $kept = null, bool $anywhere = false, ?string $stored = null): array
    {
        // ORD-30: with Kirim ke luar kota ($anywhere) the optional pin may lie outside the Palu service area. The pin
        // the order already holds ($stored) is never refused for its area: a checkout pin may lie outside it.
        $area = $anywhere ? MapsLink::anywhereRule() : MapsLink::rule();

        return [$localDelivery ? 'required' : 'nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail) use ($area, $stored): void {
            if (! self::samePin($value, $stored)) {
                $area($attribute, $value, $fail);
            }
        }, self::staffRule($localDelivery, $kept)];
    }

    /** Whether the typed value is the stored pin again (the same text, or the same readable point). */
    private static function samePin(mixed $value, ?string $stored): bool
    {
        $text = trim((string) $value);
        if ($stored === null || trim($stored) === '') {
            return false;
        }

        return $text === trim($stored) || (($point = MapsLink::fromText($text)) !== null && $point === MapsLink::fromText($stored));
    }

    private static function staffRule(bool $mustBeReadable, ?string $kept): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($mustBeReadable, $kept): void {
            $text = trim((string) $value);
            if ($kept !== null && self::samePin($text, $kept)) {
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

    /**
     * ORD-30 (Owner 2026-12-07): whether a delivery to this kelurahan needs a pin: its kota and provinsi are one of
     * `orders.shipping_quotes.pin_required_areas`, matched exactly on the table's own fields.
     *
     * @param  array{kota?: ?string, provinsi?: ?string}|null  $place  a row from Wilayah::find
     */
    public static function requiredFor(?array $place): bool
    {
        if (! $place) {
            return false;
        }
        foreach ((array) config('orders.shipping_quotes.pin_required_areas', []) as $area) {
            if (($place['kota'] ?? null) === ($area['kota'] ?? false) && ($place['provinsi'] ?? null) === ($area['provinsi'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ORD-30 review: whether a delivery to the posted destination needs a pin, decided from what this site resolved,
     * never from the browser's kode alone. The kelurahan counts only with the Biteship area this site resolved it to;
     * otherwise Biteship's own label of the posted area decides ("Palu Barat, Palu, Sulawesi Tengah. 94221"). With
     * no area this site can vouch for (none posted, or one it never answered), Pengiriman Dalam Kota still needs the
     * pin: it only exists in those areas. A J&T price is checked against the posted area separately.
     */
    public static function requiredForDestination(mixed $kode, mixed $areaId, mixed $delivery = null): bool
    {
        $areaId = is_string($areaId) ? $areaId : null;
        if ($place = WilayahAreas::destination(is_string($kode) ? $kode : null, $areaId)) {
            return self::requiredFor($place);
        }
        $label = $areaId !== null ? ShippingQuotes::areaLabel($areaId) : null;

        return $label === null ? $delivery === 'local_delivery' : self::requiredForLabel($label);
    }

    /** ORD-30 review: the same rule for a Biteship area label: its city (second part) and province (third part). */
    public static function requiredForLabel(?string $label): bool
    {
        $parts = array_map('trim', explode(',', (string) $label));
        if (count($parts) < 3) {
            return false;
        }
        $city = Wilayah::normalize(WilayahAreas::city($parts[1]));
        $province = Wilayah::normalize(preg_replace('/\.?\s*\d{5}\s*$/', '', $parts[2]) ?? $parts[2]);
        foreach ((array) config('orders.shipping_quotes.pin_required_areas', []) as $area) {
            if ($city === Wilayah::normalize(WilayahAreas::city((string) ($area['kota'] ?? ''))) && $province === Wilayah::normalize((string) ($area['provinsi'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * ORD-30: the pin the checkout and the order link send with a delivery. Required for a covered kelurahan; any
     * readable point is kept (also outside the instant area: staff and J&T still use it), never one on the store.
     * Instant pricing keeps its own service-area check (ShippingQuotes::answer).
     */
    public static function deliveryRules(string $deliveryField, bool $required): array
    {
        return [
            'pin_latitude' => ['exclude_if:'.$deliveryField.',pickup', $required ? 'required' : 'nullable', 'numeric', 'between:-90,90', self::customerRule('pin_longitude')],
            'pin_longitude' => ['exclude_if:'.$deliveryField.',pickup', 'required_with:pin_latitude', 'nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * ORD-30 review: "Ongkir dikonfirmasi admin" follows the pin. Outside the instant service box only J&T reaches
     * the customer, so a manual delivery with such a pin is Kirim ke luar kota (logic.js deliveryFor does the same).
     */
    public static function manualDelivery(string $delivery, mixed $option, mixed $latitude, mixed $longitude): string
    {
        $outside = is_numeric($latitude) && is_numeric($longitude) && ! MapsLink::inArea(['latitude' => (float) $latitude, 'longitude' => (float) $longitude]);

        return $delivery === 'local_delivery' && $option === 'manual' && $outside ? 'intercity' : $delivery;
    }

    /** The posted pin as the order's Google Maps link (the same form as an instant quote's pin), or null. */
    public static function urlFrom(mixed $latitude, mixed $longitude): ?string
    {
        return is_numeric($latitude) && is_numeric($longitude) ? sprintf('https://www.google.com/maps?q=%.6F,%.6F', $latitude, $longitude) : null;
    }

    /** A saved link is kept or copied into another order only when it is not a pin on the store. */
    public static function withoutStorePin(?string $url): ?string
    {
        return self::atStore(OnlineOrder::pinFromUrl($url)) ? null : $url;
    }
}
