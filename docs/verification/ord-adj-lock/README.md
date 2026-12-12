# ORD-ADJ-LOCK: Tambahan tidak bisa sesudah barang diserahkan (#250)

Pesanan pickup Lunas, kendala terbuka, sudah dipacking dan diserahkan ke customer (`active / handed_over / paid`). Data dan akun sintetis di salinan sqlite lokal, dihapus sesudahnya. Chrome headless, skala 2x.

Sebelum: Opsi lanjutan → Penyesuaian harga menawarkan Tambahan; menerapkannya membuat pesanan Belum bayar tanpa langkah Pembayaran (macet).
Sesudah: pilihan hanya Potongan dan Poin member, dengan satu baris "Barang sudah diserahkan atau kurir Biteship sudah dipesan, jadi Tambahan tidak bisa lagi." Server menolak Tambahan dengan pesan yang sama (juga saat kurir Biteship dipesan dan saat menyetujui pengajuan lama).

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum | ![](before-penyesuaian-diserahkan-390x844.jpg) | ![](before-penyesuaian-diserahkan-1440x900.jpg) |
| Sesudah | ![](after-penyesuaian-diserahkan-390x844.jpg) | ![](after-penyesuaian-diserahkan-1440x900.jpg) |

Pilihan dalam dropdown dicek lewat teks halaman: sebelum "Potongan/Poin member/Tambahan", sesudah "Potongan/Poin member".

Tes: `tests/Feature/OrderSurchargeLockTest.php` (diserahkan, kurir Biteship dipesan, pesanan masih disiapkan tetap boleh, pengajuan lama tidak bisa disetujui sesudah serah terima).
