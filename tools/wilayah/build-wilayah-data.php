<?php

/*
 * ORD-30 (ADR-064): builds database/data/wilayah_kelurahan.tsv.gz, the kelurahan/desa reference the checkout's
 * "Kelurahan, Kecamatan, Kota, Provinsi, Kode Pos" search reads.
 *
 * Sources (both MIT, Copyright Cahya DSN; see database/data/wilayah_kelurahan.NOTICE.md):
 *   - db/wilayah.sql          from https://github.com/cahyadsn/wilayah          (names, Kepmendagri 2025)
 *   - db/wilayah_kodepos.sql  from https://github.com/cahyadsn/wilayah_kodepos  (kode pos per desa/kelurahan)
 *
 * Usage: php tools/wilayah/build-wilayah-data.php <wilayah.sql> <wilayah_kodepos.sql> <out.tsv.gz>
 * The SQL files are only read as text (never executed). Output: one line per desa/kelurahan,
 * kode \t kelurahan \t kecamatan \t kota \t provinsi \t kodepos (kodepos may be empty), sorted by kode.
 */

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php build-wilayah-data.php <wilayah.sql> <wilayah_kodepos.sql> <out.tsv.gz>\n");
    exit(1);
}

/** @return array<string, string> kode => value from the INSERT tuples of a dump */
function tuples(string $path): array
{
    $text = file_get_contents($path);
    if ($text === false) {
        fwrite(STDERR, "Cannot read {$path}\n");
        exit(1);
    }
    preg_match_all("/\\('([0-9.]{2,13})',\\s*'((?:[^'\\\\]|\\\\.|'')*)'\\)/u", $text, $matches, PREG_SET_ORDER);
    $values = [];
    foreach ($matches as [, $kode, $value]) {
        $values[$kode] = trim(preg_replace('/\s+/u', ' ', str_replace(["\\'", "''"], "'", $value)));
    }

    return $values;
}

$names = tuples($argv[1]);
$postcodes = array_filter(tuples($argv[2]), fn ($code) => preg_match('/^[0-9]{5}$/', $code) === 1);

// The way addresses are written and Biteship names them: "Palu" for Kota Palu, "Kab. Sigi" for Kabupaten Sigi.
$city = fn (string $name) => preg_replace(['/^Kota (Adm\. |Administrasi )?/u', '/^Kabupaten (Adm\. |Administrasi )?/u'], ['', 'Kab. '], $name);
$province = fn (string $name) => ['Daerah Khusus Ibukota Jakarta' => 'DKI Jakarta', 'Daerah Khusus Jakarta' => 'DKI Jakarta',
    'Daerah Istimewa Yogyakarta' => 'DI Yogyakarta'][$name] ?? $name;

$rows = [];
foreach ($names as $kode => $name) {
    if (! preg_match('/^(\d{2})\.(\d{2})\.(\d{2})\.(\d{4})$/', $kode, $part)) {
        continue;
    }
    $kecamatan = $names["{$part[1]}.{$part[2]}.{$part[3]}"] ?? null;
    $kota = $names["{$part[1]}.{$part[2]}"] ?? null;
    $provinsi = $names[$part[1]] ?? null;
    if ($kecamatan === null || $kota === null || $provinsi === null || str_contains($name.$kecamatan.$kota.$provinsi, "\t")) {
        continue;
    }
    $rows[$kode] = implode("\t", [$kode, $name, $kecamatan, $city($kota), $province($provinsi), $postcodes[$kode] ?? '']);
}
ksort($rows, SORT_STRING);

$out = gzopen($argv[3], 'wb9');
gzwrite($out, implode("\n", $rows)."\n");
gzclose($out);

$withPostcode = count(array_filter($rows, fn ($row) => ! str_ends_with($row, "\t")));
fwrite(STDOUT, sprintf("%d desa/kelurahan, %d with kode pos, written to %s\n", count($rows), $withPostcode, $argv[3]));
