# STAFF-CATALOG-01: Staff Order melengkapi dan menayangkan produk (lokal, 2026-12-15)

Lokal di container cloud, Chromium headless lewat Playwright (skrip sementara di luar repo), deviceScaleFactor 2, diperkecil setengah untuk repo. Dua server PHP bawaan: `main` (sebelum) dan branch (sesudah), masing-masing dengan database SQLite sementara berisi data sintetis: akun **Staf Toko** (Staff Order) dan **Husen Owner** (Super Admin), dua draft dari App (satu tanpa ukuran), satu produk App tayang, satu produk manual tayang dengan harga coret, satu produk diarsipkan. Foto produk gambar sintetis. Database dibuang sesudahnya.

| Layar | Sebelum | Sesudah |
| --- | --- | --- |
| Staf, Pesanan Online, 390 (bilah bawah) | [sebelum](before-staff-orders-390x844.jpg) | [sesudah](after-staff-orders-390x844.jpg) |
| Staf, Produk, 390 | [sebelum: 403](before-staff-products-390x844.jpg) | [sesudah](after-staff-products-390x844.jpg) |
| Staf, Produk, 1440 | [sebelum: 403](before-staff-products-1440x900.jpg) | [sesudah](after-staff-products-1440x900.jpg) |
| Staf, edit draft App tanpa ukuran, 390 | - | [sesudah](after-staff-edit-app-draft-390.jpg) |
| Staf, edit draft App tanpa ukuran, 1440 | - | [sesudah](after-staff-edit-app-draft-1440.jpg) |
| Staf, draft diisi (ukuran, notes, foto) sebelum publish, 1440 | - | [sesudah](after-staff-filled-draft-1440.jpg) |
| Staf, sesudah Publish produk, 1440 | - | [sesudah](after-staff-published-1440x900.jpg) |
| Staf, edit produk yang baru tayang (Diubah Staf Toko, kartu foto), 1440 | - | [sesudah](after-staff-edit-after-publish-1440.jpg) |
| Staf, edit produk manual (harga read-only, harga coret teks), 390 | - | [sesudah](after-staff-edit-manual-390.jpg) |
| Staf, edit produk manual, 1440 | - | [sesudah](after-staff-edit-manual-1440.jpg) |
| Owner, edit produk manual, 1440 | [sebelum](before-owner-edit-manual-1440.jpg) | [sesudah](after-owner-edit-manual-1440.jpg) |

Dicek di browser:

- Staf membuka draft App tanpa ukuran, memilih brand dan kategori, mengisi deskripsi, gender, notes, ukuran 100 ml dan satu foto, lalu **Publish produk**: produk tayang dengan harga App Rp 350.000, pesan "Produk tayang: Lattafa Khamrah EDP", halaman edit menampilkan "Diubah Staf Toko, …".
- Staf membuka produk diarsipkan lewat alamat langsung: 403 (satu-satunya error konsol di sesi ini).
- Bilah bawah HP lima item (Pesanan, Pelanggan, Buat, Produk, Akun), Produk aktif di halaman produk; tidak ada gulir mendatar di 390.
- Owner: Tambah manual, tab Diarsipkan, tombol arsip dan input harga coret tetap ada; kartu foto di kolom kanan desktop kini satu per baris sehingga tombol "Arsipkan foto" tidak terpotong (sebelumnya dua per baris dan terpotong).
