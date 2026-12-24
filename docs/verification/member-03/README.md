# Pemesan dan Penerima dipisah (MEMBER-03 langkah 1, 2026-12-24)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), 390x844 dengan emulasi sentuh dan 1440x900. Website dan Qammaris App jalan lokal dengan data rekaan (member, nomor, dan pesanan buatan; foto botol buatan; kurir dijawab Biteship tiruan). "Before" = `main` 6cc0688.

Contohnya satu pesanan hadiah: Sinta yang menerima, customer 0812-3450-0004 yang memesan.

| Bagian | 390 | 1440 |
| --- | --- | --- |
| Checkout, langkah Pengiriman | [before](checkout-penerima-390-before.jpg) / [after](checkout-penerima-390-after.jpg) | [before](checkout-penerima-1440-before.jpg) / [after](checkout-penerima-1440-after.jpg) |
| Checkout, ringkasan di langkah Pembayaran | [before](checkout-ringkasan-390-before.jpg) / [after](checkout-ringkasan-390-after.jpg) | [before](checkout-ringkasan-1440-before.jpg) / [after](checkout-ringkasan-1440-after.jpg) |
| Halaman pesanan customer | [before](pesanan-customer-390-before.jpg) / [after](pesanan-customer-390-after.jpg) | [before](pesanan-customer-1440-before.jpg) / [after](pesanan-customer-1440-after.jpg) |
| Daftar Pesanan Online | [before](daftar-pesanan-390-before.jpg) / [after](daftar-pesanan-390-after.jpg) | [before](daftar-pesanan-1440-before.jpg) / [after](daftar-pesanan-1440-after.jpg) |
| Halaman pesanan admin, bagian Pemesan | [before](halaman-pesanan-390-before.jpg) / [after](halaman-pesanan-390-after.jpg) | [before](halaman-pesanan-1440-before.jpg) / [after](halaman-pesanan-1440-after.jpg) |
| Kotak poin sesudah staf menekan "Ya" | [after](nomor-cocok-390-after.jpg) (dulu tidak ada di pesanan website) | |

Kenapa begini: formulirnya tetap satu dan tetap data penerima, karena kebanyakan orang memesan untuk diri sendiri. Centang "Kirim ke orang lain" baru membuka satu kolom, dan tulisan bantuan nomor ikut berganti supaya tidak dikira nomor WhatsApp pemesan. Di admin, Pemesan berdiri sebelum Data penerima karena tombol chat ada di situ; judul dan daftar hanya menyebut Pemesan kalau orangnya memang lain.

Alur yang dijalankan sampai selesai, tanpa error di konsol:

- 390 dan 1440: pesanan hadiah dan pesanan untuk diri sendiri lewat checkout; "Bukan" (kolom nomor kosong dan siap diketik); nomor yang ditolak (pesannya terlihat tanpa menggeser); Data penerima diganti staf, dengan nama yang sama dan nomor beda dua angka (tetap satu orang) lalu dengan orang lain (pemesannya tetap tercatat dan tombol chat tetap ke pemesan).
- 390 dan 1440, link pesanan member Diamond buatan staf (semua kurir gratis): penerima lain tetap gratis; nama member sendiri dengan nomor baru, diisi berurutan tanpa jeda, langsung menampilkan ongkir biasa dan GoSend yang sudah dipilih tetap terpilih; nomor lama diketik lagi, gratis lagi; formulir yang terkirim sebelum harganya berganti ditolak dengan "Gratis ongkir hanya untuk nomor HP member di pesanan ini. Pilih kurir lagi." (atau "Nomor HP ini dapat gratis ongkir. Pilih kurir lagi." untuk kebalikannya), tujuan dan titik antar tetap terisi, dan berhasil dikirim setelah kurir dipilih.
- 390 dan 1440, ongkir dibuat menjawab satu detik: Kirim yang diketuk langsung dari kolom nama atau nomor terkirim di ketukan pertama untuk pesanan bukan member (tanpa menghitung ongkir lagi) dan untuk penerima lain di pesanan member, juga saat penghitung ongkir sedang mati. Di checkout: J&T, lalu GoSend, lalu tujuan diganti ke Jakarta; J&T tidak terpilih sendiri.
- 390: hadiah dalam kota langsung membuka peta tanpa menanyakan lokasi HP; ringkasan tidak mengulang nomor yang sama; "Ya" lalu Simpan pemesan.

Belum dicek: HP asli, produksi, chat WhatsApp sungguhan, dan peta (ubin peta tidak bisa diunduh dari lingkungan ini, jadi petanya kosong).
