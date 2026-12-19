# Catatan serah terima orchestrator Website

Ditulis 2026-12-08 oleh orchestrator sebelumnya, saat `main` = `db5e5ad`; bagian 3 sampai 6 diperbarui 2026-12-19 (bug sweep). Catatan ini menunjukkan di mana keadaan sekarang dan cara kerja yang Owner mau. Kalau ada yang bertentangan, ikuti dokumen sumbernya: [AGENTS.md](../AGENTS.md) (aturan kerja), [BUSINESS_RULES](product/BUSINESS_RULES.md) (aturan bisnis), [ARCHITECTURE](architecture/ARCHITECTURE.md) (kode), [BACKLOG](planning/BACKLOG.md) (status), [MASTER_PLAN](architecture/MASTER_PLAN.md) (tujuan dan syarat penutupan). Status di bawah adalah foto per tanggal tulis; cek ulang dengan `gh` sebelum bertindak.

## 1. Tujuan aplikasi

Website toko parfum **Qammaris Perfumes** di Palu: https://qammarisparfum.id.

- **Publik:** katalog parfum (satu halaman = satu produk, satu ukuran, satu harga), keranjang, checkout yang membuat Pesanan Online (ambil di toko, kurir instan dalam kota, J&T luar kota) dengan ongkir otomatis dari Biteship, halaman bayar (transfer/QRIS), link lacak pesanan, Journal (blog), kuis parfum (beta), PWA.
- **Admin:** produk dan media, impor Shopee, Pesanan Online (buat pesanan dua langkah, data penerima, pembayaran, packing, pesan kurir instan lewat Biteship, J&T, Ubah pesanan, refund), pelanggan dan alamat tersimpan, pengguna dan role, notifikasi push.
- **Hubungan dengan Qammaris App** (repo `husen211/qammaris-reimbursement-management-system`, punya orchestrator sendiri): App adalah sumber UUID produk, harga, dan ketersediaan; produk baru dari App masuk sebagai draft. Website mengurus publikasi, konten, dan foto. App membaca pesanan lewat Order API (HMAC). Webhook Biteship untuk pesanan yang tidak dikenal Website diteruskan ke App (ADR-060).

## 2. Arsitektur singkat

- Laravel 12 / PHP 8.3 di produksi (lockfile tetap kompatibel 8.2), Blade, Eloquent, MySQL/MariaDB (production di Hostinger), Tailwind 4 + Vite. Tidak ada SPA; hanya sedikit React island.
- Mutasi bisnis ada di `app/Actions/...` (produk, pesanan); validasi HTTP di `app/Http/Requests`. Form admin, impor, dan API memakai operasi yang sama.
- JS halaman di `resources/js` (contoh `checkout-shipping/logic.js` untuk kartu titik antar, `order-pin-card.js`, `ui/order-fulfillment-choice.js`). Unit test JS di `tests/js/*.mjs`.
- **Peta:** Google Maps + Places (key browser dibatasi referrer, hanya domain live; localhost ditolak, sehingga lokal memakai fallback Leaflet/OSM dengan `GOOGLE_MAPS_BROWSER_KEY=null`). Daerah luar kota memakai tabel `wilayah_kelurahan` (ADR-064, ADR-066).
- **Rilis:** push ke `main` → workflow `CI` → `Production release` (`.github/workflows/production-release.yml`, skrip `tools/hostinger/`). Migrasi baru **wajib** didaftarkan di `tools/hostinger/auto-migrations.txt`, kalau tidak deploy menolak (ADR-059). Migrasi hanya additive. Merge docs-only pun ikut deploy.
- **Lokal (laptop Windows):** `export PATH="/c/xampp/php:$PATH"`; database SQLite `storage/app/private/local-admin-preview/catalog.sqlite`. Server lewat `.claude/launch.json` (`laravel` port 8010 dengan key asli, `laravel-tanpa-google` port 8010 tanpa Google, `vite`).
- **Tes:** `php artisan test`, `node --test tests/js/*.mjs`, `npm run build`. Tiga tes gagal hanya di laptop dan sudah dikenal: OrderApiWriteTest (QR J&T), OrderOperationalUxTest (alur J&T), ReleaseCheckTest. CI di GitHub harus hijau.

## 3. Cara kerja yang Owner mau

**Peran.** Orchestrator memecah pekerjaan ke sesi developer, me-review hasilnya, mengecek di browser, lalu melapor ke Owner. Masalah kecil dikerjakan sendiri dengan cepat. Owner tidak sabar dengan bolak-balik: jangan tanya hal yang bisa diputuskan sendiri, jangan serahkan langkah manual yang bisa dikerjakan agen.

**Bahasa.** Ke Owner selalu bahasa Indonesia sehari-hari yang singkat, tanpa kode internal (ORD-xx, nama file) kecuali diminta. Ceritakan apa yang berubah bagi toko, bukan detail teknis. Dokumen teknis repo boleh bahasa Inggris atau Indonesia, mengikuti dokumennya.

**QC sebelum rilis.**
- Baca diff, jalankan tes yang relevan dulu lalu suite penuh, `node --test`, dan `npm run build`.
- Cek di browser asli pada lebar 390 px (HP) dan 1440 px (desktop) untuk setiap perubahan tampilan; sertakan screenshot.
- Untuk perubahan field/JS: grep **semua** pemakai di `resources/js` **dan** script inline Blade (`resources/views`). Pelajaran dari #224: field `location_url` dipindah ke input tersembunyi dan tiga pemakai di Blade sempat rusak.
- Tes lokal memakai salinan database atau akun/record sintetis yang dihapus di tugas yang sama. Jangan ubah akun manusia yang ada.

**Merge dan rilis.**
- Sejak 2026-12-10/13/14 (Owner: "kalau udah kerjain, udah tes, udah aman langsung merge ... gausa banyak tanya"): PR yang lulus tes, CI hijau, dan QC tanpa temuan sedang ke atas langsung di-merge, lalu dilaporkan sesudahnya. Yang tetap ditanya dulu: menyalakan saklar fitur, langkah pindah kasir, menulis atau mengisi ulang data produksi, perubahan server (hPanel), dan pilihan produk atau uang.
- Squash merge dengan `gh pr merge <n> --repo husen211/Qammaris-Parfum-Website --squash --match-head-commit <SHA penuh>` (di sesi cloud: `gh api -X PUT repos/husen211/Qammaris-Parfum-Website/pulls/<n>/merge -f merge_method=squash -f sha=<SHA penuh>`). Jangan pernah menyalakan auto-merge.
- Setelah rilis: tunggu `Production release` sukses, lalu cek live **tanpa menyimpan apa pun** (jangan membuat pesanan atau menekan tombol simpan di production). Laporkan juga yang tidak bisa dicek.
- Kalau classifier/izin menolak sebuah aksi (misalnya merge ke main), laporkan ke Owner; jangan mencari jalan memutar.

**Akun web.** Owner ingin agen sendiri yang mengurus Search Console, hPanel, cek Google Maps, dan rilis lewat Chrome Owner yang sudah login (Claude in Chrome). Buka tab baru; jangan pakai tab milik Owner; tutup tab sendiri setelah selesai. Tanya dulu untuk hal yang mengubah kredensial atau pengaturan (contoh: menambah localhost ke referrer key Google), pembayaran, dan penghapusan.

**Papan kerja dan label** (detail di AGENTS.md):
- Kartu = GitHub Issue di repo ini, judul bahasa Indonesia sehari-hari, isi berbagian **Progres**, **Sisa**, **Rujukan**.
- Satu label status saja: tanpa label (Ide) → `rancangan` → `dikerjakan` (tulis nama branch di kartu) → `cek-lokal` → selesai lewat PR berisi `Closes #<n>`.
- `gh` hanya ke `husen211/Qammaris-Parfum-Website` dan `husen211/qammaris-reimbursement-management-system`, selalu dengan `--repo`. Jangan `gh project`, jangan minta `gh auth refresh/login`, jangan sentuh repo atau organisasi lain (termasuk organisasi kantor Owner), dan jangan ubah `papan-kerja.yml` atau `PROJECT_TOKEN`.

**Keamanan.** Jangan menampilkan atau mencatat isi `.env`, key, atau token. Tidak ada pekerjaan data destruktif di production. Pilih tolak cookie non-esensial.

**Laporan akhir** mengikuti kontrak di AGENTS.md: hasil, file yang berubah, dampak data, tes yang benar-benar dijalankan, viewport dan screenshot, batasan, rollback, dokumen yang diperbarui, saran item berikutnya (tanpa langsung mengerjakannya).

## 4. Status PR dan isu terbuka (2026-12-19)

### Repo Website — PR terbuka

| PR | Isi | Keadaan |
|---|---|---|
| #123 | Docs: catat Meta Pixel (ADS-01) sebagai usulan backlog | Menunggu keputusan Owner soal iklan (isu #122). Docs saja. |

### Repo Website — isu terbuka

| Isu | Isi | Keadaan |
|---|---|---|
| #281 | Stok toko tampil di Google Maps | Dikerjakan thread lain (CAT-GOOGLE-02). |
| #230 | Member Website menyatu dengan Qammaris App, gratis ongkir Palu | Sudah live sejak malam pindah; tinggal satu cek checkout dari HP asli dengan nomor member. |
| #189 | Tempel Sharelok dan peta Google untuk titik antar | Isinya usang (peta Google live sejak 2026-12-07). Kemungkinan bisa ditutup; minta persetujuan Owner dulu. |
| #122 | Meta Pixel untuk iklan Meta | Ditunda Owner (2026-12-10). |
| #66 | Penilaian akhir kualitas kuis parfum (PREF-04) | Kuis beta live; butuh penilaian manusia sebelum label beta dicabut. |

Isu #208 (foto produk untuk POS) sudah selesai lewat PR #256.

### Repo App

Koordinasi lewat thread App di proyek; jangan mengubah repo App kecuali diminta.

## 5. Yang baru selesai

- **2026-12-12/13:** malam pindah dari Majoo ke Qammaris POS (data dipindah malam 12–13 Des; toko mulai di POS sehari dua hari sesudahnya). Saklar Majoo dimatikan di `.env` produksi (jam tidak tercatat; cek dengan `php artisan config:show orders.majoo_cashier`), gratis ongkir member menyala 2026-12-12 18:54 UTC. Foto produk untuk kasir POS (PR #256).
- **2026-12-15:** Staff Order melengkapi dan menayangkan produk (PR #268), Publish macet sesudah Kembali (PR #272).
- **2026-12-18:** keranjang menolak jumlah di atas stok App (PR #276), pesanan 2 botol atau lebih langsung bayar (PR #277), Google Merchant Center dan stok toko di Google Maps (PR #279, #282, #283).
- **2026-12-19, bug sweep W1–W11:** batal otomatis pesanan tidak macet dan draf ditinggal 7 hari batal (#284), sinkron produk App tahan baris rusak (#285), kunci login per akun (#290), log dipotong harian (#291), tambalan library dan saklar Majoo bawaan mati (#292). Rincian: BACKLOG BUG-SWEEP-2026-12.
- **Belum dicek:** harga J&T luar kota dari kode kelurahan (lihat di pesanan luar kota berikutnya); checkout HP dengan nomor member.

## 6. Rencana berikutnya

- **`composer.json` ke PHP 8.3:** server produksi sudah PHP 8.3 sejak 19 Des 2026 malam (W5) dan CI ikut 8.3, tetapi `require.php` tetap `^8.2` dan `config.platform.php` tetap `8.2.12` supaya `composer install` di laptop (XAMPP PHP 8.2) tidak gagal. Naikkan keduanya ke 8.3 sesudah PHP laptop naik; baru sesudah itu paket yang butuh 8.3 (mis. `laravel/pint` 1.32+) boleh masuk. Bila hPanel mengganti versi PHP lagi, pasang ulang setelan lama (memory_limit 1536M, post/upload 1536M, waktu eksekusi 360, opcache, ekstensi, `disable_functions` **tanpa** `proc_open`).
- **POS-04:** hapus saklar dan kode Majoo bila tidak ada rollback (± akhir Desember 2026); butuh izin tersendiri. `payment.recorded_in_majoo` di Order API baru dihapus bersama App.
- **POS-03:** Owner memutuskan per produk tayang yang belum punya UUID App.
- Sisa bug sweep: W12 (kalimat panjang status stok), W13/W14 (risiko stok yang sudah diterima), langkah `composer audit` di CI (perlu izin karena mengubah workflow).
- Kandidat lain menunggu Owner: #122 Meta Pixel, #66 penilaian kuis, batas IN_REVIEW lama (ORD-22, QRIS-LIVE, PREF-01..03, P9-01), dan tabel "Open limits" di BACKLOG.

## 7. Keputusan penting

Keputusan lengkap ada di `docs/architecture/decisions/ADR-*.md`. Yang paling sering dibutuhkan:

- **Produk:** ID, variant ID, slug, dan media lama dipertahankan; arsip, bukan hapus. Satu halaman = satu ukuran = satu harga. Publikasi terpisah dari ketersediaan. Produk habis tetap bisa ditemukan.
- **Qammaris App:** UUID App sebagai identitas produk terhubung; harga App yang valid memperbarui offer otomatis; publikasi tetap oleh manusia (ADR-021).
- **Pesanan:** semua pekerjaan pesanan di Website; ongkir dicatat sekali (ADR-052). Checkout dimulai dari alamat, lalu harga kirim (ADR-061). Pesanan dibuat saat customer menekan Bayar (ADR-065). Staf bisa mengubah pesanan (ADR-062). Setelah pindah ke POS, pesanan Website yang dibayar hanya ditandai lunas di Website, tidak dicatat di POS, dan semua yang terkait Majoo dihapus (ADR-063).
- **Pengiriman:** ongkir otomatis lewat Biteship dengan diskon toko (ADR-057); staf memesan kurir instan lewat Biteship (ADR-058); webhook Biteship yang bukan milik Website diteruskan ke App (ADR-060).
- **Lokasi:** daerah dari tabel kelurahan dan pencarian tempat Google (ADR-064); staf memilih daerah luar kota per kelurahan seperti checkout, dan Dalam Kota mempertahankan kelurahan dan kode pos dari checkout (ADR-066). Google Maps aktif sejak Owner membayar deposit billing Rp500.000 (2026-12-07); key dibatasi ke domain live.
- **Rilis:** deploy hanya menjalankan migrasi yang terdaftar (ADR-059); rilis setelah OK Owner; cek live hanya-baca.
