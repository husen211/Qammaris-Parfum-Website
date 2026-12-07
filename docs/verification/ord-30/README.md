# ORD-30: alamat checkout baru dan cari alamat Google di peta (lokal, 2026-12-07)

Lokal, laptop, built-in browser. "Before" = `main` (`9c5dc31`) di salinan sementara; "after" = branch `claude/checkout-alamat-baru-6be4a4`. Produk uji `uji-ongkir-musk` (900027) sementara `availability_checked_at=now()`, lalu dikembalikan ke `2026-11-12 02:18:51`. Akun staf sintetis sementara dihapus sesudahnya. Tidak ada pesanan dibuat (18 pesanan lokal, id terakhir 39, sebelum dan sesudah). Biteship memakai key uji (sandbox).

## Before (main)

- 390: [checkout atas](before-390-checkout-top.jpg) ("Data penerima" dulu), [cari kecamatan](before-390-area-search.jpg) (hanya kecamatan Biteship), [pengiriman](before-390-shipping.jpg), [Ambil di toko menyembunyikan alamat](before-390-pickup-hides-address.jpg) padahal Instan masih menulis "Tentukan titik di peta (di atas)", [dialog peta dengan kolom tempel](before-390-map-dialog-paste.jpg).
- 1440: [checkout](before-1440-checkout.jpg).

## After

- 390, [checkout atas](after-390-checkout-top.jpg): mulai di "Alamat pengiriman", `+62`, satu kolom daerah, Detail alamat, bar "Total tagihan" di bawah, tanpa menu/footer situs.
- 390, [cari kelurahan "lere"](after-390-kelurahan-search.jpg): 20 hasil, Lere Palu Barat paling atas. [Dipilih](after-390-kelurahan-chosen.jpg): label utuh dengan ×; server mengembalikan area Biteship `…IDZ94221` dan J&T terhitung (Rp 5.500 setelah potongan).
- 390, [kartu Pin alamat dan pengiriman](after-390-pin-card-shipping.jpg).
- 390, Google key ada: [kotak cari di atas peta, fokus → "Gunakan lokasi saya sekarang"](after-390-map-search-focus.jpg); [mengetik "masjid agung"](after-390-map-search-error.jpg) → keadaan gagal (saat itu "Pencarian alamat sedang tidak bisa dipakai. Geser peta ke titik antar."; kini satu kalimat "Pencarian alamat gagal, geser peta ke titik antar.") Panah bawah menyorot baris (`aria-activedescendant`), Escape hanya menutup daftar (dialog tetap terbuka). Baris "Gunakan lokasi saya sekarang" menjalankan alur lokasi yang sama (browser ini menolak izin lokasi, jadi teksnya "Izin lokasi … ditolak").
- 390, tanpa Google key: [peta OpenStreetMap tanpa kotak cari](after-390-map-no-google-key.jpg); [titik dipasang](after-390-pin-chosen.jpg) dengan ringkasan, peta kecil, "Ubah titik", dan peringatan kecamatan lain + "Cari kelurahan di Palu Selatan"; [ongkir instan](after-390-instant-priced.jpg) GrabExpress Rp 12.000, GoSend Rp 17.000; [bar total dibuka](after-390-total-bar-open.jpg) (Rp 201.000).
- 390, [Ambil di toko](after-390-pickup-keeps-address.jpg): alamat tetap terlihat, tidak wajib, catatan satu baris; [kembali ke J&T](after-390-back-to-courier.jpg): alamat wajib lagi, total Rp 194.500.
- 1440: [checkout](after-1440-checkout.jpg) (ringkasan tetap di kanan, bar total tidak menempel), [cari kelurahan di panel tengah](after-1440-kelurahan-dialog.jpg).
- 1440, admin Buat pesanan → Isi sekarang: [tempel koordinat terbaca](after-1440-admin-paste.jpg) ("±2,6 km dari toko · sekitar Palu Selatan"); [nama tempat → "Tekan Cari untuk mencari tempat ini di Google Maps."](after-1440-admin-search-hint.jpg); ["Cari" membuka daftar di bawah kolom](after-1440-admin-search-error.jpg) dengan keadaan gagal.

## Belum terlihat berhasil

- **Saran Google dan memilih tempat** (checkout, link pesanan, kartu admin) tidak terlihat jalan di laptop: key lokal ditolak Google untuk setiap alamat lokal yang dicoba (`RefererNotAllowedMapError` untuk `127.0.0.1:8000/8010/8030/8031` dan `localhost:8000`). Mengubah batasan key di luar wewenang sesi ini. Yang teruji: logika baris saran dan saran terpilih → titik (kartu admin) lewat tes node; keadaan gagal, daftar fokus, keyboard, dan fallback tanpa key di browser.
- Peta Google di dialog juga gagal dimuat karena hal yang sama; "Pakai titik ini" lalu error di console (`center` tanpa peta). Ini perilaku lama `google-maps.js` saat Google menolak key (sama di main), dicatat sebagai tindak lanjut.
- Link pesanan (`/pesanan/{token}`) memakai partial alamat yang sama; diuji di tes PHP, tidak difoto.
- HP sungguhan belum.

## Tambahan Owner 2026-12-07 (PR #218, commit kedua dan ketiga)

Cara: Chrome headless lewat DevTools protocol (skrip sementara di scratchpad, tidak di repo), karena panel browser bawaan tersembunyi dan fotonya terpotong. Halaman admin dibuka sebagai akun staf sintetis sementara; `submit` halaman selalu dihentikan oleh listener uji, jadi tidak ada pesanan dibuat. Langkah Pembayaran difoto dari salinan sementara database lokal (order 22 dikembalikan ke aktif/belum lunas di salinan saja), lalu salinan dihapus. Peta Google di kartu admin menampilkan error karena key lokal ditolak Google untuk alamat lokal (sama seperti di atas), bukan karena perubahan ini.

### Pembayaran tanpa tautan Maps, kartu Titik antar admin

- Before: [Pembayaran 1440 dengan "Buka titik antar di Maps"](before-1440-admin-pembayaran.jpg); kartu lama: [tempel](after-1440-admin-paste.jpg), [nama tempat](after-1440-admin-search-hint.jpg).
- After: Pembayaran [390](after-390-admin-pembayaran.jpg) / [1440](after-1440-admin-pembayaran.jpg) tanpa tautan Maps. Kartu: kosong dengan placeholder "Tempel link atau cari alamat" [390](after-390-admin-card-empty.jpg) / [1440](after-1440-admin-card-empty.jpg); tempel koordinat → "Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan" [390](after-390-admin-card-paste.jpg) / [1440](after-1440-admin-card-paste.jpg); ketik alamat → "Tekan Cari untuk mencari alamat ini." [390](after-390-admin-card-search-hint.jpg) / [1440](after-1440-admin-card-search-hint.jpg); Cari → "Pencarian alamat gagal, geser peta ke titik antar." (key lokal ditolak) [390](after-390-admin-card-search.jpg) / [1440](after-1440-admin-card-search.jpg).

### Cara menerima staf (Buat pesanan → Data penerima → Isi sekarang)

- Before: [390 select "Pilih..."](before-390-admin-cara-menerima.jpg), [390 dalam kota](before-390-admin-dalam-kota.jpg), [390 luar kota tanpa kartu titik](before-390-admin-luar-kota.jpg), [1440](before-1440-admin-cara-menerima.jpg).
- After, 390 dan 1440:
  - belum dipilih: grup disorot, "Pilih cara menerima dulu. Kolom alamat muncul setelah ini.", alamat/kode pos/kartu tersembunyi [390](after-390-admin-cara-menerima.jpg) / [1440](after-1440-admin-cara-menerima.jpg);
  - "Buat pesanan" tanpa pilihan: submit dihentikan, "Pilih cara menerima pesanan." di grup, fokus ke pilihan pertama [390](after-390-admin-cara-error.jpg) / [1440](after-1440-admin-cara-error.jpg);
  - Ambil di toko: tanpa alamat dan peta [390](after-390-admin-ambil-di-toko.jpg) / [1440](after-1440-admin-ambil-di-toko.jpg);
  - Pengiriman Dalam Kota dengan titik Petobo: alamat, kartu wajib dengan peta, tanpa pemberitahuan [390](after-390-admin-dalam-kota.jpg) / [1440](after-1440-admin-dalam-kota.jpg);
  - Kirim ke luar kota dengan titik Petobo: "Titik ini masih di area kurir instan. Ganti ke Pengiriman Dalam Kota?" [390](after-390-admin-notice-ganti-dalam-kota.jpg) / [1440](after-1440-admin-notice-ganti-dalam-kota.jpg);
  - Pengiriman Dalam Kota dengan titik Makassar: "Titik ini di luar jangkauan kurir instan. Ganti ke Kirim ke luar kota?" [390](after-390-admin-notice-ganti-luar-kota.jpg) / [1440](after-1440-admin-notice-ganti-luar-kota.jpg);
  - sesudah "Ganti": Kirim ke luar kota, kode pos tampil, titik Makassar diterima (opsional) [390](after-390-admin-luar-kota.jpg) / [1440](after-1440-admin-luar-kota.jpg).

### Gaya formulir alamat checkout

- Before: [390](after-390-checkout-top.jpg) dan [1440](after-1440-checkout.jpg) dari commit pertama.
- After: ikon kecil di dalam kolom (orang, telepon, kaca pembesar, rumah), placeholder contoh, satu baris bantuan "Nomor WhatsApp, boleh diawali 08.", label "Daerah pengiriman" [390 atas](after-style-390-checkout-top.jpg) / [390 alamat dan Pin alamat](after-style-390-checkout-alamat.jpg) / [1440 atas](after-style-1440-checkout-top.jpg) / [1440 alamat](after-style-1440-checkout-alamat.jpg).

### Pin alamat wajib di Palu, Sigi, Donggala

Chrome headless, server lokal tanpa Google key (peta OpenStreetMap). Nomor HP sengaja "12" supaya server tidak pernah membuat pesanan.

- Before: [390](after-style-390-checkout-alamat.jpg) / [1440](after-style-1440-checkout-alamat.jpg) "Pin alamat (opsional)".
- After:
  - Lere, Palu Barat dipilih → "Pin alamat *": [390](after-390-pin-wajib.jpg) / [1440](after-1440-pin-wajib.jpg).
  - J&T dipilih lalu "Lanjut ke pembayaran" tanpa pin → kartu merah, "Tandai titik alamat di peta.", fokus di "Tandai lokasi", tidak ada request ke server: [390](after-390-pin-wajib-error.jpg) / [1440](after-1440-pin-wajib-error.jpg).
  - Dalaka, Sindue, Kab. Donggala dengan pin -0.47, 119.79 (di luar kotak layanan instan) dikirim dengan J&T. Server menolak hanya karena nomor HP. Halaman kembali dengan pin tersimpan, "Di luar jangkauan kurir instan. Pakai J&T.", grup Instan tersembunyi, dan J&T tetap ada: [390](after-390-pin-luar-jangkauan.jpg) / [1440](after-1440-pin-luar-jangkauan.jpg). Peta kecil tampil kosong karena ubin OpenStreetMap belum termuat di headless.
- Sebelum perbaikan, penolakan setelah mencari daerah membuka JSON `/cart/checkout/wilayah`. Kini penolakan kembali ke checkout.
- Pin di luar kotak dipasang lewat kolom tersembunyi, lalu dicek pada halaman yang kembali sesudah penolakan (alur restore). Memasang pin dengan menggeser peta di luar kotak belum difoto. Kodenya sama (`showPin`), dan peta di headless tidak bisa digeser dari skrip.
