# UI-AUDIT-01: tulisan kecil, emas pucat, target sentuh dan teks langkah checkout di toko (cloud, 2026-12-19)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), deviceScaleFactor 1, `prefers-reduced-motion`. Server PHP bawaan dengan database lokal berisi 22 produk rekaan dari seeder sementara (tidak di repo). Status stok di gambar ("stok belum diperbarui") berasal dari data rekaan itu, bukan dari produksi. Belum dicek di HP asli.

| Halaman | Before | After |
| --- | --- | --- |
| Katalog, kartu produk, 390 | [before](before-katalog-390x844.jpg) | [after](after-katalog-390x844.jpg) |
| Katalog, kartu produk, 1440 | [before](before-katalog-1440x900.jpg) | [after](after-katalog-1440x900.jpg) |
| Beranda, "How it goes", 390 | [before](before-beranda-cara-pesan-390x844.jpg) | [after](after-beranda-cara-pesan-390x844.jpg) |
| Beranda, langkah 3, 390 | [before](before-beranda-langkah-3-390x844.jpg) | [after](after-beranda-langkah-3-390x844.jpg) |
| Beranda, "How it goes", 1440 | [before](before-beranda-cara-pesan-1440x900.jpg) | [after](after-beranda-cara-pesan-1440x900.jpg) |
| Beranda, Baru Tiba, 390 | [before](before-beranda-baru-tiba-390x844.jpg) | [after](after-beranda-baru-tiba-390x844.jpg) |
| Beranda, Baru Tiba, 1440 | [before](before-beranda-baru-tiba-1440x900.jpg) | [after](after-beranda-baru-tiba-1440x900.jpg) |
| Keranjang dengan dua produk, 390 | [before](before-keranjang-390x844.jpg) | [after](after-keranjang-390x844.jpg) |
| Keranjang dengan dua produk, 1440 | [before](before-keranjang-1440x900.jpg) | [after](after-keranjang-1440x900.jpg) |
| Lokasi, bagian atas, 390 | [before](before-lokasi-atas-390x844.jpg) | [after](after-lokasi-atas-390x844.jpg) |
| Lokasi, bagian atas, 1440 | [before](before-lokasi-atas-1440x900.jpg) | [after](after-lokasi-atas-1440x900.jpg) |
| Lokasi, Alamat & Kontak, 390 | [before](before-lokasi-kontak-390x844.jpg) | [after](after-lokasi-kontak-390x844.jpg) |
| Lokasi, Alamat & Kontak, 1440 | [before](before-lokasi-kontak-1440x900.jpg) | [after](after-lokasi-kontak-1440x900.jpg) |

Diukur di browser (after, 390): di `/`, `/products`, `/products/{slug}`, `/cart`, `/store/location`, `/store/retur`, `/fragrance-quiz`, `/brand/{slug}` tidak ada lagi teks di bawah 11 px selain angka lencana keranjang (10 px); `scrollWidth` sama dengan lebar layar di semua halaman itu; kolom cari katalog 16 px; "Petunjuk arah", "Chat WhatsApp", "Kenali Qammaris" dan "Kunjungi toko di Palu" setinggi 44 px (dulu 19 sampai 29 px), area tekan "Lihat semua produk baru" 44 px (dulu 21 px); teks emas kecil di latar terang memakai `#806025` (5,5:1 di krem, dulu `#C5A059` 2,3 sampai 2,5:1). Judul besar beraksen emas ("How it goes", "untuk warga Palu") dan emas di latar gelap tidak diubah.
