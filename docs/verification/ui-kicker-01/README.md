# UI-KICKER-01: label emas di atas judul halaman produk dan keranjang dihapus (lokal, 2026-12-12)

Lokal, laptop, Chrome headless lewat DevTools protocol (skrip sementara di scratchpad, tidak di repo), deviceScaleFactor 2. Server PHP bawaan memakai **salinan** database lokal di worktree. Agar tombol "Tambah ke keranjang" tampil, salinan itu sementara menandai satu produk (Saff & Co Sofr) baru dicek; nilainya dikembalikan sesudah tangkapan. Satu produk dimasukkan ke keranjang lewat tombol di halaman produk; tidak ada akun dan tidak ada form checkout yang dikirim.

| Halaman | Before | After |
| --- | --- | --- |
| Produk (Deskripsi, Fragrance notes, Produk terkait), 390 | [before](before-product-390x844.jpg) | [after](after-product-390x844.jpg) |
| Produk (Deskripsi, Fragrance notes, Produk terkait), 1440 | [before](before-product-1440x900.jpg) | [after](after-product-1440x900.jpg) |
| Keranjang dengan satu produk, 390 | [before](before-cart-390x844.jpg) | [after](after-cart-390x844.jpg) |
| Keranjang dengan satu produk, 1440 | [before](before-cart-1440x900.jpg) | [after](after-cart-1440x900.jpg) |

Diukur di browser (after, 390 dan 1440): tidak ada lagi `p.text-brand-gold` di kedua halaman; judul tetap `h2` (Deskripsi, Fragrance notes, Produk terkait) dan `h1` (Keranjang) dengan `id` yang sama untuk `aria-labelledby`; judul kini menempel di atas bagiannya (jarak 0 px, sebelumnya 23 px untuk label dan `mt-2`, 27 px di keranjang), jadi tidak ada celah bekas label; tidak ada gulir mendatar.
