# ORD-ADJ-LOCK: tagihan tidak bisa naik sesudah barang diserahkan (#250)

Satu aturan: sesudah barang diserahkan atau kurir Biteship dipesan (`OnlineOrder::chargesLocked()`), tagihan tidak boleh naik. Server menolak setiap perubahan V2 yang menaikkan total ("Barang sudah diserahkan atau kurir Biteship sudah dipesan, jadi tagihan tidak bisa naik lagi."). Tampilan tidak menawarkan kontrol yang menaikkan tagihan dan menulis alasannya.

Pesanan pickup Lunas, kendala terbuka, sudah dipacking dan diserahkan (`active / handed_over / paid`), dengan satu pengajuan Tambahan lama Rp25.000 dan satu permintaan customer "Pakai paperbag" yang menunggu. Data dan akun sintetis di salinan sqlite lokal, dihapus sesudahnya. Chrome headless, skala 2x, akun Super Admin.

## Penyesuaian harga (Tambahan)

Sebelum: pilihan Tambahan ditawarkan; menerapkannya membuat pesanan Belum bayar tanpa langkah Pembayaran.
Sesudah: pilihan hanya Potongan dan Poin member, dengan satu baris alasan.

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum | ![](before-penyesuaian-diserahkan-390x844.jpg) | ![](before-penyesuaian-diserahkan-1440x900.jpg) |
| Sesudah | ![](after-penyesuaian-diserahkan-390x844.jpg) | ![](after-penyesuaian-diserahkan-1440x900.jpg) |

## Pengajuan Tambahan lama yang menunggu

Sebelum: "Setujui" tampil tetapi hanya menghasilkan galat. Sesudah: tinggal Tolak, dengan alasan.

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum | ![](before-harga-menunggu-diserahkan-390x844.jpg) | ![](before-harga-menunggu-diserahkan-1440x900.jpg) |
| Sesudah | ![](after-harga-menunggu-diserahkan-390x844.jpg) | ![](after-harga-menunggu-diserahkan-1440x900.jpg) |

## Permintaan customer "Pakai paperbag"

Sebelum: "Terapkan" tampil (saat kurir Biteship dipesan, menerapkannya menaikkan tagihan). Sesudah: tinggal Tolak, dengan alasan. Permintaan yang tidak menaikkan total tetap bisa diterapkan.

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum | ![](before-perubahan-diserahkan-390x844.jpg) | ![](before-perubahan-diserahkan-1440x900.jpg) |
| Sesudah | ![](after-perubahan-diserahkan-390x844.jpg) | ![](after-perubahan-diserahkan-1440x900.jpg) |

## Data penerima: Paperbag

Sebelum: Super Admin bisa memilih "Pakai paperbag" sesudah serah terima (total naik Rp4.000, status Lunas basi). Sesudah: pilihan itu nonaktif, dengan alasan; "Tanpa paperbag" tetap bisa.

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum | ![](before-paperbag-diserahkan-390x844.jpg) | ![](before-paperbag-diserahkan-1440x900.jpg) |
| Sesudah | ![](after-paperbag-diserahkan-390x844.jpg) | ![](after-paperbag-diserahkan-1440x900.jpg) |

## QC putaran 2: satu bunyi, sekali per bagian

Semua kunci memakai satu kalimat (`OnlineOrder::CHARGES_LOCKED`) dan tampil sekali per bagian: di Permintaan perubahan di bawah judul, di Penyesuaian harga di bawah form, di Data penerima di bawah Paperbag. Tombol yang terkunci (Terapkan, Setujui) hilang tanpa mengulang kalimat. Screenshot di atas yang menampilkan kalimat per item atau "Tambahan tidak bisa lagi" diambil sebelum perapian ini. Kunci paperbag di tampilan kini hanya untuk pesanan V2.

| | 390 | 1440 |
| --- | --- | --- |
| Sesudah perapian | ![](after-teks-kunci-diserahkan-390x844.jpg) | ![](after-teks-kunci-diserahkan-1440x900.jpg) |

Ongkir: form ongkir memang tidak tampil sesudah serah terima; kenaikan lewat request langsung kini ditolak server (tes).

Tes: `tests/Feature/OrderSurchargeLockTest.php` (11 tes; 8 gagal di kode `main`, sisanya memastikan yang tetap boleh dan kunci paperbag hanya V2): Tambahan diserahkan dan kurir dipesan, Tambahan saat disiapkan tetap boleh, pengajuan lama, paperbag Super Admin sesudah serah terima, paperbag dihitung di perubahan yang sama, ongkir naik, permintaan paperbag saat kurir dipesan (permintaan catatan tetap bisa), barang rusak semua (Potongan penuh → Sudah dikembalikan → tutup kendala → Selesai), dan pesanan yang belum pernah dibayar tetap Belum bayar walau total 0.
