# ORD-35: Ubah pesanan saat produk berubah (lokal, 2026-12-12)

Permintaan Owner 12 Des: pesanan yang sudah dibuat cukup diubah (ganti, hapus, tambah produk), tidak perlu pesanan baru, dan harganya ikut terupdate. Ubah pesanan (ORD-27) sudah melakukannya; pemeriksaan ini mencari celah. Lokal, salinan database di worktree, akun Staff Order sintetis (`example.test`) dan pesanan sintetis (nomor `08000000xxxx`) hanya di salinan itu. Biteship dan App tidak dihubungi: Biteship diarahkan ke host `.invalid` supaya tombol Hitung ongkir otomatis tampil, dan pilihan kurir gratis diisi lewat skrip di halaman.

## Yang sudah terpenuhi (browser, alur staf)

| Pesanan | Perubahan | Hasil |
| --- | --- | --- |
| WhatsApp, Ambil di toko, belum bayar | jumlah 1 → 2, hapus satu produk, tambah produk baru | total Rp 1.148.000 → Rp 1.726.000 di ringkasan, halaman pesanan, pesan WhatsApp, dan link customer |
| WhatsApp, Dalam Kota, ongkir Rp 20.000, dibayar Rp 300.000 | ganti produk | "Customer perlu bayar lagi Rp 248.000"; link customer "Sisa yang perlu dibayar Rp 248.000"; sisa dicatat, pesanan Lunas dan lanjut ke Siapkan pesanan |
| WhatsApp, Ambil di toko, lunas Rp 1.056.000 | jumlah 2 → 1 | "Customer lebih bayar Rp 528.000" dengan "Sudah dikembalikan"; dicatat, lanjut packing; sesudah packing ditambah produk: perlu packing ulang, kurang bayar Rp 149.000 |
| Checkout Website, "Menunggu konfirmasi website" | jumlah 1 → 2, tambah produk | tetap menunggu konfirmasi; link customer menampilkan isi dan total baru (Rp 928.000) |
| Checkout Website lama, Dalam Kota → Ambil di toko | ganti produk | total Rp 204.000 → Rp 603.000 (paperbag tetap) |

Tombol Ubah pesanan ada di kartu Produk dipesan, lebar penuh, tinggi 44 px, terlihat tanpa menggulir: [390](tombol-390x844.jpg) (atas tombol 396 px dari 844), [iPad 834](tombol-834x1194.jpg), [1440](tombol-1440x900.jpg) (kolom kanan). Tidak ada gulir ke samping di halaman Ubah pesanan pada 390, 834, 1440.

Gratis ongkir member saat belanja naik melewati minimal tidak diubah: aturan MEMBER-01 tetap (gratis dihitung saat ongkir diisi).

## Celah yang diperbaiki

| Celah | Before | After |
| --- | --- | --- |
| Produk berubah, ongkir kurir lama tetap tanpa tanda (J&T menimbang paket) | [390](before-ubah-produk-berubah-ongkir-390x844.jpg) · [1440](before-ubah-produk-berubah-ongkir-1440x900.jpg) | [390](after-ubah-produk-berubah-ongkir-390x844.jpg) · [1440](after-ubah-produk-berubah-ongkir-1440x900.jpg) "Produk berubah. Hitung ongkir lagi." |
| Pilihan kurir gratis (Rp 0) dibuang saat produk berubah: tanpa tanda, ongkir 0 tersimpan diam-diam | [390](before-ubah-ongkir-gratis-dibuang-390x844.jpg) · [1440](before-ubah-ongkir-gratis-dibuang-1440x900.jpg) | [390](after-ubah-ongkir-gratis-dibuang-390x844.jpg) · [1440](after-ubah-ongkir-gratis-dibuang-1440x900.jpg); hilang begitu staf mengetik ongkir: [390](after-ubah-ongkir-diketik-390x844.jpg) · [1440](after-ubah-ongkir-diketik-1440x900.jpg) |
| Pilihan kurir yang dipilih di halaman mengisi ongkir (Rp 0): sesudah pesan tampil, Rp 0 masih bisa tersimpan | [390](after-ubah-ongkir-gratis-dibuang-390x844.jpg) · [1440](after-ubah-ongkir-gratis-dibuang-1440x900.jpg) (kolom tetap 0) | [390](after-ubah-ongkir-gratis-dikosongkan-390x844.jpg) · [1440](after-ubah-ongkir-gratis-dikosongkan-1440x900.jpg) kolom ongkir dikosongkan |
| Harga kurir tersimpan di pesanan (GoSend gratis Rp 0), produk berubah: tanpa pesan | [390](before-ubah-harga-kurir-tersimpan-390x844.jpg) · [1440](before-ubah-harga-kurir-tersimpan-1440x900.jpg) | [390](after-ubah-harga-kurir-tersimpan-390x844.jpg) · [1440](after-ubah-harga-kurir-tersimpan-1440x900.jpg) pesan tampil, harga tersimpan tidak disentuh |
| Keep yang stoknya sudah dipisahkan, produk berubah: tetap "Stok sudah dipisahkan", sehingga App langsung memotong stok produk baru | Ubah pesanan [390](before-ubah-keep-390x844.jpg) · [1440](before-ubah-keep-1440x900.jpg); halaman pesanan [390](before-pesanan-keep-ulang-390x844.jpg) · [1440](before-pesanan-keep-ulang-1440x900.jpg) | Ubah pesanan [390](after-ubah-keep-390x844.jpg) · [1440](after-ubah-keep-1440x900.jpg); halaman pesanan, kotak di atas sampai stok dipisahkan lagi [390](after-pesanan-keep-ulang-390x844.jpg) · [1440](after-pesanan-keep-ulang-1440x900.jpg), juga di bagian Keep [390](after-hasil-keep-390x844.jpg) · [1440](after-hasil-keep-1440x900.jpg); sesudah tombol ditekan kotak hilang [1440](after-sesudah-pisahkan-1440x900.jpg) |

Dampak ke App (dibaca dari repo App, tidak diubah): stok pesanan online App memotong pesanan Website saat dikemas, diserahkan, selesai, atau keep dengan `keep.stock_set_aside.confirmed` (`online-order-stock.rules.ts` `websiteOutNow`), dan menyelaraskan ke isi pesanan terbaru tiap revisi (webhook `order.changed` → `fetchOrderDetail`). Packing yang di-reset Ubah pesanan mengembalikan stok dan membalik buku penjualan online, lalu dipotong lagi saat dikemas ulang. Keep tidak di-reset sebelumnya, jadi App memindah potongan ke produk baru sebelum barangnya disisihkan; sekarang potongan kembali dulu. Risiko jeda: selama belum dipisahkan ulang, botol keep terhitung di rak dan bisa terjual; karena itu kotak di atas halaman pesanan.

## Tes

- `OrderChangeTest::test_other_products_on_a_keep_are_set_aside_again_and_the_app_reads_it`: tanda dilepas saat produk berubah (tidak saat hanya pengiriman), kotak tampil di halaman pesanan sampai "Stok sudah saya pisahkan" ditekan, Order API mengirim `confirmed` false lalu true.
- `tests/js/order-change-quote.test.mjs`: pesan tampil saat pilihan kurir dibuang (juga Rp 0), saat pesanan punya harga kurir tersimpan, atau ongkir masih terisi; kolom ongkir yang diisi pilihan kurir di halaman dikosongkan; pesan hilang saat staf mengetik ongkir atau memilih kurir.
- `OrderChangeTest::test_ubah_pesanan_knows_a_kept_courier_price_also_a_free_one`: halaman Ubah pesanan tahu pesanan punya harga kurir tersimpan (juga GoSend gratis Rp 0).

## Tidak diperiksa

- Biteship sungguhan dan App sungguhan (keduanya tidak dihubungi). Production tidak disentuh.
