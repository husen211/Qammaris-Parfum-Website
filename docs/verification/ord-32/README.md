# ORD-32: pilih cara bayar sebelum pesanan dibuat (lokal, 2026-12-07)

Lokal, laptop, Chrome headless lewat DevTools protocol (skrip sementara di scratchpad, tidak di repo). Server PHP bawaan memakai **salinan sementara** database lokal; pesanan uji hanya ada di salinan itu, lalu salinan dihapus. Sebelum menjalankan checkout, server dicek memakai salinan (produk uji hanya bisa masuk keranjang di salinan). Database lokal asli tetap 18 pesanan, id terakhir 39, dan produk 900027 tidak berubah. Biteship memakai key uji (sandbox). Gambar QRIS adalah contoh lokal ("CONTOH QRIS"), disalin sementara ke disk publik worktree lalu dihapus.

## Before

- Checkout satu langkah (ORD-30): [390](../ord-30/after-390-checkout-top.jpg), [1440](../ord-30/after-1440-checkout.jpg). Pesanan dibuat dengan "Lanjut ke pembayaran", cara bayar dipilih sesudahnya.
- Halaman pesanan tanpa pilihan cara bayar (tetap begini untuk pesanan lama): [390](before-390-pesanan-pilih-cara-bayar.jpg).

## After

- Langkah 1, [390](after-390-langkah-1.jpg) / [1440](after-1440-langkah-1.jpg): J&T ke Panakkukang dipilih, tombol "Pilih pembayaran".
- Langkah 2, [390](after-390-langkah-2.jpg) / [1440](after-1440-langkah-2.jpg): penanda "2 Pembayaran", ringkasan penerima, alamat, J&T · Rp 16.500, "Ubah", Transfer BRI (logo BRI) dan QRIS tanpa pilihan awal, tombol "Bayar". Fokus pindah ke judul "Pembayaran".
- Back browser dari langkah 2 → langkah 1 (fokus ke "Alamat pengiriman"), lalu ke langkah 2 lagi. Jumlah pesanan di salinan sama sebelum dan sesudah (29 → 29): langkah 1 tidak membuat pesanan.
- "Bayar" tanpa pilihan, [390](after-390-langkah-2-error.jpg) / [1440](after-1440-langkah-2-error.jpg): "Pilih metode pembayaran." di bawah grup, fokus ke pilihan pertama, tidak ada pesanan.
- Dipilih, [QRIS 390](after-390-pilih-qris.jpg) / [Transfer 1440](after-1440-pilih-transfer.jpg).
- Halaman pesanan QRIS, [390](after-390-pesanan-qris.jpg) (gambar QRIS langsung, lebar 320 px, "Simpan gambar QRIS") / [1440](after-1440-pesanan-qris.jpg).
- Halaman pesanan Transfer, [1440](after-1440-pesanan-transfer.jpg) (bank, nomor, nama, salin) / [390](after-390-pesanan-transfer.jpg).
- "Ganti metode pembayaran", [390](after-390-ganti-metode.jpg) / [1440](after-1440-ganti-metode.jpg): satu tombol untuk cara lain; setelah ditekan halaman kembali dengan "Cara bayar diganti ke Transfer BRI." (390) / "… ke QRIS." (1440), tanpa membuka WhatsApp.

## Review 2026-12-07

Salinan baru (18 pesanan sebelum, 20 sesudah: dua pesanan dari "Bayar", tidak ada dari langkah lain).

- Logo QRIS resmi (ASPI, tidak diubah; file putih di kotak hitam setinggi logo BRI) di langkah 2, [390](review-390-langkah-2-logo-qris.jpg) / [1440](review-1440-langkah-2-logo-qris.jpg), dan di halaman pesanan QRIS bersama gambar QRIS, [390](review-390-pesanan-qris.jpg). Transfer: [1440](review-1440-pesanan-transfer.jpg).
- Kurir hilang saat di langkah 2 lalu "Bayar", [390](review-390-bayar-tanpa-kurir.jpg) / [1440](review-1440-bayar-tanpa-kurir.jpg): langkah 1 terbuka dulu, "Pilih salah satu pengiriman di bawah." dan fokus ke pilihan kurir.
- Ketuk dua kali "Pilih pembayaran": berhenti di langkah 2, tanpa pesan error dan tanpa pesanan.
- Forward ke langkah 2 dengan nama dikosongkan: tetap di langkah 1. Back/Forward lewat tautan "Lewati ke konten utama": tetap di langkah 2.
- Tanpa tanda siap dari skrip langkah (dihapus manual): form terkirim, server membuka langkah 2 dengan "Pilih metode pembayaran.", tidak ada pesanan.
- Ganti metode dengan nilai tidak sah, [390](review-390-ganti-ditolak.jpg) / [1440](review-1440-ganti-ditolak.jpg): "Pilih cara bayar yang tersedia." tepat di bawah cara bayar yang dipilih.

## Belum terlihat

- Ganti metode ditolak setelah lunas atau pada pesanan batal, token pesanan lain, QRIS dihapus admin, dan jalur "Pesan & minta cek stok": diuji di tes PHP, tidak difoto.
- HP sungguhan belum.
