# Perbaikan dari cek Website 2026-12-24 (cloud, 2026-12-24)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), 390x844 dengan emulasi sentuh dan 1440x900. Website dan Qammaris App sama-sama jalan lokal dengan data rekaan (member, nomor, dan pesanan buatan; foto botol buatan; kurir dijawab Biteship tiruan). "Before" = `main` f922a3e dengan database dan sesi yang sama.

| Bagian | 390 | 1440 |
| --- | --- | --- |
| Buat pesanan staf, jumlah di atas stok (STOCK-03) | [before](stok-pesanan-staf-390-before.jpg) / [after](stok-pesanan-staf-390-after.jpg) | [before](stok-pesanan-staf-1440-before.jpg) / [after](stok-pesanan-staf-1440-after.jpg) |
| Checkout, nomor member Gold (PAPERBAG-01) | [before](paperbag-gratis-checkout-390-before.jpg) / [after](paperbag-gratis-checkout-390-after.jpg) | [before](paperbag-gratis-checkout-1440-before.jpg) / [after](paperbag-gratis-checkout-1440-after.jpg) |
| Halaman pesanan customer dengan poin (ORD-37) | [before](pesanan-potongan-390-before.jpg) / [after](pesanan-potongan-390-after.jpg) | [before](pesanan-potongan-1440-before.jpg) / [after](pesanan-potongan-1440-after.jpg) |
| Halaman pesanan customer yang batal (ORD-37) | [before](pesanan-batal-390-before.jpg) / [after](pesanan-batal-390-after.jpg) | [before](pesanan-batal-1440-before.jpg) / [after](pesanan-batal-1440-after.jpg) |
| Pesanan Saya (ORD-37) | [before](pesanan-saya-390-before.jpg) / [after](pesanan-saya-390-after.jpg) | [before](pesanan-saya-1440-before.jpg) / [after](pesanan-saya-1440-after.jpg) |
| Produk yang botol terakhirnya sudah dipesan (STOCK-04) | [before](botol-terakhir-390-before.jpg) / [after](botol-terakhir-390-after.jpg) | [after](botol-terakhir-1440-after.jpg) |
| Checkout sesudah keranjang dibetulkan | [after](isian-kembali-390-after.jpg) (dulu kosong lagi) | |
| Dialog lokasi | [before](dialog-lokasi-390-before.jpg) / [after](dialog-lokasi-390-after.jpg) | [before](dialog-lokasi-1440-before.jpg) / [after](dialog-lokasi-1440-after.jpg) |
| Pilihan J&T | [before](ongkir-jnt-390-before.jpg) / [after](ongkir-jnt-390-after.jpg) | [before](ongkir-jnt-1440-before.jpg) / [after](ongkir-jnt-1440-after.jpg) |
| Packing dengan paperbag | [before](packing-paperbag-390-before.jpg) / [after](packing-paperbag-390-after.jpg) | [before](packing-paperbag-1440-before.jpg) / [after](packing-paperbag-1440-after.jpg) |
| Tandai lunas, nomor diganti sesudah poin dipakai | [before](tandai-lunas-nomor-390-before.jpg) / [after](tandai-lunas-nomor-390-after.jpg) | [before](tandai-lunas-nomor-1440-before.jpg) / [after](tandai-lunas-nomor-1440-after.jpg) |
| Pesanan batal di halaman staf | [before](pesanan-batal-staf-390-before.jpg) / [after](pesanan-batal-staf-390-after.jpg) | [before](pesanan-batal-staf-1440-before.jpg) / [after](pesanan-batal-staf-1440-after.jpg) |

Alur yang dijalankan sampai selesai: pesanan staf 9 pcs dengan catatan stok tetap tersimpan; checkout member Gold dengan dan tanpa minimal belanja, lalu bayar; Tandai Lunas dengan nomor yang sudah diganti; packing dengan paperbag (tombol baru aktif sesudah semua dicentang, server hanya menerima barang); stok habis di tengah checkout lalu keranjang dibetulkan; "Kabari saya" untuk botol yang sudah dipesan, tercatat di Daftar Tunggu App dengan catatan untuk staf.

Belum dicek: HP asli, produksi, dan peta (ubin peta tidak bisa diunduh dari lingkungan ini, jadi petanya kosong).
