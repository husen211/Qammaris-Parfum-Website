# UI-AUDIT-02: dashboard admin dan kata-kata admin (cloud, 2026-12-19)

Browser cloud (Chromium headless lewat Playwright, skrip sementara tidak di repo), deviceScaleFactor 1, `prefers-reduced-motion`. Server PHP bawaan dengan database lokal berisi 22 produk rekaan, akun admin rekaan (Super Admin) yang hanya ada di database lokal itu.

| Halaman | Before | After |
| --- | --- | --- |
| Dashboard, 390 | [before](dashboard-390-before.jpg) | [after](dashboard-390-after.jpg) |
| Dashboard, 1440 | [before](dashboard-1440-before.jpg) | [after](dashboard-1440-after.jpg) |
| Produk, tabel desktop, 1440 | [before](produk-1440-before.jpg) | [after](produk-1440-after.jpg) |
| Tambah produk, 390 | [before](tambah-produk-390-before.jpg) | [after](tambah-produk-390-after.jpg) |
| Tambah produk, 1440 | [before](tambah-produk-1440-before.jpg) | [after](tambah-produk-1440-after.jpg) |
| Import Shopee, 390 | [before](import-shopee-390-before.jpg) | [after](import-shopee-390-after.jpg) |
| Import Shopee, 1440 | [before](import-shopee-1440-before.jpg) | [after](import-shopee-1440-after.jpg) |

Diukur di browser (after): keempat halaman tanpa geser samping pada 390 dan 1440. Belum dicek: HP asli, akun Staff Order (akun itu tidak membuka dashboard, langsung ke Pesanan) dan produksi.
