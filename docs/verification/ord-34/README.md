# ORD-34: link pesanan lama tidak terbuka lagi lewat Pesanan Saya (lokal, 2026-12-12)

Temuan audit pra-rilis WEB-01. Lokal, laptop, panel browser aplikasi (viewport 390 dan 1440). Server PHP bawaan di port 8111 memakai **salinan** database lokal di worktree (migrasi ORD-34 dijalankan di salinan saja; rollback lalu migrate ulang juga dicoba). Webhook App dimatikan untuk server ini. Pesanan uji sintetis dan akun admin uji hanya di salinan, dihapus sesudahnya. Link dibuat ulang lewat operasi yang sama dengan tombol "Link customer" (`OnlineOrderDetails::regenerateCustomerLink`).

Tidak ada perubahan tata letak: halaman Pesanan Saya, keadaan kosong dan halaman "Link tidak berlaku" adalah tampilan yang sudah ada.

## Sebelum (main)

Sesudah link dibuat ulang, browser yang hanya pernah membuka link lama tetap melihat kartu pesanan di Pesanan Saya, dan kartu itu membuka link **baru** (nama, HP, alamat tampil). Bukti kode di temuan audit WEB-01; tidak difoto ulang.

## Sesudah

1. Browser membuka link lama, Pesanan Saya menampilkan pesanan (sama seperti sebelumnya): [390](390-1-link-lama-dibuka.jpg) / [1440](1440-1-link-lama-dibuka.jpg).
2. Staf membuat link customer baru, browser yang sama membuka Pesanan Saya: kosong, tidak ada kartu dan tidak ada link baru di halaman: [390](390-2-sesudah-link-baru.jpg) / [1440](1440-2-sesudah-link-baru.jpg).
3. Link lama dibuka lagi: 404 "Link tidak berlaku", dan Pesanan Saya tetap kosong: [390](390-3-link-lama-mati.jpg).

Pemegang link baru tetap melihat pesanan di Pesanan Saya miliknya: dibuktikan di tes `OrderPolishTest::test_pesanan_saya_drops_an_order_whose_link_was_made_again`.

Catatan: panel browser memperkecil gambar 1440 (800x500) dan 390 (488x1055), bukan skala 2x.
