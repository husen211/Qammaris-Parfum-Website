# MEMBER-02 langkah 1: penyesuaian "Poin member" dihapus (lokal, 2026-12-13)

Lokal di container cloud: `php artisan serve` dengan database SQLite sementara berisi satu akun Super Admin sintetis dan satu pesanan sintetis (dibuat lewat `CreateOnlineOrder`, dihapus bersama database sementaranya). Chromium headless lewat Playwright, deviceScaleFactor 2, kartu **Opsi lanjutan** dibuka.

| Layar | Before | After |
| --- | --- | --- |
| Opsi lanjutan, 390 | [before](before-opsi-lanjutan-390.png) | [after](after-opsi-lanjutan-390.png) |
| Opsi lanjutan, 1440 | [before](before-opsi-lanjutan-1440.png) | [after](after-opsi-lanjutan-1440.png) |

Diukur di browser: pilihan **Jenis** sebelum = Potongan, Poin member, Tambahan; sesudah = Potongan, Tambahan (390 dan 1440). Keterangan kartu jadi "Penyesuaian harga, batalkan pesanan". Isian **Alasan** selalu tampil dan wajib.

## Langkah 4: poin & voucher member di pesanan buatan staf

Lokal di container cloud (2026-12-13): `php artisan serve` dengan database SQLite sementara (satu akun Staff Order sintetis, dua pesanan sintetis Ambil di toko Rp400.000 lewat `CreateOnlineOrder`), `APP_ENV=local`, alamat App `http://127.0.0.1:8041` = server Node kecil yang meniru `/members/wallet` dan `/orders/{id}/member-redemption` dengan data sintetis (saldo 420 poin, voucher stamp Rp100.000 dan voucher Platinum Rp50.000, min Rp300.000). App asli tidak dihubungi. Chromium headless lewat Playwright, deviceScaleFactor 2, kartu **Produk dipesan**. Semua data sementara dihapus.

| Layar | 390 | 1440 |
| --- | --- | --- |
| Saklar mati (= sebelum fitur) | [390](langkah4-sakelar-mati-390.png) | [1440](langkah4-sakelar-mati-1440.png) |
| Saklar hidup, belum dipakai | [390](langkah4-sebelum-390.png) | [1440](langkah4-sebelum-1440.png) |
| Sesudah Pakai 120 poin + Voucher Platinum | [390](langkah4-sesudah-390.png) | [1440](langkah4-sesudah-1440.png) |
| App tidak menjawab saat Pakai | [390](langkah4-belum-pasti-390.png) | |
| Saklar dimatikan, poin masih terpasang (hanya Lepas) | [390](langkah4-sakelar-mati-terpakai-390.png) | |
| Permintaan belum pasti, saklar hidup (QC putaran 2) | [390](langkah4-qc2-belum-pasti-390.png) | |
| Penyesuaian harga ditahan selama poin terpasang | [390](langkah4-qc2-harga-ditahan-390.png) | |
| Ubah pesanan: ganti barang menunggu Lepas, ongkir tetap bisa | [390](langkah4-qc2-ubah-pesanan-390.png) | [1440](langkah4-qc2-ubah-pesanan-1440.png) |

Diukur di browser: tanpa scroll mendatar di 390 dan 1440; tombol dan petak voucher tinggi minimal 44 px. Pakai 120 poin + Voucher Platinum: baris **Poin & voucher member Rp -80.000**, total Rp320.000, saldo 300 poin. **Pakai semua** dengan voucher stamp mengisi 420 (saldo 300 + 120 yang sedang dipakai; sisa belanja Rp300.000 = 1.200 poin). App dimatikan lalu Pakai: pesan "Qammaris App belum menjawab. Tekan Pakai atau Lepas lagi.", baris lama tetap, hanya Lepas.

Sesudah QC putaran 1 dan 2 (2026-12-13): tombol **Ubah pesanan** tetap ada; halaman ubah menampilkan "Lepas poin & voucher member dulu, lalu ganti barang." dan server menolak ganti barang (ongkir dan pengiriman tetap bisa). Opsi lanjutan menampilkan "Lepas poin & voucher member dulu, lalu ubah harga." sampai dipacking. Permintaan yang masih tercatat tampil "Poin & voucher member belum pasti. Tekan Pakai atau Lepas lagi dulu." lalu hilang sesudah Pakai dijawab App. Tanpa scroll mendatar di 390 dan 1440.
