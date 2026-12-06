<?php

namespace App\Actions\Orders;

use App\Services\BiteshipClient;
use App\Support\Wilayah;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * ORD-13/ORD-17/ORD-30: the destination areas J&T is priced to. Biteship knows kecamatan, city and postcode, not the
 * kelurahan; the customer picks a kelurahan from our own list (App\Support\Wilayah) and the server finds the Biteship
 * area for it: same kecamatan and city with the same postcode, else the same kecamatan and city.
 */
class WilayahAreas
{
    private const DAYS = 30;

    public function __construct(private readonly BiteshipClient $biteship) {}

    /**
     * Biteship areas for a search, remembered so the chosen one prices and is saved with Biteship's own label.
     *
     * @return list<array{id: string, label: string}>
     *
     * @throws RuntimeException when Biteship cannot answer
     */
    public function search(string $query): array
    {
        // ORD-17: the same search answers at once the next time, for every customer, without a paid Biteship call.
        $query = mb_strtolower(preg_replace('/\s+/u', ' ', trim($query)));
        // ORD-18: "v2" because searches cached before ORD-18 hold at most 8 of Biteship's 10 results.
        $cacheKey = 'biteship-areas-v2:'.md5($query);
        $areas = Cache::get($cacheKey);
        if ($areas === null) {
            $areas = $this->biteship->areas($query);
            // An empty answer is not kept: one odd reply would otherwise hide a kecamatan for a month.
            if ($areas !== []) {
                Cache::put($cacheKey, $areas, now()->addDays(self::DAYS));
            }
        }
        // ORD-18: a customer who searched several times may pick an older result; it must still price. Kept site-wide,
        // not in the session: the checkout's parallel requests would overwrite each other's session (live 2026-11-13).
        foreach ($areas as $found) {
            Cache::put('biteship-area-label:'.$found['id'], $found['label'], now()->addDays(self::DAYS));
        }

        return $areas;
    }

    /** The words Biteship is searched with for a kelurahan: its kecamatan and city ("Palu Barat Palu"). */
    public static function query(array $place): string
    {
        return $place['kecamatan'].' '.self::city($place['kota']);
    }

    /**
     * The Biteship area of a kelurahan, or null when Biteship has no area with its kecamatan and city.
     *
     * @return array{id: string, label: string}|null
     *
     * @throws RuntimeException when Biteship cannot answer
     */
    public function resolve(array $place): ?array
    {
        $cached = Cache::get(self::cacheKey($place['kode']));
        if (is_string($cached) && ($label = ShippingQuotes::areaLabel($cached)) !== null) {
            return ['id' => $cached, 'label' => $label];
        }
        $found = self::match($this->search(self::query($place)), $place);
        if ($found !== null) {
            Cache::put(self::cacheKey($place['kode']), $found['id'], now()->addDays(self::DAYS));
        }

        return $found;
    }

    /**
     * Same kecamatan and city with the kelurahan's postcode; else the first area of that kecamatan and city.
     *
     * @param  list<array{id: string, label: string}>  $areas
     * @return array{id: string, label: string}|null
     */
    public static function match(array $areas, array $place): ?array
    {
        $kecamatan = Wilayah::normalize($place['kecamatan']);
        $city = Wilayah::normalize(self::city($place['kota']));
        $same = array_values(array_filter($areas, function (array $area) use ($kecamatan, $city): bool {
            $parts = array_map(fn ($part) => Wilayah::normalize(self::city($part)), explode(',', (string) $area['label']));

            return ($parts[0] ?? null) === $kecamatan && in_array($city, array_slice($parts, 1, 1), true);
        }));
        foreach ($same as $area) {
            if (($place['kodepos'] ?? null) && preg_match('/(\d{5})\s*$/', $area['label'], $postcode) && $postcode[1] === $place['kodepos']) {
                return $area;
            }
        }

        return $same[0] ?? null;
    }

    /**
     * The kelurahan posted with an order, only when it is the one this site resolved to the posted Biteship area
     * (so a forged pair never writes another kecamatan or postcode on the order).
     *
     * @return array{kode: string, kelurahan: string, kecamatan: string, kota: string, provinsi: string, kodepos: ?string}|null
     */
    public static function destination(?string $kode, ?string $areaId): ?array
    {
        if (! is_string($kode) || ! is_string($areaId) || $areaId === '' || ! preg_match(Wilayah::KODE_PATTERN, $kode)
            || Cache::get(self::cacheKey($kode)) !== $areaId) {
            return null;
        }

        return Wilayah::find($kode);
    }

    private static function cacheKey(string $kode): string
    {
        return 'wilayah-area-v1:'.$kode;
    }

    /** "Kab. Sigi", "Kabupaten Sigi", "Kota Palu" → the bare name Biteship uses ("Sigi", "Palu"). */
    private static function city(string $name): string
    {
        return trim(preg_replace('/^\s*(kota|kab\.?|kabupaten)\s+/iu', '', $name) ?? $name);
    }
}
