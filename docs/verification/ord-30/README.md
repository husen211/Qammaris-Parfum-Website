# ORD-30: alamat checkout baru dan cari alamat Google di peta (lokal, 2026-12-07)

Lokal, laptop, built-in browser. "Before" = `main` (`9c5dc31`) di salinan sementara; "after" = branch `claude/checkout-alamat-baru-6be4a4`. Produk uji `uji-ongkir-musk` (900027) sementara `availability_checked_at=now()`, lalu dikembalikan ke `2026-11-12 02:18:51`. Akun staf sintetis sementara dihapus sesudahnya. Tidak ada pesanan dibuat (18 pesanan lokal, id terakhir 39, sebelum dan sesudah). Biteship memakai key uji (sandbox).

## Before (main)

- 390: [checkout atas](before-390-checkout-top.jpg) ("Data penerima" dulu), [cari kecamatan](before-390-area-search.jpg) (hanya kecamatan Biteship), [pengiriman](before-390-shipping.jpg), [Ambil di toko menyembunyikan alamat](before-390-pickup-hides-address.jpg) padahal Instan masih menulis "Tentukan titik di peta (di atas)", [dialog peta dengan kolom tempel](before-390-map-dialog-paste.jpg).
- 1440: [checkout](before-1440-checkout.jpg).

## After

- 390, [checkout atas](after-390-checkout-top.jpg): mulai di "Alamat pengiriman", `+62`, satu kolom daerah, Detail alamat, bar "Total tagihan" di bawah, tanpa menu/footer situs.
- 390, [cari kelurahan "lere"](after-390-kelurahan-search.jpg): 20 hasil, Lere Palu Barat paling atas. [Dipilih](after-390-kelurahan-chosen.jpg): label utuh dengan ×; server mengembalikan area Biteship `…IDZ94221` dan J&T terhitung (Rp 5.500 setelah potongan).
- 390, [kartu Pin alamat dan pengiriman](after-390-pin-card-shipping.jpg).
- 390, Google key ada: [kotak cari di atas peta, fokus → "Gunakan lokasi saya sekarang"](after-390-map-search-focus.jpg); [mengetik "masjid agung"](after-390-map-search-error.jpg) → keadaan gagal "Pencarian alamat sedang tidak bisa dipakai. Geser peta ke titik antar." Panah bawah menyorot baris (`aria-activedescendant`), Escape hanya menutup daftar (dialog tetap terbuka). Baris "Gunakan lokasi saya sekarang" menjalankan alur lokasi yang sama (browser ini menolak izin lokasi, jadi teksnya "Izin lokasi … ditolak").
- 390, tanpa Google key: [peta OpenStreetMap tanpa kotak cari](after-390-map-no-google-key.jpg); [titik dipasang](after-390-pin-chosen.jpg) dengan ringkasan, peta kecil, "Ubah titik", dan peringatan kecamatan lain + "Cari kelurahan di Palu Selatan"; [ongkir instan](after-390-instant-priced.jpg) GrabExpress Rp 12.000, GoSend Rp 17.000; [bar total dibuka](after-390-total-bar-open.jpg) (Rp 201.000).
- 390, [Ambil di toko](after-390-pickup-keeps-address.jpg): alamat tetap terlihat, tidak wajib, catatan satu baris; [kembali ke J&T](after-390-back-to-courier.jpg): alamat wajib lagi, total Rp 194.500.
- 1440: [checkout](after-1440-checkout.jpg) (ringkasan tetap di kanan, bar total tidak menempel), [cari kelurahan di panel tengah](after-1440-kelurahan-dialog.jpg).
- 1440, admin Buat pesanan → Isi sekarang: [tempel koordinat terbaca](after-1440-admin-paste.jpg) ("±2,6 km dari toko · sekitar Palu Selatan"); [nama tempat → "Tekan Cari untuk mencari tempat ini di Google Maps."](after-1440-admin-search-hint.jpg); ["Cari" membuka daftar di bawah kolom](after-1440-admin-search-error.jpg) dengan keadaan gagal.

## Belum terlihat berhasil

- **Saran Google dan memilih tempat** (checkout, link pesanan, kartu admin) tidak terlihat jalan di laptop: key lokal ditolak Google untuk setiap alamat lokal yang dicoba (`RefererNotAllowedMapError` untuk `127.0.0.1:8000/8010/8030/8031` dan `localhost:8000`). Mengubah batasan key di luar wewenang sesi ini. Yang teruji: logika baris saran dan saran terpilih → titik (kartu admin) lewat tes node; keadaan gagal, daftar fokus, keyboard, dan fallback tanpa key di browser.
- Peta Google di dialog juga gagal dimuat karena hal yang sama; "Pakai titik ini" lalu error di console (`center` tanpa peta). Ini perilaku lama `google-maps.js` saat Google menolak key (sama di main), dicatat sebagai tindak lanjut.
- Link pesanan (`/pesanan/{token}`) memakai partial alamat yang sama; diuji di tes PHP, tidak difoto.
- HP sungguhan belum.
