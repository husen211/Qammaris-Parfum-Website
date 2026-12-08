# Catatan serah terima orchestrator Website

Ditulis 2026-12-08 oleh orchestrator sebelumnya, saat `main` = `db5e5ad`. Catatan ini menunjukkan di mana keadaan sekarang dan cara kerja yang Owner mau. Kalau ada yang bertentangan, ikuti dokumen sumbernya: [AGENTS.md](../AGENTS.md) (aturan kerja), [BUSINESS_RULES](product/BUSINESS_RULES.md) (aturan bisnis), [ARCHITECTURE](architecture/ARCHITECTURE.md) (kode), [BACKLOG](planning/BACKLOG.md) (status), [MASTER_PLAN](architecture/MASTER_PLAN.md) (tujuan dan syarat penutupan). Status di bawah adalah foto per tanggal tulis; cek ulang dengan `gh` sebelum bertindak.

## 1. Tujuan aplikasi

Website toko parfum **Qammaris Perfumes** di Palu: https://qammarisparfum.id.

- **Publik:** katalog parfum (satu halaman = satu produk, satu ukuran, satu harga), keranjang, checkout yang membuat Pesanan Online (ambil di toko, kurir instan dalam kota, J&T luar kota) dengan ongkir otomatis dari Biteship, halaman bayar (transfer/QRIS), link lacak pesanan, Journal (blog), kuis parfum (beta), PWA.
- **Admin:** produk dan media, impor Shopee, Pesanan Online (buat pesanan dua langkah, data penerima, pembayaran, packing, pesan kurir instan lewat Biteship, J&T, Ubah pesanan, refund), pelanggan dan alamat tersimpan, pengguna dan role, notifikasi push.
- **Hubungan dengan Qammaris App** (repo `husen211/qammaris-reimbursement-management-system`, punya orchestrator sendiri): App adalah sumber UUID produk, harga, dan ketersediaan; produk baru dari App masuk sebagai draft. Website mengurus publikasi, konten, dan foto. App membaca pesanan lewat Order API (HMAC). Webhook Biteship untuk pesanan yang tidak dikenal Website diteruskan ke App (ADR-060).

## 2. Arsitektur singkat

- Laravel 12 / PHP 8.2, Blade, Eloquent, MySQL/MariaDB (production di Hostinger), Tailwind 4 + Vite. Tidak ada SPA; hanya sedikit React island.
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
- Rilis hanya setelah Owner bilang OK (Owner sering mengetes dulu di localhost; kadang memilih "cek setelah live aja").
- Squash merge dengan `gh pr merge <n> --repo husen211/Qammaris-Parfum-Website --squash --match-head-commit <SHA penuh>`. Jangan pernah menyalakan auto-merge.
- Setelah rilis: tunggu `Production release` sukses, lalu cek live **tanpa menyimpan apa pun** (jangan membuat pesanan atau menekan tombol simpan di production). Laporkan juga yang tidak bisa dicek.
- Kalau classifier/izin menolak sebuah aksi (misalnya merge ke main), laporkan ke Owner; jangan mencari jalan memutar.

**Akun web.** Owner ingin agen sendiri yang mengurus Search Console, hPanel, cek Google Maps, dan rilis lewat Chrome Owner yang sudah login (Claude in Chrome). Buka tab baru; jangan pakai tab milik Owner; tutup tab sendiri setelah selesai. Tanya dulu untuk hal yang mengubah kredensial atau pengaturan (contoh: menambah localhost ke referrer key Google), pembayaran, dan penghapusan.

**Papan kerja dan label** (detail di AGENTS.md):
- Kartu = GitHub Issue di repo ini, judul bahasa Indonesia sehari-hari, isi berbagian **Progres**, **Sisa**, **Rujukan**.
- Satu label status saja: tanpa label (Ide) → `rancangan` → `dikerjakan` (tulis nama branch di kartu) → `cek-lokal` → selesai lewat PR berisi `Closes #<n>`.
- `gh` hanya ke `husen211/Qammaris-Parfum-Website` dan `husen211/qammaris-reimbursement-management-system`, selalu dengan `--repo`. Jangan `gh project`, jangan minta `gh auth refresh/login`, jangan sentuh repo atau organisasi lain (termasuk organisasi kantor Owner), dan jangan ubah `papan-kerja.yml` atau `PROJECT_TOKEN`.

**Keamanan.** Jangan menampilkan atau mencatat isi `.env`, key, atau token. Tidak ada pekerjaan data destruktif di production. Pilih tolak cookie non-esensial.

**Laporan akhir** mengikuti kontrak di AGENTS.md: hasil, file yang berubah, dampak data, tes yang benar-benar dijalankan, viewport dan screenshot, batasan, rollback, dokumen yang diperbarui, saran item berikutnya (tanpa langsung mengerjakannya).

## 4. Status PR dan isu terbuka (2026-12-08)

### Repo Website — PR terbuka

| PR | Isi | Keadaan |
|---|---|---|
| #123 | Docs: catat Meta Pixel (ADS-01) sebagai usulan backlog | Menunggu keputusan Owner soal iklan (isu #122). Docs saja. |

### Repo Website — isu terbuka

| Isu | Isi | Keadaan |
|---|---|---|
| #208 | Foto produk untuk kasir POS (`image_url` + thumbnail ~320 px di daftar tautan produk untuk App) | Permintaan tim App 2026-12-05. Menunggu persetujuan Owner; perlu pembuat thumbnail dulu. |
| #189 | Tempel Sharelok dan peta Google untuk titik antar | Isi kartu sudah usang: billing Google dibayar Owner 2026-12-07 dan peta Google sudah live (ORD-24, ORD-30, ORD-33). Kemungkinan bisa ditutup; minta persetujuan Owner dan perbarui isinya dulu. |
| #122 | Meta Pixel untuk iklan Meta | Ide. Butuh keputusan Owner karena aturan analytics sekarang mematikan pelacakan iklan. |
| #66 | Penilaian akhir kualitas kuis parfum (PREF-04) | Kuis beta live; butuh penilaian manusia sebelum label beta dicabut. |

### Repo App (bukan wilayah orchestrator Website)

PR terbuka #315, #313, #312, #310, #309, #308, #305, #285 (rencana pesanan Website ambil di toko lewat POS — menyentuh Website bila disetujui), #214 (ditunda), #166. Isu terbuka antara lain #297, #274, #148, #144, #123, #98. Koordinasi lewat orchestrator App; jangan mengubah repo App kecuali diminta.

### Sisa lokal yang bisa dibersihkan

- Worktree selesai: `.claude/worktrees/checkout-alamat-baru-6be4a4` (ORD-33, sudah di main), `.claude/worktrees/edit-alamat-pelanggan-79bd6d` (ORD-31, sudah live), `C:\projects\Qammaris App\wt-saran` (review ORD-33). Pastikan tidak ada perubahan yang belum di-commit sebelum dihapus.
- `.env.bak-20261017-ord-local` (berisi rahasia, jangan di-commit) dan cadangan database lokal sebelum migrasi ORD-33 di folder scratchpad sesi lama.

## 5. Yang baru selesai

- 2026-12-07: ORD-30 (alamat checkout gaya kliketc), ORD-31 (ubah alamat tersimpan pelanggan), ORD-32 (pesanan dibuat saat tombol Bayar), #226 (saran tempat bisa dipilih di HP), ORD-33 + #224 (staf pilih Daerah pengiriman luar kota per kelurahan; saran Google yang dipilih tetap tampil sebagai nama tempat di Titik antar). Semua live.
- Cek live ORD-33 sudah dilakukan tanpa menyimpan. **Belum dicek:** harga J&T luar kota dari kode kelurahan, yang baru muncul setelah ada pesanan. Lihat di pesanan luar kota berikutnya.

## 6. Rencana berikutnya

**Jadwal terdekat: pindah kasir Majoo → Qammaris POS, sekitar 15 Desember 2026** ("malam pindah", ADR-063, [runbook](runbooks/POS_CUTOVER_MAJOO.md)).

- Kode POS-02 sudah di `main` sejak PR #207 (`683b9a5`) di balik saklar `ORDERS_MAJOO_CASHIER`, default `true` (Majoo masih dipakai). Catatan "Not released" di bagian POS-02 BACKLOG sudah usang.
- Pada malam pindah, saklar dimatikan di `.env` production. Itu perubahan pengaturan production: kerjakan hanya atas instruksi Owner, pada malam itu, dan jangan merilis kode pada malam yang sama.
- POS-03: Owner memutuskan per produk tayang yang belum punya UUID App (dipetakan atau diarsipkan). Agen tidak menjalankan apa pun di production.
- POS-04, sekitar 1–2 minggu setelah malam pindah (± akhir Desember 2026) bila tidak ada rollback: hapus saklar dan kode Majoo.
- POS-01 (UUID produk App di baris pesanan, Order API r4.6): cek dulu apakah App sudah memakai r4.6 sebelum menganggapnya selesai.

Belum ada item fitur baru yang disetujui. Kandidat, semuanya menunggu Owner memilih:

1. **#208 foto produk untuk POS**: diminta tim App dan berguna untuk kasir setelah pindah ke POS.
2. **Batas yang masih IN_REVIEW di backlog:** ORD-22 (penerusan webhook Biteship ke App), QRIS-LIVE, PREF-01/02/03, dan P9-01 (penerimaan program awal; lihat syarat penutupan di MASTER_PLAN).
3. **#122 Meta Pixel** dan **#66 penilaian kuis**: perlu keputusan atau waktu Owner.
4. Batas lama tanpa pemblokir (tabel "Open limits" di BACKLOG): tes di iPhone/Android asli, logo 22 brand, konfirmasi GA4 Realtime.

Program lain yang belum dimulai dan butuh persetujuan tersendiri: API tulis untuk mesin dan payment gateway (MASTER_PLAN, "Other later programs").

## 7. Keputusan penting

Keputusan lengkap ada di `docs/architecture/decisions/ADR-*.md`. Yang paling sering dibutuhkan:

- **Produk:** ID, variant ID, slug, dan media lama dipertahankan; arsip, bukan hapus. Satu halaman = satu ukuran = satu harga. Publikasi terpisah dari ketersediaan. Produk habis tetap bisa ditemukan.
- **Qammaris App:** UUID App sebagai identitas produk terhubung; harga App yang valid memperbarui offer otomatis; publikasi tetap oleh manusia (ADR-021).
- **Pesanan:** semua pekerjaan pesanan di Website; ongkir dicatat sekali (ADR-052). Checkout dimulai dari alamat, lalu harga kirim (ADR-061). Pesanan dibuat saat customer menekan Bayar (ADR-065). Staf bisa mengubah pesanan (ADR-062). Setelah pindah ke POS, pesanan Website yang dibayar hanya ditandai lunas di Website, tidak dicatat di POS, dan semua yang terkait Majoo dihapus (ADR-063).
- **Pengiriman:** ongkir otomatis lewat Biteship dengan diskon toko (ADR-057); staf memesan kurir instan lewat Biteship (ADR-058); webhook Biteship yang bukan milik Website diteruskan ke App (ADR-060).
- **Lokasi:** daerah dari tabel kelurahan dan pencarian tempat Google (ADR-064); staf memilih daerah luar kota per kelurahan seperti checkout, dan Dalam Kota mempertahankan kelurahan dan kode pos dari checkout (ADR-066). Google Maps aktif sejak Owner membayar deposit billing Rp500.000 (2026-12-07); key dibatasi ke domain live.
- **Rilis:** deploy hanya menjalankan migrasi yang terdaftar (ADR-059); rilis setelah OK Owner; cek live hanya-baca.
