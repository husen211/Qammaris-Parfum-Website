<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * ORD-30 (ADR-064): the desa/kelurahan reference behind the checkout's "Kelurahan, Kecamatan, Kota, Provinsi, Kode
 * Pos" search. Rows: kode (Kepmendagri, e.g. 72.71.02.1009), kelurahan, kecamatan, kota, provinsi, kodepos.
 */
final class Wilayah
{
    public const TABLE = 'wilayah_kelurahan';

    public const DATA_FILE = 'data/wilayah_kelurahan.tsv.gz';

    public const KODE_PATTERN = '/^\d{2}\.\d{2}\.\d{2}\.\d{4}$/';

    public const LIMIT = 20;

    /** ORD-30 review: words of a search beyond these are ignored. */
    private const MAX_WORDS = 4;

    /** Kota Palu, Kab. Sigi and Kab. Donggala: around the store, listed first when a search matches several places. */
    private const NEAR_STORE = ['72.71.', '72.10.', '72.03.'];

    /** Words people add that are not part of a name ("Kota Palu", "Kec. Palu Barat", "Kel. Lere"). */
    private const FILLER = ['kota', 'kab', 'kabupaten', 'kec', 'kecamatan', 'kel', 'kelurahan', 'desa', 'prov', 'provinsi', 'kodepos', 'kode', 'pos'];

    /** "Lere, Palu Barat, Palu, Sulawesi Tengah, 94221" */
    public static function label(array $row): string
    {
        return implode(', ', array_filter([$row['kelurahan'], $row['kecamatan'], $row['kota'], $row['provinsi'], $row['kodepos'] ?? null]));
    }

    public static function normalize(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }

    /**
     * Ranked matches, at most LIMIT: every typed word must appear; an exact or starting kelurahan name first, then a
     * kecamatan, then a city; places around the store before the rest of Indonesia.
     *
     * @return list<array{kode: string, label: string, kecamatan: string}>
     */
    public static function search(string $query): array
    {
        // ORD-30 review: one-letter words are dropped and at most MAX_WORDS are used, so "a b c" never scans the table.
        $words = array_values(array_diff(array_unique(array_filter(explode(' ', self::normalize($query)), fn (string $word) => mb_strlen($word) >= 2)), self::FILLER));
        $words = array_slice($words, 0, self::MAX_WORDS);
        if ($words === [] || mb_strlen(implode('', $words)) < 3) {
            return [];
        }
        $phrase = implode(' ', $words);
        $rows = DB::table(self::TABLE);
        foreach ($words as $word) {
            $rows->where('search', 'like', '%'.$word.'%');
        }
        $near = implode(' OR ', array_fill(0, count(self::NEAR_STORE), 'kode LIKE ?'));
        $start = $words[0].'%';
        // Names are compared as stored (without "Kab. "); the search column already holds them lower-case.
        $kota = "LOWER(REPLACE(kota, 'Kab. ', ''))";
        $exact = "LOWER(kelurahan) = ? OR LOWER(kecamatan) = ? OR {$kota} = ?";
        $starts = "LOWER(kelurahan) LIKE ? OR LOWER(kecamatan) LIKE ? OR {$kota} LIKE ?";

        return $rows
            // A name typed in full, then a name typed from its start, then the rest; inside each, around the store first.
            ->orderByRaw("CASE WHEN {$exact} THEN 0 WHEN {$starts} THEN 1 ELSE 2 END", [$phrase, $phrase, $phrase, $start, $start, $start])
            ->orderByRaw("CASE WHEN {$near} THEN 0 WHEN kode LIKE '72.%' THEN 1 ELSE 2 END", array_map(fn ($prefix) => $prefix.'%', self::NEAR_STORE))
            ->orderByRaw('CASE WHEN LOWER(kelurahan) = ? THEN 0 WHEN LOWER(kecamatan) = ? THEN 1 WHEN LOWER(kelurahan) LIKE ? THEN 2 ELSE 3 END', [$phrase, $phrase, $start])
            ->orderBy('kelurahan')->orderBy('kode')
            ->limit(self::LIMIT)
            ->get(['kode', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kodepos'])
            ->map(fn ($row) => ['kode' => $row->kode, 'label' => self::label((array) $row), 'kecamatan' => $row->kecamatan])
            ->all();
    }

    /** @return array{kode: string, kelurahan: string, kecamatan: string, kota: string, provinsi: string, kodepos: ?string}|null */
    public static function find(?string $kode): ?array
    {
        if (! is_string($kode) || ! preg_match(self::KODE_PATTERN, $kode)) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('kode', $kode)->first(['kode', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kodepos']);

        return $row ? (array) $row : null;
    }

    /**
     * ORD-33: several kelurahan at once, keyed by kode.
     *
     * @param  list<string>  $kodes
     * @return array<string, array{kode: string, kelurahan: string, kecamatan: string, kota: string, provinsi: string, kodepos: ?string}>
     */
    public static function findMany(array $kodes): array
    {
        $kodes = array_values(array_filter($kodes, fn ($kode) => is_string($kode) && preg_match(self::KODE_PATTERN, $kode)));

        return $kodes === [] ? [] : DB::table(self::TABLE)->whereIn('kode', $kodes)
            ->get(['kode', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kodepos'])->mapWithKeys(fn ($row) => [$row->kode => (array) $row])->all();
    }

    /**
     * Loads the committed data file, read line by line; rows are matched on `kode`, so running it again changes
     * nothing. Each chunk of 500 rows commits on its own: a load that stops halfway keeps what it wrote, and the next
     * run (migrate again, or `php artisan qammaris:wilayah-import`) completes it.
     *
     * @return int rows in the file
     */
    public static function import(?string $path = null): int
    {
        $path ??= database_path(self::DATA_FILE);
        $file = is_file($path) ? gzopen($path, 'rb') : false;
        if ($file === false) {
            throw new RuntimeException('Wilayah data file is missing or unreadable.');
        }
        $batch = [];
        $count = 0;
        $flush = function () use (&$batch): void {
            if ($batch !== []) {
                DB::table(self::TABLE)->upsert($batch, ['kode'], ['kelurahan', 'kecamatan', 'kota', 'provinsi', 'kodepos', 'search']);
                $batch = [];
            }
        };
        try {
            while (($line = gzgets($file)) !== false) {
                $cells = explode("\t", rtrim($line, "\r\n"));
                if (count($cells) !== 6 || ! preg_match(self::KODE_PATTERN, $cells[0])) {
                    continue;
                }
                [$kode, $kelurahan, $kecamatan, $kota, $provinsi, $kodepos] = $cells;
                $kodepos = preg_match('/^\d{5}$/', $kodepos) ? $kodepos : null;
                $batch[] = compact('kode', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kodepos')
                    + ['search' => mb_substr(self::normalize("{$kelurahan} {$kecamatan} {$kota} {$provinsi} {$kodepos}"), 0, 320)];
                $count++;
                if (count($batch) === 500) {
                    $flush();
                }
            }
            $flush();
        } finally {
            gzclose($file);
        }

        return $count;
    }
}
