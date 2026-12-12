# WEB-02 / WEB-03: batal dengan dikembalikan 0, keputusan refund hanya untuk pesanan yang sudah selesai

Audit pra-rilis 2026-12-12. Issue #241, branch `claude/refund-batal-nol`.

Diambil 2026-12-12 di salinan sqlite lokal (port 8112), Chrome headless, skala 2x, dengan pesanan sintetis (Ambil di toko, Lunas Rp1.598.000) dan akun admin sintetis; keduanya dihapus sesudahnya. Integrasi keluar (webhook App, Biteship) dimatikan di `.env` worktree.

## WEB-02: batal setelah dibayar, "Dikembalikan ke customer" 0

| | 390 | 1440 |
| --- | --- | --- |
| Sebelum: 0 ditolak ("Nominal harus rupiah bulat…") | ![](before-batal-nol-ditolak-390x844.jpg) | ![](before-batal-nol-ditolak-1440x900.jpg) |
| Sesudah: pesanan dibatalkan | ![](after-batal-nol-diterima-390x844.jpg) | ![](after-batal-nol-diterima-1440x900.jpg) |

Sesudah batal dengan 0: Harus kembali Rp 0, status "Tidak ada refund", Lunas tetap, tanpa entri refund di ledger.

## WEB-03: panel Keuangan

| | 390 | 1440 |
| --- | --- | --- |
| Pesanan aktif, sebelum (form Keputusan refund) | ![](before-keuangan-aktif-390x844.jpg) | ![](before-keuangan-aktif-1440x900.jpg) |
| Pesanan aktif, sesudah (satu baris, tanpa form) | ![](after-keuangan-aktif-390x844.jpg) | ![](after-keuangan-aktif-1440x900.jpg) |
| Pesanan batal, sebelum | ![](before-keuangan-batal-390x844.jpg) | ![](before-keuangan-batal-1440x900.jpg) |
| Pesanan batal, sesudah (tidak berubah: Koreksi nominal refund tetap ada) | ![](after-keuangan-batal-390x844.jpg) | ![](after-keuangan-batal-1440x900.jpg) |

## Tes

`tests/Feature/OrderRefundGuardTest.php` (6 tes), plus penyesuaian di `AdminOrderV2PagesTest`, `OnlineOrderKeepAdjustmentChangeTest`, `OnlineOrderMoneyTest`, `OrderPaymentGateTest`, `OrderPolishTest`.
