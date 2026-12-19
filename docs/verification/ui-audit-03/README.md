# UI-AUDIT-03: beranda dirapikan dan tombol keranjang menempel di HP (cloud, 2026-12-19)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), deviceScaleFactor 1, `prefers-reduced-motion`. Server PHP bawaan dengan database lokal berisi 22 produk rekaan.

| Bagian | Before | After |
| --- | --- | --- |
| Beranda, blok "About Qammaris" kedua, 390 | [before](beranda-about-kedua-390-before.jpg) | dihapus: [bawah hero](beranda-bawah-hero-390-after.jpg) |
| Beranda, blok "About Qammaris" kedua, 1440 | [before](beranda-about-kedua-1440-before.jpg) | dihapus: [bawah hero](beranda-bawah-hero-1440-after.jpg) |
| Beranda, tentang toko, 390 | [before](beranda-tentang-390-before.jpg) | [after](beranda-tentang-390-after.jpg) |
| Beranda, tentang toko, 1440 | [before](beranda-tentang-1440-before.jpg) | [after](beranda-tentang-1440-after.jpg) |
| Beranda, tiga langkah, 390 | [before](beranda-cara-pesan-390-before.jpg) | [after](beranda-cara-pesan-390-after.jpg) |
| Beranda, tiga langkah, 1440 | [before](beranda-cara-pesan-1440-before.jpg) | [after](beranda-cara-pesan-1440-after.jpg) |
| Produk, paling atas, 390 | [before](produk-atas-390-before.jpg) | [after](produk-atas-390-after.jpg) |
| Produk, digulir ke bawah, 390 | [before](produk-digulir-390-before.jpg) | [after](produk-digulir-390-after.jpg) |
| Produk, digulir ke bawah, 1440 | [before](produk-digulir-1440-before.jpg) | [after](produk-digulir-1440-after.jpg) |
| Produk, tombol halaman terlihat, 390 | | [after](produk-tombol-terlihat-390-after.jpg) |
| Produk, paling bawah, 390 | | [after](produk-paling-bawah-390-after.jpg) |

Diukur di browser (after): beranda dan halaman produk tanpa geser samping pada 390 dan 1440; tinggi beranda 390 turun dari 10.934 px ke 10.000 px. Bilah produk: tampil selama tombol halaman di luar layar, hilang saat tombol itu terlihat, tidak tampil di 1440, tinggi 73 px dengan tombol 48 px, footer tidak tertutup di paling bawah. Menekan tombol bilah menambah 1 barang ke keranjang (label "Ditambahkan", lalu kembali). Belum dicek: HP asli (Safari iPhone, area aman bawah), produksi, dan bilah bersama banner izin cookie pada kunjungan pertama (banner itu di atas bilah sampai dijawab, sama seperti di bilah checkout).
