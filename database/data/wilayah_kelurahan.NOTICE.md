# wilayah_kelurahan.tsv.gz: source and licence

ORD-30 / ADR-064. One line per desa/kelurahan in Indonesia:
`kode \t kelurahan \t kecamatan \t kota \t provinsi \t kodepos` (83.762 rows, built 2026-12-07 with
`tools/wilayah/build-wilayah-data.php`). City names are shortened the way addresses are written ("Kota Palu" → "Palu",
"Kabupaten Sigi" → "Kab. Sigi"); "Daerah Khusus Ibukota Jakarta" → "DKI Jakarta", "Daerah Istimewa Yogyakarta" →
"DI Yogyakarta". Nothing else is changed.

Sources, both downloaded 2026-12-07:

- Names and codes: `db/wilayah.sql` of <https://github.com/cahyadsn/wilayah> (Kepmendagri No. 300.2.2-2138 / 300.2.2-2430
  Tahun 2025), MIT License, Copyright (c) 2017-2025 Cahya DSN.
- Kode pos: `db/wilayah_kodepos.sql` of <https://github.com/cahyadsn/wilayah_kodepos>, MIT License, Copyright (c) 2024 Cahya DSN.

The administrative names and codes themselves come from a decision of the Minister of Home Affairs (Kepmendagri), which
Indonesian copyright law (UU 28/2014 Pasal 42) does not protect.

## MIT License (both repositories, same text)

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
