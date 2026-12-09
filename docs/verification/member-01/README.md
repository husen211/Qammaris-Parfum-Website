# MEMBER-01 langkah 1: gratis ongkir member di checkout (lokal, 2026-12-09)

Lokal, laptop, Chromium lewat Playwright (skrip sementara di scratchpad, tidak di repo). Server PHP bawaan di port 8012 dengan `ORDERS_MEMBER_BENEFITS=true` dan alamat App sintetis; jawaban App untuk dua nomor sintetis ditaruh di cache lebih dulu, jadi App tidak pernah dihubungi. Biteship memakai key uji (sandbox). Produk, brand dan empat pesanan sintetis dibuat untuk cek ini lalu dihapus; database lokal kembali 18 pesanan, id terakhir 39.

Alur per viewport (390×844 dan 1440×900): keranjang Rp 425.000 → checkout → daerah Lere, Palu Barat → titik antar manual → nomor bukan member → ganti ke nomor member Gold → pilih GoSend → langkah 2 → pesan.

## Before

Nomor bukan member (sama dengan tampilan sebelum fitur ini): [390](before-pilih-pengiriman-390.png) / [1440](before-pilih-pengiriman-1440.png). GrabExpress Rp 11.000, GoSend Rp 15.000.

## After

1. Nomor diganti ke member Gold: [390](after-pilih-pengiriman-390.png) / [1440](after-pilih-pengiriman-1440.png). Kurir instan dihitung ulang satu kali; harga dicoret, "Gratis", "Benefit Gold". J&T tetap potongan biasa.
2. Langkah 2: [390](after-checkout-langkah2-390.png) / [1440](after-checkout-langkah2-1440.png). "GoSend · Gratis"; ringkasan Ongkir Rp 15.000 dicoret, "Gratis", "Benefit Gold"; total Rp 429.000 (produk + paperbag).
3. Halaman pesanan: [390](after-halaman-pesanan-390.png) / [1440](after-halaman-pesanan-1440.png). Baris "Ongkir GoSend · Benefit Gold · Gratis".
4. Halaman staf untuk pesanan itu (dibaca dari HTML, tanpa screenshot): "Ongkir Gratis (Benefit Gold)" dan "kurir Rp 15.000 · potongan Rp 15.000 · ditagih Rp 0 · gratis ongkir Benefit Gold".

Tidak ada geser horizontal dan tidak ada error konsol di kedua viewport.

## Sesudah review independen (2026-12-09)

Dua temuan sedang diperbaiki dan dicek lagi di Chromium (390 dan 1440) pada salinan sementara database lokal, yang lalu dihapus:

- Titik antar harus di Kota Palu juga, bukan hanya kelurahan yang dipilih (`CheckoutMemberBenefitTest`). Di browser, titik di Palu Barat dibaca OpenStreetMap sebagai "Ulujadi" (tetap Kota Palu) dan gratis ongkirnya tetap jalan sampai pesanan tersimpan.
- Pengiriman ditolak server (metode pembayaran tidak sah), halaman kembali: GoSend tetap terpilih dan "Gratis", hanya J&T yang dihitung ulang (1 permintaan harga, tidak ada permintaan kurir instan). Pesanan lalu tersimpan dengan pilihan itu.

## Catatan UX

Tidak ada kalimat penjelas baru. Benefit hanya tampil sebagai harga dicoret, "Gratis" dan nama benefit, memakai tempat catatan potongan yang sudah ada. Bukan member, di bawah minimum, luar Kota Palu, atau App tidak menjawab: tampilan sama seperti sebelumnya.

## Langkah 3: staf melihat tier

Lokal, Chromium lewat Playwright, pada **salinan sementara** database lokal (akun staf, pelanggan dan pesanan sintetis hanya ada di salinan; salinan dihapus sesudahnya). Dua server: saklar mati (before) dan saklar nyala dengan jawaban App "Gold" di cache (after). Database lokal asli tetap 18 pesanan.

- Halaman Pelanggan. Before: [390](staf-before-pelanggan-390.png) / [1440](staf-before-pelanggan-1440.png). After: [390](staf-after-pelanggan-390.png) / [1440](staf-after-pelanggan-1440.png). "Member Gold" di belakang jumlah pesanan.
- Halaman pesanan, baris "Data penerima". Before: [390](staf-before-pesanan-390.png) / [1440](staf-before-pesanan-1440.png). After: [390](staf-after-pesanan-390.png) / [1440](staf-after-pesanan-1440.png). "Member Gold" di samping judul, jadi tidak terpotong di HP.

Tidak ada geser horizontal dan tidak ada error konsol. Hanya dua kata yang bertambah di layar.

## Langkah 4: gratis ongkir pesanan buatan staf

Lokal, Chromium lewat Playwright, pada **salinan sementara** database lokal (akun staf dan tiga pesanan sintetis hanya ada di salinan; salinan dihapus sesudahnya, database lokal tetap 18 pesanan). Dua server: saklar mati (before) dan saklar nyala dengan jawaban App sintetis "Gold, minimal Rp300.000" (after). Harga kurir dari Biteship (mode uji).

- Halaman pesanan staf, sesudah "Hitung ongkir otomatis". Before: [390](staf-ongkir-before-pilih-390.png) / [1440](staf-ongkir-before-pilih-1440.png). After: [390](staf-ongkir-after-pilih-390.png) / [1440](staf-ongkir-after-pilih-1440.png). Harga kurir dicoret, "Gratis · Benefit Gold". J&T luar kota sama (dicek teksnya di 1440).
- Sesudah "Pakai": [390](staf-ongkir-after-dipakai-390.png) / [1440](staf-ongkir-after-dipakai-1440.png). Ringkasan "Ongkir Gratis · Benefit Gold"; total pesanan tanpa ongkir.
- Ubah pesanan, sesudah "Hitung ongkir otomatis". Before: [390](staf-ongkir-before-ubah-390.png) / [1440](staf-ongkir-before-ubah-1440.png). After: [390](staf-ongkir-after-ubah-390.png) / [1440](staf-ongkir-after-ubah-1440.png).
- Ongkir diketik staf (Rp20.000, ditambahkan ke pembayaran customer): [390](staf-ongkir-after-diketik-390.png) / [1440](staf-ongkir-after-diketik-1440.png). Tersimpan sebagai "Gratis ongkir (ditanggung toko)".

Tidak ada geser horizontal dan tidak ada error konsol. Link pesanan memakai komponen pilihan kurir yang sama dengan checkout (dicek di langkah 1); harga gratisnya dicek lewat tes otomatis, tidak lewat browser.

### Sesudah review independen (2026-12-09)

Perbaikan review (nomor yang diketik customer di link tidak ikut gratis otomatis, pesan penolakan di link, pesanan yang sudah dibayar, Ubah pesanan dengan ongkir yang tidak diubah) hanya mengubah logika server dan satu kalimat error; tampilan di atas tidak berubah. Dicek lewat `StaffOrderMemberOngkirTest` (5 tes, 67 pemeriksaan) dan tes penuh.

## Langkah 2: nomor member di Order API (r4.7)

Tidak ada layar yang berubah, jadi tidak ada screenshot. Dicek lewat tes otomatis (`OrderApiMemberPhoneTest`, `OrderApiContractTest`, `OrderCustomerDirectoryTest`) dan migration dijalankan pada salinan sementara database lokal.
