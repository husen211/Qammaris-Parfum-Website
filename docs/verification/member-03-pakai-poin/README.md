# Pakai poin sendiri di checkout (MEMBER-03 langkah 2, 2026-12-25)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), 390x844 dengan emulasi sentuh dan 1440x900. Website dan Qammaris App jalan lokal dan saling tersambung, dengan data rekaan (member, nomor, poin, voucher, dan pesanan buatan; foto botol buatan; kurir dijawab Biteship tiruan). Pesan WhatsApp-nya tiruan: App menerima webhook dengan nomor pengirim yang ditentukan percobaannya. "Before" = `main` 59ef6c7 (sesudah langkah 1).

| Bagian | 390 | 1440 |
| --- | --- | --- |
| Checkout, langkah Pembayaran, nomor belum terbukti | [before](checkout-390-before.jpg) / [after](checkout-390-after.jpg) | [before](checkout-1440-before.jpg) / [after](checkout-1440-after.jpg) |
| Checkout, sesudah kode terkirim | [after](checkout-member-390-after.jpg) | [after](checkout-member-1440-after.jpg) |
| Checkout, total Rp0 | [after](checkout-rp0-390-after.jpg) | [after](checkout-rp0-1440-after.jpg) |
| Halaman pesanan, poin dan voucher terpotong | [after](pesanan-390-after.jpg) | [after](pesanan-1440-after.jpg) |
| Halaman pesanan, lunas dengan poin & voucher | [after](pesanan-rp0-390-after.jpg) | [after](pesanan-rp0-1440-after.jpg) |
| Halaman pesanan, App belum menjawab | [after](pesanan-menunggu-390-after.jpg) | [after](pesanan-menunggu-1440-after.jpg) |
| Halaman pesanan admin, App belum menjawab | [after](admin-menunggu-390-after.jpg) | [after](admin-menunggu-1440-after.jpg) |

Kenapa begini: kartunya berdiri di antara ringkasan pengiriman dan cara bayar, karena potongannya menentukan berapa yang dibayar. Sebelum nomornya terbukti kartu hanya berisi judul dan satu tombol; nama, saldo, dan voucher baru muncul sesudahnya, jadi nomor orang lain tidak membocorkan apa pun. Poin langsung tercentang karena customer sendiri yang meminta, voucher tidak karena bisa disimpan untuk belanja lain. Kalau totalnya Rp0, pilihan cara bayar hilang dan pesanannya langsung dikirim ke WhatsApp toko.

Alur yang dijalankan sampai selesai (Website, App, dan admin), tanpa error di konsol:

- 390 dan 1440: member dengan 320 poin dan dua voucher, J&T. Totalnya sama di ringkasan, bilah HP, halaman pesanan, admin, dan App (Rp917.000 menjadi Rp707.000), sampai dibayar, dikemas, dan dikirim; poin terpotong satu kali, lalu 76 poin dan 3 stamp dari yang dibayar.
- 390 dan 1440: penerima orang lain (poin, tier, dan chat ke pemesan; resi ke penerima), nomor pemesan yang diketik beda dari nomor pengirim, dan GoSend yang gratis karena tier nomor yang terbukti.
- 390 dan 1440: pesanan Rp0 tanpa cara bayar, dikonfirmasi admin tanpa mencatat pembayaran, terbaca lunas di App, dan tidak batal otomatis sesudah 48 jam.
- App tidak menjawab, menjawab tapi jawabannya hilang, dan mati sama sekali, saat pesanan dibuat dan saat memilih **Lanjut tanpa poin**: satu pesanan saja, poin terpotong paling banyak satu kali, dan kembali bila dilepas.
- Voucher terpakai di tempat lain, saldo turun, dan saldo berubah persis saat pesanan disimpan; bukan member; nomor yang disembunyikan WhatsApp lalu dikirim dari nomor lain; kode habis waktu; dua tab; dobel klik.
- Halaman yang dibuang HP saat WhatsApp terbuka: isian terakhir kembali, juga yang baru diketik sesudah tombol WhatsApp ditekan, dan juga bila isian yang lebih lama baru sampai belakangan atau sampai bersamaan (144 pasang kiriman bersamaan, tidak ada yang tertukar).
- Kartu yang tiba-tiba memanjang di bawah jari: ketukan itu tidak mencentang apa pun, ketukan berikutnya langsung kena.
- **Ganti nomor**, juga waktu permintaannya hilang di jalan: pesanan ikut nomor yang diketik, dan nomor yang tadi terbukti tidak kembali sesudah koneksinya pulih, **Coba lagi**, atau halamannya dimuat ulang. Nomor yang sesudah itu dibuktikan di tab lain tetap dipakai, dan pesanan dari tab itu jadi.
- Bukti habis persis saat **Bayar** ditekan: tidak ada pesanan, alasannya di kartu, nomornya bisa diganti.
- Saklar App mati dari awal, dimatikan selagi kartunya terbuka, dan pertanyaan pertama ke App gagal: kartunya tidak tampil atau menghilang, checkout jalan terus.
- Batal oleh staf sebelum dan sesudah dibayar, batal otomatis 48 jam, dan batal selagi App belum menjawab: poin dan voucher kembali.
- Pesan biasa ke nomor toko tidak menyimpan apa pun di App; hanya baris kodenya yang tercatat.

Produksi, 2026-12-25: tes kirim kode dari HP Owner lewat Fonnte berhasil (nomor pengirim benar, 28 detik sejak Tes ditekan), saklar "Pakai poin di Website" nyala, dan checkout menampilkan **Pakai poin** dengan link WhatsApp berisi kode. Belum dicek di produksi: poin seorang member tampil dan terpakai sampai pesanannya jadi.
