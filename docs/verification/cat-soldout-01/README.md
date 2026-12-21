# CAT-SOLDOUT-01: produk Habis abu-abu dan paling belakang (cloud, 2026-12-21)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), `prefers-reduced-motion`, 390 memakai emulasi sentuh. Server PHP bawaan dengan database lokal berisi 34 produk rekaan (foto botol buatan), 6 di antaranya Habis (3 terlaris, 1 dengan Restok segera, 1 tanpa foto). "Before" = `main` 390b929 dengan data yang sama.

| Bagian | Before | After |
| --- | --- | --- |
| Katalog halaman 1, 390 | [before](katalog-hal-1-390-before.jpg) | [after](katalog-hal-1-390-after.jpg) |
| Katalog halaman 1, 1440 | [before](katalog-hal-1-1440-before.jpg) | [after](katalog-hal-1-1440-after.jpg) |
| Katalog halaman terakhir, 390 | | [after](katalog-hal-terakhir-390-after.jpg) |
| Katalog halaman terakhir, 1440 | | [after](katalog-hal-terakhir-1440-after.jpg) |
| Urutan Harga termurah, 390 | [before](katalog-harga-termurah-390-before.jpg) | [after](katalog-harga-termurah-390-after.jpg) |
| Beranda Produk Terlaris, ujung rail, 1440 | [before](beranda-terlaris-ujung-1440-before.jpg) | [after](beranda-terlaris-ujung-1440-after.jpg) |
| Beranda Produk Terlaris, 390 | | [after](beranda-terlaris-390-after.jpg) |
| Produk Habis tanpa foto, 390 | | [after](habis-tanpa-foto-390-after.jpg) |

Dibaca dari halaman (H = kartu Habis, titik = lainnya), 24 kartu per halaman:

- Before, halaman 1: `H.H.H.......HH......H...`; urutan Harga termurah: `H.HH...H...H........H...`.
- After, halaman 1 dan Harga termurah: tanpa H; halaman 2 (terakhir): `....HHHHHH`.

Tanpa geser samping di 320, 390 dan 1440; tanpa error konsol. Tulisan "Habis" 78 px di kartu selebar 173 px dan tetap di atas foto setelah foto diseimbangkan ulang (canvas). Rail beranda: 9 terlaris ready dulu, lalu 1 terlaris Habis. Belum dicek: HP asli dan produksi.
