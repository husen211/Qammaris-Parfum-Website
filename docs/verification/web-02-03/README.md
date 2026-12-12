# WEB-02 / WEB-03: batal dengan dikembalikan 0, keputusan refund hanya untuk pesanan batal atau selesai

Audit pra-rilis 2026-12-12. Issue #241, branch `claude/refund-batal-nol`.

Diambil 2026-12-12 di salinan sqlite lokal (port 8112), Chrome headless, skala 2x, dengan pesanan sintetis (Ambil di toko, Lunas Rp1.598.000) dan akun admin sintetis; keduanya dihapus sesudahnya. Integrasi keluar (webhook App, Biteship) dimatikan di `.env` worktree.

## WEB-02: batal setelah dibayar, "Dikembalikan ke customer" 0

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum: 0 ditolak ("Nominal harus rupiah bulat…") | ![](before-batal-nol-ditolak-390x844.jpg) | ![](before-batal-nol-ditolak-1440x900.jpg) |
| Sesudah: pesanan dibatalkan | ![](after-batal-nol-diterima-390x844.jpg) | ![](after-batal-nol-diterima-1440x900.jpg) |

Sesudah batal dengan 0: Harus kembali Rp 0, status "Tidak ada refund", tanpa entri refund di ledger. Lunas tetap untuk pesanan yang lunas penuh; batal 0 dengan DP sebagian membuat status Belum bayar.

## WEB-03: panel Keuangan

| | 390 | 1440 |
| --- | --- | --- |
| Pesanan aktif, sebelum (form Keputusan refund) | ![](before-keuangan-aktif-390x844.jpg) | ![](before-keuangan-aktif-1440x900.jpg) |
| Pesanan aktif, sesudah (satu baris, tanpa form) | ![](after-keuangan-aktif-390x844.jpg) | ![](after-keuangan-aktif-1440x900.jpg) |
| Pesanan batal, sebelum | ![](before-keuangan-batal-390x844.jpg) | ![](before-keuangan-batal-1440x900.jpg) |
| Pesanan batal 0, sesudah QC (catatan pembayaran dan Batalkan entri tampil, Koreksi nominal refund tetap ada) | ![](after-keuangan-batal-390x844.jpg) | ![](after-keuangan-batal-1440x900.jpg) |

## QC putaran 1

| | 390 | 1440 |
| --- | --- | --- |
| Pesanan batal dengan refund Rp100.000 tercatat: ledger + Batalkan entri di Keuangan | ![](after-keuangan-batal-refund-390x844.jpg) | ![](after-keuangan-batal-refund-1440x900.jpg) |
| Pesanan selesai: ledger + form keputusan refund | ![](after-keuangan-selesai-390x844.jpg) | ![](after-keuangan-selesai-1440x900.jpg) |
| Pesanan berjalan dengan keputusan lama (sebelum WEB-03): hanya Hapus keputusan refund | ![](after-keuangan-aktif-hapus-keputusan-390x844.jpg) | ![](after-keuangan-aktif-hapus-keputusan-1440x900.jpg) |

## Tes

`tests/Feature/OrderRefundGuardTest.php` (14 tes), plus penyesuaian di `AdminOrderV2PagesTest`, `OnlineOrderKeepAdjustmentChangeTest`, `OnlineOrderMoneyTest`, `OrderPaymentGateTest`, `OrderPolishTest`.

## QC putaran 2

Pesanan diserahkan yang macet (kendala dibuka, diserahkan, keputusan refund Rp20.000, refund dicatat, kendala ditutup): catatan pembayaran dan Batalkan entri kini tampil di Keuangan, jadi refund bisa dibatalkan lalu keputusan dihapus dan pesanan Selesai. Kolom Alasan form Hapus kini lebar penuh di 390 (screenshot "keputusan lama" di atas diambil sebelum perbaikan ini).

| | 390 | 1440 |
| --- | --- | --- |
| Pesanan diserahkan macet, panel Keuangan | ![](after-keuangan-diserahkan-macet-390x844.jpg) | ![](after-keuangan-diserahkan-macet-1440x900.jpg) |

## QC putaran 3

Entri pembayaran hanya bisa dibatalkan selama barang belum diserahkan dan driver Biteship belum dipesan (atau pesanan batal); sesudahnya hanya entri refund. Pada screenshot "Pesanan diserahkan macet" di atas, tautan "Batalkan entri ini…" di bawah Pembayaran kini tidak tampil lagi; di bawah Refund tetap ada. Dicek lewat tes (`test_payment_entries_stay_once_handed_over_or_a_driver_is_booked`).
