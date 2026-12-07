# ORD-33: staf pilih "Daerah pengiriman" untuk Kirim ke luar kota (lokal, 2026-12-07)

Lokal, laptop, Chrome headless lewat DevTools protocol (skrip sementara di scratchpad, tidak di repo). Server PHP bawaan memakai **salinan sementara** database lokal (migrasi ORD-33 dijalankan di salinan saja). Server dicek memakai salinan: akun staf uji hanya ada di salinan, lalu dihapus bersama salinannya. "Buat pesanan" tidak pernah terkirim (submit dihentikan skrip), jadi tidak ada pesanan baru. Untuk Data penerima, Ubah pesanan dan alamat tersimpan, pesanan 39 dan satu alamat pelanggan di **salinan** dijadikan tujuan luar kota lama (kode pos 90111, tanpa kelurahan). Database lokal asli tetap 18 pesanan, id terakhir 39, dan produk 900027 tidak berubah. Biteship memakai key uji (sandbox). Peta Google kadang menampilkan "Ups! Ada sesuatu yang salah" karena key peta tidak mengizinkan 127.0.0.1; itu di luar ORD-33.

## Before

- Kirim ke luar kota dengan "Kode pos (opsional)": [390](../ord-30/after-390-admin-luar-kota.jpg), [1440](../ord-30/after-1440-admin-luar-kota.jpg).
- Alamat tersimpan pelanggan dengan kode pos: [390](../ord-31/after-tersimpan-390.png).

## After

1. Buat pesanan → Isi sekarang → Kirim ke luar kota, field kosong: [390](390-1-buat-luar-kota-kosong.jpg) / [1440](1440-1-buat-luar-kota-kosong.jpg). Label "Daerah pengiriman", placeholder sama dengan checkout.
2. "Buat pesanan" tanpa daerah: [390](390-2-buat-daerah-wajib.jpg) / [1440](1440-2-buat-daerah-wajib.jpg). "Pilih daerah pengiriman." di bawah field, fokus ke field, form tidak terkirim.
3. Dialog pencarian yang sama dengan checkout, "parado bima": [390](390-3-dialog-hasil.jpg) (layar penuh) / [1440](1440-3-dialog-hasil.jpg) (panel di tengah).
4. Daerah jauh dipilih (Paradorato, Kab. Bima): [390](390-4-buat-daerah-terisi.jpg) / [1440](1440-4-buat-daerah-terisi.jpg). Tombol × untuk menghapus; fokus kembali ke field.
5. Daerah di Palu (Lere, Palu Barat) saat Kirim ke luar kota: [390](390-5-buat-notice-dalam-kota.jpg) / [1440](1440-5-buat-notice-dalam-kota.jpg). Pemberitahuan "Daerah ini di sekitar Palu. Ganti ke Pengiriman Dalam Kota?" dengan [Ganti]; tidak pindah sendiri.
6. Data penerima pesanan luar kota lama: [390](390-6-data-penerima-lama.jpg). Field kosong dengan "Kode pos tercatat: 90111."; pesanan bisa disimpan tanpa memilih selama alamat tidak diubah. Setelah Karuwisi (Makassar) dipilih dan disimpan: [1440](1440-6-data-penerima-tersimpan.jpg).
7. Pembayaran → "Hitung ongkir otomatis" sesudah daerah tersimpan: [390](390-7-hitung-ongkir-jnt.jpg). J&T Rp 23.000 → Rp 16.000 (potongan 30%), dihitung ke area Biteship kelurahan itu (Panakkukang, Makassar, 90232), bukan ke kode pos lama 90111.
8. Ubah pesanan, "Daerah pengiriman" tepat di bawah Alamat: [390](390-8-ubah-pesanan.jpg) / [1440](1440-8-ubah-pesanan.jpg). "Hitung ongkir otomatis" mengirim kode daerah: [390](390-8b-ubah-pesanan-ongkir.jpg) / [1440](1440-8b-ubah-pesanan-ongkir.jpg).
9. Alamat tersimpan pelanggan (luar kota lama), form Ubah: [390](390-9-alamat-tersimpan.jpg) / [1440](1440-9-alamat-tersimpan.jpg). Field yang sama dengan "Kode pos tercatat: 90111.".

Tidak diubah: Ambil di toko dan Pengiriman Dalam Kota, kartu titik antar, dan pemberitahuan cakupan dengan [Ganti].

## Setelah PR #224 digabung (2026-12-07)

PR #224 memindahkan `name="location_url"` ke field tersembunyi `[data-pin-value]`, karena kolom yang terlihat bisa berisi nama tempat. Dua skrip halaman masih memakai field yang lama. Keduanya diperbaiki dan dicek pada salinan database baru (nama satu pelanggan diganti di salinan saja):

- Buat pesanan, memilih alamat tersimpan yang punya titik. Sebelum diperbaiki, titik hilang: kartu tetap "Belum ada titik antar" dan nilai tersimpan kosong ([390](before-390-pin-alamat-tersimpan.jpg)). Sesudahnya titik tampil di kartu, terbaca ±3,6 km, dan nilai tersimpan sama dengan yang terlihat ([390](review-390-pin-alamat-tersimpan.jpg); 1440 sama).
- Ubah pesanan, "Hitung ongkir otomatis" untuk Pengiriman Dalam Kota membaca titik dari field tersembunyi: GrabExpress Rp 11.000 dan GoSend Rp 15.000 ([1440](review-1440-ubah-kurir-instan.jpg); 390 sama).
