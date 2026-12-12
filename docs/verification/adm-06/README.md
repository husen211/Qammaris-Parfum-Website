# ADM-06: pilihan "Cara menerima" rapi di semua lebar (lokal, 2026-12-12)

Lokal, laptop, Chrome headless lewat DevTools protocol (skrip sementara di scratchpad, tidak di repo), deviceScaleFactor 2. Server PHP bawaan memakai **salinan** database lokal di worktree; akun admin uji sintetis hanya ada di salinan itu dan dihapus di akhir. Tidak ada form yang dikirim (keadaan "invalid" dipicu dengan event submit buatan yang dihentikan skrip). Untuk Buat pesanan invalid, skrip lebih dulu memilih satu produk lewat pencarian dan menekan "Selanjutnya"; tanpa produk, submit kembali ke langkah 1 dan grup merah tidak pernah tampil. Peta Google menolak 127.0.0.1 (RefererNotAllowedMapError), di luar ADM-06.

Lebar wadah pilihan: kolom kanan halaman pesanan 342 px (1920 dan 1440), Buat pesanan / Ubah pesanan 726 px (1920 dan 1440), 488 px (iPad 834), 324 px (390). Tangkapan lengkap (55 per tahap: 52 keadaan, 2 keyboard, 1 layar penuh) ada di laptop: `audit-pra-rilis-2026-12-12/screenshots/web-cara-menerima-<before|after>-<halaman>-<keadaan>-<WxH>.png` (di luar repo, hanya catatan); di sini pasangan utamanya.

| Keadaan | Before | After |
| --- | --- | --- |
| Data penerima, Dalam Kota, 1920 (kasus Owner) | [before](before-show-local-1920x1080.jpg) | [after](after-show-local-1920x1080.jpg) |
| Data penerima, invalid, 1440 | [before](before-show-invalid-1440x900.jpg) | [after](after-show-invalid-1440x900.jpg) |
| Data penerima, belum dipilih, 390 | [before](before-show-unchosen-390x844.jpg) | [after](after-show-unchosen-390x844.jpg) |
| Data penerima, fokus keyboard (Tab lalu panah bawah), 1440 | [before](before-show-keyboard-1440x900.jpg) | [after](after-show-keyboard-1440x900.jpg) |
| Buat pesanan, Dalam Kota, 1440 | [before](before-create-local-1440x900.jpg) | [after](after-create-local-1440x900.jpg) |
| Buat pesanan, belum dipilih, iPad 834 | [before](before-create-unchosen-834x1194.jpg) | [after](after-create-unchosen-834x1194.jpg) |
| Buat pesanan, invalid (dengan satu produk), 1440 | [before](before-create-invalid-1440x900.jpg) | [after](after-create-invalid-1440x900.jpg) |
| Buat pesanan, invalid (dengan satu produk), 390 | [before](before-create-invalid-390x844.jpg) | [after](after-create-invalid-390x844.jpg) |
| Ubah pesanan, luar kota, 1440 | [before](before-edit-intercity-1440x900.jpg) | [after](after-edit-intercity-1440x900.jpg) |
| Ubah pesanan, Ambil di toko, 390 | [before](before-edit-pickup-390x844.jpg) | [after](after-edit-pickup-390x844.jpg) |

Diukur di browser (after): tidak ada label yang terpotong (`scrollWidth > clientWidth` nol di semua 52 tangkapan keadaan; before: "Pengiriman Dalam Kota" terpotong di kolom kanan 1920 dan 1440), tinggi pilihan sama dalam satu grup, Tab dari Nomor HP mendarat di pilihan yang terpilih dengan cincin fokus, panah bawah memindah pilihan dan menampilkan Alamat + Daerah pengiriman. Dengan `prefers-reduced-motion: reduce` transisi pilihan 0 detik (normal 150 ms). Tidak ada galat konsol selain penolakan key peta Google.
