<?php

namespace Tests\Concerns;

use App\Support\Wilayah;
use Illuminate\Support\Facades\DB;

/** ORD-33: a few synthetic kelurahan rows, so staff forms can name a luar kota "Daerah pengiriman". */
trait SeedsWilayah
{
    /** A synthetic kelurahan in Makassar with postcode 90111. */
    protected const KARUWISI = '73.71.11.1001';

    protected function seedWilayah(): void
    {
        foreach ([[self::KARUWISI, 'Karuwisi', 'Panakkukang', 'Makassar', 'Sulawesi Selatan', '90111']] as [$kode, $kelurahan, $kecamatan, $kota, $provinsi, $kodepos]) {
            DB::table(Wilayah::TABLE)->upsert([compact('kode', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kodepos')
                + ['search' => Wilayah::normalize("{$kelurahan} {$kecamatan} {$kota} {$provinsi} {$kodepos}")]], ['kode']);
        }
    }
}
