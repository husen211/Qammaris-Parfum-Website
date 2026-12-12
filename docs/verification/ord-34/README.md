# ORD-34: Ubah pesanan saat produk berubah (lokal, 2026-12-12)

Permintaan Owner 12 Des: pesanan yang sudah dibuat cukup diubah (ganti, hapus, tambah produk), tidak perlu pesanan baru, dan harganya ikut terupdate. Ubah pesanan (ORD-27) sudah melakukannya; pemeriksaan ini mencari celah. Lokal, salinan database di worktree, akun Staff Order sintetis (`example.test`) dan pesanan sintetis (nomor `08000000xxxx`) hanya di salinan itu. Biteship dan App tidak dihubungi: jawaban tier member diisi ke cache salinan, Biteship diarahkan ke host `.invalid` supaya tombol Hitung ongkir otomatis tampil.

## Yang sudah terpenuhi (browser, alur staf)

| Pesanan | Perubahan | Hasil |
| --- | --- | --- |
| WhatsApp, Ambil di toko, belum bayar | jumlah 1 → 2, hapus satu produk, tambah produk baru | total Rp 1.148.000 → Rp 1.726.000 di ringkasan, halaman pesanan, pesan WhatsApp, dan link customer |
| WhatsApp, Dalam Kota, ongkir Rp 20.000, dibayar Rp 300.000 | ganti produk | "Customer perlu bayar lagi Rp 248.000"; link customer "Sisa yang perlu dibayar Rp 248.000"; sisa dicatat, pesanan Lunas dan lanjut ke Siapkan pesanan |
| WhatsApp, Ambil di toko, lunas Rp 1.056.000 | jumlah 2 → 1 | "Customer lebih bayar Rp 528.000" dengan "Sudah dikembalikan"; dicatat, lanjut packing; sesudah packing ditambah produk: perlu packing ulang, kurang bayar Rp 149.000 |
| Checkout Website, "Menunggu konfirmasi website" | jumlah 1 → 2, tambah produk | tetap menunggu konfirmasi; link customer menampilkan isi dan total baru (Rp 928.000) |
| Checkout Website lama, Dalam Kota → Ambil di toko | ganti produk | total Rp 204.000 → Rp 603.000 (paperbag tetap) |

Tombol Ubah pesanan ada di kartu Produk dipesan, lebar penuh, tinggi 44 px, terlihat tanpa menggulir: [390](tombol-390x844.jpg) (atas tombol 396 px dari 844), [iPad 834](tombol-834x1194.jpg), [1440](tombol-1440x900.jpg) (kolom kanan). Tidak ada gulir ke samping di halaman Ubah pesanan pada 390, 834, 1440.

## Celah yang diperbaiki

| Celah | Before | After |
| --- | --- | --- |
| Member Gold (pesanan buatan staf, belum bayar, ongkir ketikan Rp 15.000) dinaikkan 1 → 3 botol (Rp 447.000, di atas minimal Rp 300.000): ongkir tetap ditagih kecuali staf mengetik ulang ongkir | [390](before-hasil-member-390x844.jpg) · [1440](before-hasil-member-1440x900.jpg) total Rp 462.000 | [390](after-hasil-member-390x844.jpg) · [1440](after-hasil-member-1440x900.jpg) "Gratis ongkir (ditanggung toko)", total Rp 447.000 |
| Produk berubah, ongkir kurir lama tetap tanpa tanda (J&T menimbang paket) | [390](before-ubah-produk-berubah-ongkir-390x844.jpg) · [1440](before-ubah-produk-berubah-ongkir-1440x900.jpg) | [390](after-ubah-produk-berubah-ongkir-390x844.jpg) · [1440](after-ubah-produk-berubah-ongkir-1440x900.jpg) "Produk berubah. Hitung ongkir lagi." |
| Keep yang stoknya sudah dipisahkan, produk berubah: tetap "Stok sudah dipisahkan", sehingga App langsung memotong stok produk baru | [390](before-ubah-keep-390x844.jpg) · [1440](before-ubah-keep-1440x900.jpg) | [390](after-ubah-keep-390x844.jpg) · [1440](after-ubah-keep-1440x900.jpg) "Produk berubah: stok keep perlu dipisahkan ulang."; sesudah disimpan [390](after-hasil-keep-390x844.jpg) · [1440](after-hasil-keep-1440x900.jpg) tombol "Stok sudah saya pisahkan" lagi |

Dampak ke App (dibaca dari repo App, tidak diubah): stok pesanan online App memotong pesanan Website saat dikemas, diserahkan, selesai, atau keep dengan `keep.stock_set_aside.confirmed` (`online-order-stock.rules.ts` `websiteOutNow`), dan menyelaraskan ke isi pesanan terbaru tiap revisi (webhook `order.changed` → `fetchOrderDetail`). Packing yang di-reset Ubah pesanan mengembalikan stok dan membalik buku penjualan online, lalu dipotong lagi saat dikemas ulang. Keep tidak di-reset sebelumnya, jadi App memindah potongan ke produk baru sebelum barangnya disisihkan; sekarang potongan kembali dulu.

## Tes

- `OrderChangeTest::test_other_products_on_a_keep_are_set_aside_again_and_the_app_reads_it` (baru), `StaffOrderMemberOngkirTest::test_ubah_pesanan_follows_the_changed_products` (diubah: produk saja yang berubah kini menggratiskan ongkir ketikan; turun lagi di bawah minimal tetap gratis; pesanan yang sudah dibayar tetap ditagih). Keduanya gagal tanpa perubahan kode.

## Tidak diperiksa

- Biteship sungguhan dan App sungguhan (keduanya tidak dihubungi). Production tidak disentuh.
