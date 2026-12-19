# UI-AUDIT-04: keranjang di HP lebih rapat dan kalimat langkah 3 (cloud, 2026-12-19)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), deviceScaleFactor 1, `prefers-reduced-motion`. Server PHP bawaan dengan database lokal berisi 22 produk rekaan.

| Bagian | Before | After |
| --- | --- | --- |
| Keranjang, 390 | [before](keranjang-390-before.jpg) | [after](keranjang-390-after.jpg) |
| Keranjang, 1440 | [before](keranjang-1440-before.jpg) | [after](keranjang-1440-after.jpg) |
| Keranjang, 768 | | [after](keranjang-768-after.jpg) |
| Keranjang, 3 pcs (total 7 digit), 360 | | [after](keranjang-qty3-360-after.jpg) |
| Keranjang, 3 pcs (total 7 digit), 320 | | [after](keranjang-qty3-320-after.jpg) |
| Beranda, langkah 3, 390 | [before](beranda-langkah-3-390-before.jpg) | [after](beranda-langkah-3-390-after.jpg) |
| Beranda, langkah 3, 1440 | [before](beranda-langkah-3-1440-before.jpg) | [after](beranda-langkah-3-1440-after.jpg) |

Diukur di browser (after): satu baris barang di 390 turun dari 257 px ke 193 px; di 1440 tetap 195 px. Tanpa geser samping di 320, 360, 390, 768 dan 1440. Total dan jumlah tetap satu garis sampai lebar 360 dengan total 7 digit; di 320 jumlah turun ke baris berikutnya. Tombol Hapus 48 x 44 px. Dicoba di 390: tambah jumlah, Hapus satu barang, Kosongkan (dengan konfirmasi) semuanya bekerja. Belum dicek: HP asli dan produksi.
