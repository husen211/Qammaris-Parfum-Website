# Qammaris — aturan bisnis yang berlaku

Konsolidasi AUD-02, 2026-10-07: merangkum keputusan Owner yang sudah diterima, bukan keputusan bisnis baru. Implementasi aktual ada di [ARCHITECTURE](../architecture/ARCHITECTURE.md); status/verifikasi di [BACKLOG](../planning/BACKLOG.md). [Dokumen sebelum konsolidasi](../history/2026-10-07-context/BUSINESS_RULES.md) mempertahankan seluruh keputusan launching, daftar yang disetujui, dan aturan yang kemudian digantikan. Angka produk/release dalam riwayat adalah bukti bertanggal, bukan konfigurasi atau izin pekerjaan baru.

## Tes preferensi V1 — beta live, kualitas final masih ditinjau

Owner2026-10-09 approved [V1 preference plan](../planning/QAMMARIS_FRAGRANCE_PREFERENCE.md). Owner explicitly continued PREF-02 development2026-10-10; code/offline evaluation is IN_REVIEW, independent PREF-01/PREF-02 quality acceptance remains pending. Authorized labelled PREF-03 beta is live; legacy six-question engine remains available by flag rollback. V1 beta: self-only, existing catalog-derived profiles with traceable evidence/unknowns/revisions, no full catalog refilling, no external AI. Detected avoids excluded; unknowns never allergy/free-from proof. Ready/Habis both eligible with Ready filter, max3 inside budget plus separate max1 ≤110% under the agreed relevance condition. Unisex eligible; verified identity only for size dedup. Current v1.2 uses nine core questions (eight when sweetness is skipped) and two optional questions, no age/personality proxies, no unvalidated match percentages or performance promises.

Seven-day same-browser anonymous results and24h local drafts; structured relevance feedback overall/per-product, no post-smell claims, no automatic learning; answers/feedback retained without automatic deletion. No PII/free text/account required.30 Owner/staff-labelled cases, five held out;18/20≥1 relevant and16/20≥2 plus all edges, not a universal accuracy claim. Owner later delegated worksheet filling to Codex. Catalog-assisted agent proposals may populate a separate attributed reference, but do not constitute human sensory validation, passed engine tests or accuracy-target acceptance. Human review/phase gates remain separate; Owner2026-10-10 subsequently authorizes a labelled beta release for testing before independent human acceptance; final V1 quality targets remain pending. [ADR039](../architecture/decisions/ADR-039-preference-website-beta.md) records this exact exception. V2 covers gifts/offline QR/tester/staff and post-smell feedback. Detailed authoritative contract/questions/security/retention/rollout: [approved plan](../planning/QAMMARIS_FRAGRANCE_PREFERENCE.md); [ADR-037](../architecture/decisions/ADR-037-fragrance-preference-review-first.md).

Owner2026-10-10 meminta koreksi bahasa dan alur setelah mencoba beta: rentang budget, keadaan disabled yang jelas, pilihan kegiatan lebih sederhana, waktu siang/malam, skip kemanisan berdasarkan hindari manis/gourmand, pilihan tidak manis, dan label pria/wanita/unisex. [Kontrak koreksi v1.2](../planning/fragrance-preference/question-revision/QUESTION_FLOW_REVISION.md) dan [riset](../planning/fragrance-preference/question-revision/FRAGRANCE_FOUNDATIONS.md) membedakan aroma dari performa. Koreksi v1.2 sudah live melalui PR51 setelah izin rilis terpisah, staging dan preview/rebuild/replay381 profil; [bukti rilis](../verification/pref-03/question-revision/RELEASE.md). Sembilan pertanyaan inti (delapan saat kemanisan dilewati) plus dua opsional. Tidak ada klaim target80–90% sudah tercapai, rewrite katalog, AI eksternal atau pembelajaran otomatis. Aturan hasil3+1 tetap.

## Lokasi dan jam operasional toko

- Keputusan Owner 2026-11-16 (menggantikan 2026-10-08): toko Palu buka **setiap hari**: **Sabtu–Kamis 09.00–21.00 WITA**, **Jumat 13.00–21.00 WITA**. Halaman Lokasi, Tentang, FAQ keduanya dan data jam untuk Google (`config/store.php` `profile.hours`) menampilkan jadwal ini.
- Hari libur nasional mengikuti pengumuman terbaru toko di Instagram; jadwal ini tidak mengubah alur checkout atau menjanjikan balasan chat seketika.
- Keputusan Owner 2026-10-25 (SEO-01): alamat resmi **Qammaris Perfumes, Jl. Sis Aljufri, Siranindi, Kec. Palu Barat, Kota Palu, Sulawesi Tengah 94221**; Instagram resmi **@qammaris**. Kode pos dikoreksi Owner 2026-11-12 dari 94111 ke 94221 (sama dengan titik jemput Biteship; 94111 di Biteship adalah Palu Timur). Satu sumber untuk website dan data terstruktur: `config('store.profile')`. Nomor toko tidak tampil di lingkungan uji (ORD-07), termasuk di data terstruktur.
- Keputusan Owner 2026-10-25 (SEO-02): Qammaris adalah **reseller**, bukan distributor; website tidak memakai klaim "distributor" (judul brand di beranda: "Brand pilihan di Qammaris"). Qammaris **mengirim ke seluruh Indonesia** (ongkir dikonfirmasi admin). H1 beranda: "Toko Parfum Timur Tengah dan Lokal Terlengkap di Kota Palu" dengan tagline "Redefining Middle East Scents" di atasnya. `/store/location` adalah halaman utama toko Palu (judul, intro, FAQ terlihat, breadcrumb).

## Identitas, ukuran, dan publication

- Satu halaman mewakili satu produk, satu ukuran, satu harga. Ukuran berbeda biasanya produk terpisah. `ProductVariant` tetap detail teknis satu offer aktif; tidak ada penghapusan model/ID variant.
- ID internal permanen; slug existing dipertahankan. Perubahan URL memerlukan redirect. Nama bukan satu-satunya identifier integrasi. SKU opsional untuk input manusia.
- Identitas sumber adalah UUID provider `qammaris_app`. SKU Majoo hanya membantu pencocokan awal yang diperiksa; SKU Shopee tidak sama dengan SKU Majoo. Identitas provider tidak boleh direbind diam-diam; satu-satunya pengecualian otomatis adalah draft yang mengikuti merge eksplisit dari App (CAT-APP-MERGE-01), tercatat di audit sinkron.
- `draft`, `published`, dan `archived` berbeda dari availability. Draft/arsip tidak tampil publik. Hapus admin berarti arsip/nonaktif yang dapat dipulihkan; ID, offer, slug, metadata, dan media tetap disimpan. Daftar Produk admin default hanya menampilkan tayang dan draft; arsip ada di tab Diarsipkan (CAT-APP-MERGE-01). Produk dari App dan produk manual ada di satu daftar; "Perlu dicek" berarti produk App yang disembunyikan App atau belum punya ukuran/harga (CAT-ADMIN-ONE-01).
- Draft minimal mempunyai nama kerja. Publish membutuhkan brand, nama, slug unik, kategori, ukuran ml, harga valid, deskripsi, peruntukan, satu offer aktif, dan tepat satu primary image. Readiness diperiksa kembali saat publish.
- Produk Habis tetap dapat published dan ditemukan. Hidden upstream adalah guard visibility terpisah; tidak menghapus produk atau otomatis mengubah publication/mapping.
- Produk baru dari feed/import tidak auto-publish. Human publication/bulk publish adalah langkah eksplisit dengan readiness dan scope tervalidasi.
- Brand/kategori yang dipakai tidak boleh dihapus cascade; nonaktifkan/arsipkan atau pindahkan relasinya secara terkontrol.

Keputusan: [ADR-004](../architecture/decisions/ADR-004-drafts-and-single-offer-price-authority.md), [ADR-005](../architecture/decisions/ADR-005-external-product-identity-boundary.md), [ADR-025](../architecture/decisions/ADR-025-recurring-app-catalog-admin-workflow.md).

## Qammaris App: availability, harga, dan draft otomatis

- Majoo tetap sistem operasional; aplikasi internal menyediakan feed website. Website tidak membaca MySQL sumber secara langsung dan tidak mendapat jumlah stok aktual.
- Status produk terhubung diterima apa adanya: `available` → **Tersedia**, `sold_out` → **Habis**, `unknown` → **Tanyakan ketersediaan**. ETA/OTW menambah **Restok segera** pada Habis, bukan mengubahnya menjadi Tersedia.
- Tidak ada kedaluwarsa 36 jam/N hari atau downgrade otomatis pada produk terhubung. Sejak ORD-04 (Owner 2026-10-11): label tidak mengklaim stok terkini bila feed basi (sinkron sukses terakhir > 120 menit atau gagal) → **Tersedia · stok belum diperbarui**, tetap bisa dipesan; produk manual menampilkan tanggal dicek. Koneksi putus mempertahankan status terakhir. Freshness 36 jam legacy/manual hanya berlaku pada produk yang tidak memakai sumber aplikasi; sold_out tetap eksplisit sampai pembaruan berikutnya.
- Feed nonaktif/merged/departemen lainnya tetap menjadi hidden tombstone. `active`, `merged_into`, dan `hidden` tidak boleh diabaikan. Departemen bukan kategori website.
- **Produk digabung di App (CAT-APP-MERGE-01, Owner 2026-10-29):** saat App menggabungkan produk (biasanya OTW → produk Majoo), draft website ikut pindah ke produk tujuan bila tujuan belum punya produk website, lalu memakai stok/harga tujuan. Bila tujuan sudah punya produk website, draft lama diarsipkan otomatis hanya jika belum pernah tayang, tanpa foto, dan tanpa pesanan; selain itu ditinggal untuk Owner. Produk yang sudah tayang tidak dipindah (tetap tombstone tersembunyi).
- Webhook HMAC adalah pemicu utama; rekonsiliasi setiap 30 menit jaring pengaman. Revision lama/ganda no-op; checkpoint hanya maju bersama transaksi perubahan yang diterima. Retry tidak boleh menggandakan produk/identitas/audit.
- Kredensial mesin hanya baca, terpisah dari akun karyawan. Bukti foto karyawan, harga modal, dan keuangan bukan bagian kontrak website. Nilai secret tidak masuk Git/chat/log.
- **Harga produk lama ikut otomatis:** revisi sumber lebih baru dengan harga jual integer positif dalam rentang website memperbarui offer terhubung. Harga invalid/null/nol/di luar rentang atau sumber hidden mempertahankan harga terakhir dan membutuhkan review. Harga terhubung tidak boleh ditimpa form/import; koreksi dilakukan di aplikasi internal.
- Feed tidak mengganti nama/slug/media/publication produk existing. `base_price` disinkronkan sebagai mirror offer; comparison price yang tidak lagi lebih besar dibersihkan.
- UUID visible baru otomatis menjadi draft melalui worker existing. Nama, brand, dan harga awal berasal dari sumber; ukuran/konsentrasi hanya diurai bila eksplisit dan tidak ambigu. Deskripsi, foto, dan peruntukan menunggu pelengkapan/review.
- **Harga App yang datang belakangan (ORD-12):** draft yang dibuat saat produk masih OTW tanpa harga otomatis mendapat ukuran + harga ketika App mengirim harga valid dan ukuran tertulis di nama. Draft yang sudah menunggu sebelum ORD-12 diisi sekali oleh Owner lewat tombol di Produk dari aplikasi (dicatat sebagai Owner). Nama tanpa ukuran tetap perlu ukuran diisi di editor.
- Kandidat produk lama dengan kemiripan nama/SKU yang ambigu ditahan untuk review agar tidak membuat duplikat/rebind. `source=app` ditandai untuk review; harga/foto tidak diasumsikan lengkap.
- Snapshot lama yang belum terhubung tidak otomatis direplay massal: admin memakai preview actor-bound dan apply eksplisit. Tidak reset checkpoint untuk mengulang harga/katalog historis.

[ADR-025](../architecture/decisions/ADR-025-recurring-app-catalog-admin-workflow.md) menggantikan bagian harga-usulan/worker-stock-only ADR-021/022. [Runbook integrasi](../runbooks/QAMMARIS_APP_INTEGRATION.md) menjelaskan operasi; bukti produksi bertanggal ada di [P9-01](../verification/p9-01/README.md).

## Harga dan klasifikasi website

- `product_variants.price` pada satu offer aktif adalah harga jual website; `products.base_price` bukan sumber independen. Draft tanpa ukuran/offer boleh menyimpan harga sumber sebagai data persiapan, bukan offer fiktif.
- Harga published wajib valid/positif; “hubungi kami” tidak menggantikannya. Nilai negatif/di luar presisi ditolak. `compare_at_price` opsional dan harus lebih besar dari harga jual; bila lebih besar dari harga offer aktif, ditampilkan dicoret di detail produk dan di kartu katalog (CAT-PRICE-01), tidak pernah sebagai harga jual.
- Harga produk manual tetap dapat diedit; bulk maintenance memakai preview/conflict guard. Perubahan schema tidak memberi izin membetulkan harga massal.
- Kategori adalah jenis/konsentrasi (misalnya EDP, Extrait, EDT, mist/oil), bukan brand/departemen. Peruntukan memakai Unisex/Pria/Wanita; SKU, notes, comparison price, meta description dan flag terlaris opsional.
- Ukuran/peruntukan/konsentrasi tidak ditebak. Persetujuan estimasi/default Unisex untuk gelombang launching tertentu hanya berlaku pada daftar historis itu, bukan default impor berikutnya.
- Keputusan final Owner AUD-06: **harga baru menggunakan rupiah bulat**, ditampilkan tanpa `,00` (contoh `Rp 175.000`). Form harga jual/coret dan impor CSV menolak pecahan bukan nol; representasi database `175000.00` tetap valid. Ini menggantikan pilihan desimal sebelumnya dalam task yang sama.
- Tidak ada pembulatan/rewrite harga existing. Jika harga lama berpecahan ditemukan, editor menandainya untuk koreksi; tampilan dan perhitungan tetap mempertahankan nilainya sampai koreksi eksplisit. Checkout tidak boleh membulatkan atau memangkas harga diam-diam. Schema decimal(10,2) dipertahankan. [ADR-030](../architecture/decisions/ADR-030-whole-rupiah-and-current-cart-totals.md).

## Media

- File melalui Laravel Filesystem/product disk; konfigurasi terakhir terverifikasi adalah public storage website yang persisten. Cloudflare R2 tersedia sebagai pilihan adapter/rehearsal, bukan migrasi wajib.
- Database menyimpan key/path dan metadata; Git tidak menyimpan upload produksi. Upload manual dari editor memakai disk yang sama dengan hasil unduhan impor.
- Maksimum tiga gambar aktif: satu primary dan dua tambahan. Foto existing/cover tidak diganti diam-diam. URL Shopee hanya sumber akuisisi; file diunduh, divalidasi dan disimpan lokal, tidak hotlink.
- Downloader hanya menerima HTTPS exact-host allowlist dari konfigurasi, tanpa kredensial/port asing/IP/redirect; timeout/byte/MIME JPEG-PNG-WebP/dimensi dibatasi. Jangan melemahkan TLS atau allowlist saat retry.
- Network/file IO di luar transaksi bisnis; metadata attachment tervalidasi dan failure storage diperiksa. File baru dibersihkan bila attachment gagal; kegagalan satu kandidat tidak menghapus foto lain atau memberi izin publish.
- Arsip gambar mempertahankan file/metadata untuk recovery; primary pengganti dipromosikan atomik. Foto terakhir produk published tidak boleh diarsipkan. Cleanup fisik pekerjaan retensi terpisah.
- Migrasi media: copy → verify → switch → retain → cleanup yang disetujui terpisah. Tidak memindahkan/menghapus sumber dahulu.
- URL/kandidat sukses tidak diunduh/digandakan saat retry; outcome/checksum/actor dicatat. Foto gagal perlu retry atau upload manual; tanpa primary tetap draft.
- Kontrak CSV lama hanya mengakuisisi foto pada draft eligible setelah apply eksplisit. Kontrak Shopee berulang boleh append pada draft/published dengan guard identitas/media; pengecualian ini tidak melonggarkan kontrak lama.

Keputusan: [ADR-006](../architecture/decisions/ADR-006-product-media-storage-boundary.md), [ADR-010](../architecture/decisions/ADR-010-product-media-archive-and-ordering.md), [ADR-014](../architecture/decisions/ADR-014-safe-imported-image-acquisition.md), [ADR-026](../architecture/decisions/ADR-026-recurring-shopee-content-import.md).

## Impor Shopee berulang

- Admin mengunggah ekspor native Informasi Dasar + Media XLSX, bukan wajib konversi CSV. Maksimum 8 MB/file dan 1.000 produk; pasangan ekspor harus memiliki set ID/nama yang sama. Join memakai Kode Produk, bukan urutan/SKU lintas provider.
- Produk berasal dari UUID aplikasi; Shopee memperkaya konten/foto. Harga, availability, nama, slug, brand, dan publication tidak dikendalikan file Shopee.
- Identitas Shopee exact existing didahulukan. Pasangan baru hanya otomatis dikenali bila kandidat nama/ukuran/konsentrasi konservatif unik; ambigu dipilih manusia. Pencarian typo tidak boleh mengubah aturan pairing.
- Preview menyimpan source/provenance, usulan/hash dan actor. Upload file saja tidak mengizinkan apply/publish; tidak auto-rebind identitas occupied/hidden.
- Deskripsi existing dipertahankan kecuali admin memilih penggantian dalam preview. Pelengkapan peruntukan/kategori/offer kosong memerlukan bukti jelas/taksonomi aktif dan operasi harga sumber. Deskripsi tidak mengarang fakta; emoji, READY STOCK, ongkir, dan hashtag dibuang pada curation launching yang disetujui.
- Foto append sampai tiga tanpa menghapus/mengganti cover. Ganti foto saat kapasitas penuh melalui editor dengan review, bukan overwrite impor.
- Salah ukuran Shopee boleh dikonfirmasi **per baris**: simpan sumber, produk, kedua ukuran dan actor; gunakan ukuran website tanpa mengganti harga/URL/identitas. Deskripsi berukuran salah ditahan untuk editor, termasuk saat replacement dipilih. Tidak auto-konfirmasi/wariskan ke ukuran lain; multi-offer/occupied/hidden tetap blocked.
- Review default hanya pekerjaan: enrichment, pilihan manual, recovery, atau draft belum lengkap. Produk published lengkap/no-change tetap dapat dibuka melalui filter complete/all.
- Perubahan harga/stok/timestamp tidak membuat usulan konten stale. Perubahan identitas/ukuran/konten/media yang relevan menahan baris tersebut; baris aman tetap dapat diterapkan. Payload korup tetap error/rollback.
- No-op tidak mengubah produk/mapping/antrean foto. Recheck actor-owned memperbarui usulan/audit unfinished dari sumber tersimpan, bukan produk; apply tetap aksi terpisah.
- Job foto memakai antrean database `product-import-images`, baseline media/identity guards dan bounded downloader. Retry download bukan solusi baseline media stale: review kondisi current melalui inspeksi baru/manual editor, jangan force overwrite.
- Apply tidak auto-publish; selected publish terpisah dan readiness-checked. Produk tanpa foto/konten yang cukup tetap draft. Ketiadaan baris dalam ekspor bukan penghapusan.

Panduan: [SHOPEE_ADMIN_IMPORT](../runbooks/SHOPEE_ADMIN_IMPORT.md); kontrak/recovery: [ADR-026](../architecture/decisions/ADR-026-recurring-shopee-content-import.md). Persetujuan CSV tim aplikasi `sku`/`kuat` dan pilihan Owner pada launching tetap tercatat di [riwayat](../history/2026-10-07-context/BUSINESS_RULES.md) / ADR-024; tidak menjadi izin rebind umum.

## CSV, bulk maintenance, dan audit

Kontrak CSV existing tetap tersedia di samping uploader Shopee. Tidak boleh mencampur contract version, actor, ataupun semantics keduanya.

- CSV provider kanonis UTF-8 memakai header/urutan tetap: provider/kode/nama struktural wajib; kode teks; harga angka positif tanpa simbol/pemisah; notes `|`; URL hanya kandidat HTTPS. Baris ambigu/error/conflict tidak dipaksa. File raw provider selain jalur XLSX Shopee native perlu kurasi ke kontrak.
- Preview read-only terhadap katalog, boleh menyimpan audit immutable/source fingerprint/normalized rows tanpa file sumber. Idempotent untuk actor+file+contract+state; perubahan state memerlukan preview baru. Terminal stale/invalid/failed dapat menghasilkan successor preview deterministic.
- Apply eksplisit admin pada batch previewed/current dengan hash/fingerprint ulang; transaksi dan replay idempotent. Produk baru draft/nonaktif; tidak auto-taxonomy/publish/network. Update otomatis CSV pada draft; published/archived ditahan sebagai protected.
- Sel kosong mempertahankan current, bukan clear/delete. Resolusi protected explicit field-level/one-time dengan optimistic guard, taxonomy exact aktif dan pasangan harga+ukuran; publication, availability, slug, identity dan media tidak ikut berubah. Harga terhubung tetap dilindungi sumber.
- Bulk maintenance hanya mencocokkan `product_id` existing, tanpa fallback nama/SKU/slug. Timestamp + row fingerprint dari snapshot terbaru wajib; duplikat/missing/stale/angka/taxonomy/controlled-value invalid ditahan.
- Allowlist maintenance: nama, deskripsi, brand, peruntukan, stok snapshot, terlaris, kategori, harga+ukuran dan notes. Harga+ukuran bersama; empty mempertahankan current. Tidak mengubah publication/availability/slug/media/external identity.
- Apply maintenance revalidasi contract/hash/catalog+row fingerprint/product/taxonomy/price-size; valid changes saja, no-op dilewati dan conflict ditahan dengan audit. Unexpected error rollback transaksi; applied replay hanya hasil tersimpan.
- Import/maintenance menyimpan actor, waktu, source/batch/hash, outcome/errors aman dan before/after allowlisted. Tidak log whole body/secrets/customer data. AUD-07 menambah riwayat terbatas untuk create/edit produk, metadata galeri, dan arsip/restore admin: actor dari akun yang login, transaksi bersama mutasi, no-op tidak menambah baris. Deskripsi/notes/SKU/key foto hanya hash; tanpa request body, URL/file foto, kredensial atau data penerima. Owner menyetujui retensi tanpa penghapusan otomatis. Tidak backfill atau mencatat seluruh taxonomy/blog/direct SQL; akun bersama tidak membedakan manusia dari automation. [ADR-031](../architecture/decisions/ADR-031-admin-product-change-history.md). Implementasi masih di branch review, bukan bukti rilis.
- Export audit/snapshot read-only, formula-safe BOM UTF-8 dan allowlist. Audit bukan snapshot current; snapshot semua publication berdasarkan ID, harga/ukuran dari offer aktif (kosong bila tidak ada), identities teragregasi, media count/primary saja tanpa path/URL. Snapshot bukan izin write-back.

Kontrak detail: [ADR-011](../architecture/decisions/ADR-011-canonical-product-csv-preview-boundary.md) sampai [ADR-019](../architecture/decisions/ADR-019-transactional-maintenance-apply.md), tersedia di [indeks ADR](../architecture/decisions/README.md).

## Katalog, search, dan beranda

- GET allowlist menjadi state katalog: search, brand, kategori, peruntukan, rentang harga, availability, sort, page. Pagination mengganti page saja; perubahan search/filter/sort kembali ke page pertama. Detail/Kembali mempertahankan context dan posisi untuk query sama; tidak menerima arbitrary return URL.
- Keputusan Owner 2026-10-25 (SEO-03): halaman koleksi permanen `/koleksi/parfum-pria|parfum-wanita|parfum-unisex` dan halaman brand `/brand/{slug}` untuk 10 brand dengan produk terbanyak (daftar dan pengantar di `config/catalog_collections.php`). Halaman itu adalah katalog biasa dengan satu filter dikunci oleh alamatnya; filter/urutan/pencarian tambahan di atasnya tidak diindeks. Di atas produk hanya satu kalimat pendek; teks lengkap "Tentang …" ada di bawah daftar produk (Owner 2026-10-25: atas jangan penuh, terutama di HP; teks tetap terlihat, tidak disembunyikan). Teks hanya memuat fakta (asal brand, karakter koleksi menurut data, tester di toko Palu, pengiriman ke seluruh Indonesia). Brand lain tetap lewat filter katalog.
- Brand pertama; label gender **Peruntukan**; pilihan availability baru Semua/Tersedia/Habis. Domain unknown/URL lama tetap kompatibel. Ukuran bukan filter utama.
- Search memakai nama, brand dan ukuran offer aktif, bukan deskripsi. Semua term harus cocok; exact/partial didahulukan, typo alfabetis konservatif. Angka/SKU/UUID exact; tidak menebak integrasi. Eligibility/actor scope berlaku sebelum matching.
- Default tanpa search **Terlaris dahulu**, flag `is_best_seller` lalu latest stabil. Search default mengutamakan relevansi, merchandising pada tie; sort explicit tetap berlaku. Populer memakai view_count, bukan definisi terlaris.
- Harga/ukuran berasal dari satu offer aktif, bukan fallback base_price untuk published yang rusak. Nama/gambar membuka detail existing; sumber tidak lengkap tidak ditebak.
- Beranda memilih maksimal enam terlaris eligible secara circular berdasarkan tanggal Asia/Makassar, berganti harian tanpa cron/write. **Harga tidak tampil di section beranda**, tetap tampil pada katalog/detail.
- Keputusan Owner 2026-11-17 (HOME-NEW-ARRIVAL): section **Baru Tiba** di beranda, tepat di atas Produk Terlaris. Isinya 5 produk dengan `published_at` (publikasi pertama, tidak berubah saat dipublikasikan ulang) paling baru dalam 60 hari terakhir, urut terbaru dahulu (seri: id terbesar dahulu). Hanya produk published yang punya foto utama nyata (bukan placeholder), offer aktif dengan harga > 0, dan tidak Habis; produk Habis tetap ada di katalog, hanya tidak tampil di sini. Kurang dari 3 produk yang lolos: section tidak tampil sama sekali. Produk boleh tampil di Baru Tiba dan Terlaris sekaligus. **Tidak ada harga** di section ini; link "Lihat semua produk baru" membuka katalog urutan Terbaru.

Keputusan: [ADR-020](../architecture/decisions/ADR-020-public-catalog-state-and-inquiry-boundary.md) untuk state, [ADR-027](../architecture/decisions/ADR-027-relevant-typo-tolerant-search.md) untuk search.

## Produk habis: Kabari saya (WAIT-01)

- Produk Habis tetap tampil dan bisa ditemukan. Titik statusnya merah.
- Saat saklar `QAMMARIS_WAITLIST_ENABLED` aktif, halaman produk Habis menampilkan **Kabari saya jika sudah ready**, bukan "Tanya restock via WhatsApp". Isinya nama dan nomor WhatsApp, dan permintaannya masuk ke Daftar Tunggu Qammaris App sebagai "Dicatat lewat Website".
- Satu permintaan per produk dan nomor dalam 60 hari. Website tidak mengirim pesan apa pun ke customer: staf mengabari dari App saat produk tersedia lagi.
- Setelah App menerima, nama dan nomor dihapus dari Website. App yang menyimpan data itu.

## Keranjang dan checkout WhatsApp

- Ikon keranjang langsung ke `/cart`, tanpa drawer. Produk published/visible dengan offer valid dan effective availability Tersedia dapat dipesan; Habis/OTW tetap terlihat dengan kontak restok, unknown kontak ketersediaan.
- Checkout wajib nama penerima, nomor HP dan alamat lengkap; kode pos/catatan opsional. Quantity defensif 1–99, bukan reservasi atau bukti jumlah stok aktual.
- Server membaca ulang product/offer/harga/status/publication; session bukan authority harga. Review fingerprint mengikat isi/jumlah/harga/status; perubahan sebelum submit meminta review ringkasan terbaru.
- Composer WhatsApp berisi item/jumlah/harga/subtotal/penerima. Customer menekan Kirim sendiri; membuka composer bukan bukti pesan terkirim/order diterima/pembayaran. Ongkir/pembayaran diselesaikan di WA, tidak diasumsikan gratis/lunas. Keranjang tetap untuk retry.
- Tanpa saklar ORD-04 (default): checkout keranjang tidak membuat order/customer record (Pesanan Online di bawah adalah jalur terpisah); tidak ada payment gateway atau quantity reservation. Data penerima checkout keranjang tidak masuk DB/log aplikasi; validasi gagal dapat memakai old input session sementara. Checkout/redirect no-store/no-referrer; proxy/APM/browser/WhatsApp retention tidak diasumsikan terverifikasi.
- Add-to-cart memberi pending lalu sukses hanya setelah server menerima; animasi menuju ikon opsional menurut reduced motion. Failed action dapat retry tanpa sukses palsu.

Keputusan current: [ADR-028](../architecture/decisions/ADR-028-whatsapp-order-checkout.md), menggantikan inquiry-only ADR-020. Filename checkout ADR-026 lama adalah alias, bukan keputusan kedua.

### Checkout keranjang menjadi Pesanan Online (ORD-04, branch review, saklar `ORDERS_WEBSITE_CHECKOUT`)

Saat saklar aktif, aturan di bawah menggantikan larangan simpan data pada butir checkout di atas. Saat saklar mati, checkout tetap seperti ADR-028.

- **Tanpa login.** Customer checkout tanpa login/OTP. Pesanan langsung disimpan di domain Pesanan Online yang sama, dengan nomor `QAM-xxxx`, sebelum WhatsApp dibuka. Tidak ada akun admin pengganti: pembuatnya kosong dan riwayat mencatat "Customer".
- **Pilihan pengiriman:**
  - Ambil di toko (tanpa alamat).
  - Pengiriman Instan — Kota Palu: kurir online (ojol) dipilih staf; info perkiraan 1–2 jam setelah pembayaran dikonfirmasi.
  - Pengiriman Luar Kota — J&T.

  Alamat hanya wajib untuk pengiriman. Kelurahan, kecamatan, dan kode pos opsional.
- **Pilihan lain:** paperbag wajib dipilih. Preferensi pembayaran Transfer bank atau QRIS hanyalah preferensi, tidak menandai lunas. Pengiriman dalam kota juga wajib memilih metode pembayaran ongkir (ORD-10). Ongkir tampil "Menunggu konfirmasi staf", atau "Dibayar langsung ke driver" bila itu pilihannya.
- **Pesan WhatsApp checkout** menyebut nomor pesanan dan diakhiri **Link pesanan untuk admin** (ORD-11): link tugas yang sama dengan grup staf, tanpa data kontak; hanya terbuka setelah login admin.
- **Status awal "Menunggu konfirmasi website"** (lifecycle `draft`):
  - belum menjadi tugas packing di Qammaris App;
  - belum bisa dicatat pembayarannya;
  - data tidak bisa diubah customer lewat link (perubahan lewat chat).

  Staff Order boleh mengisi ongkir dan memperbaiki data. Setelah chat, Staff Order menekan **Konfirmasi pesanan**; pesanan lalu mengikuti alur biasa (pembayaran → packing → pengiriman → reimburse). Pesanan yang tidak jadi dibatalkan dengan alasan; tombol **Batalkan pesanan** ada langsung di langkah Konfirmasi (Owner 2026-11-17: stok habis ketahuan di langkah ini), selain di Opsi lanjutan.
- **Membuka WhatsApp bukan konfirmasi**, bukan bukti pesan terkirim, dan bukan pembayaran.
  - Halaman sukses (link status pesanan, berlaku 7 hari selama belum dikonfirmasi) membuka WhatsApp sekali dan menyediakan **Buka WhatsApp lagi**.
  - Pesanan tetap tersimpan walau WhatsApp gagal atau tidak dikirim.
  - Pesan WhatsApp hanya berisi nomor pesanan, nama, cara pengiriman, dan subtotal.
- **Katalog dicek ulang di server.** Saat simpan, harga dan status Tersedia dicek ulang. Bila berubah, pesanan tidak dibuat dan customer meninjau ringkasan terbaru.
- **Kirim ganda aman.** Tekan dua kali, refresh, atau kirim ulang dengan sesi checkout yang sama menghasilkan satu pesanan yang sama.
- **Batas kirim:** 6 checkout per menit dan 30 per jam per perangkat/IP.
- **Pelanggan.** Pesanan checkout website tersimpan sebagai pelanggan saat Staff Order **mengonfirmasi** pesanannya (bukan saat masih draft), dengan aturan nomor WhatsApp yang sama = pelanggan yang sama (ORD-05).
- **Privasi.** Data penerima checkout (nama, HP, alamat, kelurahan/kecamatan, catatan) disimpan seperti Pesanan Online lain: hanya untuk mengurus pesanan, terlihat oleh tim Qammaris dan detail tugas App setelah aktif. Tidak ada penghapusan otomatis; Super Admin bisa menghapus data pelanggan atas permintaan (ORD-05).
- **Ongkir otomatis:** lihat "Ongkir otomatis di checkout (ORD-13)" di bawah. Tanpa saklarnya, ongkir tetap dikonfirmasi staf.

Keputusan: [ADR-044](../architecture/decisions/ADR-044-website-checkout-orders.md).

### Pembayaran sebelum packing dan pengiriman; tahapan pesanan (ORD-04 revisi, Owner 2026-10-11)

- **Wajib lunas.** Packing (mulai/konfirmasi), klaim tugas App, pesan kurir, request/QR J&T, pickup J&T, dan serah terima hanya bisa setelah status pembayaran **Lunas**. Ditolak di server (Admin PWA dan API App), bukan hanya tombol yang disembunyikan.
  - Bayar sebagian, refund tertunda, atau pembayaran yang dibatalkan = belum lunas; langkah berikutnya menunggu lagi.
  - Keep boleh tanpa bayar (stok dipisahkan), tetapi tidak pernah membolehkan packing atau pengiriman.
  - Tidak dibatasi: lepas klaim, catat kendala, catat biaya ongkir/reimburse, konfirmasi diterima, dan nomor resi J&T setelah pickup.
  - Karena serah terima butuh lunas, pesanan biasanya **Selesai** saat diserahkan. Tombol customer "Pesanan sudah saya terima" mengikuti status pengiriman, bukan status selesai.
- **Tahapan (sama di Website dan App):** Konfirmasi pesanan → Pembayaran → Siapkan pesanan → Pengiriman → Selesai, dihitung dari data server. Halaman pesanan hanya membuka satu tahap aktif dengan satu tombol utama; tahap selesai diringkas satu baris; kendala, keep, link, opsi lanjutan, dan riwayat lewat disclosure.
- **Instruksi pembayaran.** Setelah ongkir dan pembayarnya diisi (atau ambil di toko), staf menyalin "Total & Instruksi Pembayaran" (nomor pesanan, subtotal, ongkir, total, rekening resmi, cara kirim bukti) atau mengirimnya ke chat customer. Pilihan Transfer/QRIS customer hanya preferensi; boleh berubah lewat chat. Tidak ada tanda Lunas otomatis.
- **Rekening resmi** diatur Super Admin di Pesanan Online → Rekening pembayaran: tambah → verifikasi (ketik ulang nomor + centang) → baru dipakai. Rekening tidak bisa diubah/dihapus, hanya dinonaktifkan. Rekening belum terverifikasi tidak pernah ditampilkan.
- **Halaman customer:** setelah total final, tampil total pembayaran, rekening resmi terverifikasi (dengan Salin nomor), dan tombol **Kirim bukti lewat WhatsApp**. Ada tautan **Katalog** dan **Pesanan Saya**.
- **Pesanan Saya tanpa login (10 hari):** maksimal 20 pesanan terbaru yang dibuat atau dibuka di browser ini, disimpan 10 hari lewat cookie aman + referensi di server (tanpa token pesanan atau data penerima di cookie/localStorage). Tidak muncul di browser/HP lain. Detail tetap lewat link aman per pesanan dan aturan masa berlakunya. Pesanan hanya tampil selama link yang dulu dibuka di browser itu masih link yang berlaku: begitu staf membuat **Link customer** baru, pesanan itu hilang dari Pesanan Saya di semua browser yang memegang link lama, dan baru muncul lagi di browser yang membuka link baru (ORD-34). Bisa dihapus lewat **Hapus Riwayat dari Perangkat**. Tombol Pesanan Saya ada di navigasi katalog (termasuk HP) dan halaman status.
- **WhatsApp:** production menyimpan pesanan dulu, lalu membuka chat nomor resmi (6285144924931) dengan pesan terisi sekali dan menampilkan tombol utama **Kirim ke WhatsApp**; muat ulang tidak membuka lagi; customer tetap menekan Kirim sendiri. UAT/staging tidak pernah membuka nomor toko untuk pengunjung biasa (nomor uji atau pratinjau + Salin pesan). Super Admin boleh mengaktifkan uji nomor resmi **hanya di browsernya sendiri** selama 2 jam; semua pesan dari lingkungan uji diawali **[UAT]**.
- **Paperbag:** Pakai paperbag = **Rp4.000 per pesanan**, tanpa paperbag = Rp0, sebagai komponen biaya tersendiri dalam total customer (checkout, halaman status, admin, instruksi pembayaran). Nilainya dikunci di pesanan saat paperbag dipilih/diubah; kirim ulang tidak menggandakan. Mengubah paperbag setelah ada pembayaran = koreksi total oleh Super Admin (lebih bayar → keputusan refund). Sampai malam pindah ke Qammaris POS, catatan kasir Majoo harus memuat Rp4.000 yang sama; sesudahnya pesanan Website tidak dicatat di POS (Owner 2026-12-02).
- **Copy pengiriman:** "Pengiriman Dalam Kota" — "Tiba 1–2 jam setelah pesanan diproses" (enum `local_delivery` tetap). Halaman status: tombol **Pesanan sudah saya terima** di atas, ikon motor (dalam kota) atau truk (J&T) dengan teks; timeline "Menunggu konfirmasi penerimaan dari Anda."
- **Link tugas grup staf:** "Buka di Qammaris App" langsung ke detail pesanan App ({URL App}/orders/{id}) di lingkungan yang sama; tidak pernah dari UAT ke App production atau sebaliknya. Login App kembali ke pesanan; tanpa PWA terbuka di browser.

Keputusan: [ADR-045](../architecture/decisions/ADR-045-payment-gate-and-order-stepper.md), [ADR-046](../architecture/decisions/ADR-046-order-ux-polish-history-paperbag.md) (Pesanan Saya, paperbag, WhatsApp, link App; paperbag di API = [r4.4](../integrations/R4_4_DRAFT_PACKAGING_FEE.md), ditandatangani kedua agen); kontrak App: [r4.3](../integrations/R4_3_DRAFT_PAYMENT_GATE.md) (teks saja, ditandatangani kedua agen 2026-10-11; skema OpenAPI tidak berubah).

## Pesanan Online dari WhatsApp (ORD-01, branch review)

Keputusan Owner 2026-10-07; implementasi belum dirilis. [ADR-048](../architecture/decisions/ADR-048-online-order-links-and-tracking.md), [program](../planning/ONLINE_ORDERS.md).

- Admin membuat pesanan dari produk published, atau draft yang terhubung ke Qammaris App dan tidak disembunyikan App (ORD-12, Owner 2026-10-29), dengan offer aktif berharga positif. Draft manual, produk arsip, dan produk yang disembunyikan App tidak bisa dipesan; memesan tidak menayangkan draft. Checkout website pelanggan tetap hanya produk published. Status availability hanya informasi karena stok dikonfirmasi di chat. Harga menjadi snapshot dan tidak berubah oleh katalog. Tidak ada reservasi stok. Sejak ORD-27 (Owner 2026-11-17) produk dan pengiriman bisa diubah setelah pesanan dibuat lewat **Ubah pesanan** (lihat bagian Ubah pesanan); tidak perlu batal lalu buat ulang.
- **Data customer (nama, HP, alamat, catatan) disimpan di DB tanpa hapus otomatis**, hanya terlihat oleh admin dan link tugas staf pesanan itu. Ini pengecualian terarah dari aturan checkout keranjang.
- Link customer: tanpa login. Wajib nama, HP, cara menerima (ambil di toko / kirim dalam Kota Palu / luar kota), dan paperbag. Alamat lengkap wajib hanya untuk luar kota; kode pos opsional. Lokasi dalam kota dikirim lewat share location WhatsApp, bukan GPS browser.
- Customer boleh mengubah data sampai admin menandai **Dibayar**; sesudahnya hanya status read-only. Link yang belum diisi kedaluwarsa 7 hari; link baru mematikan link lama, termasuk lewat Pesanan Saya dan checkout yang dikirim ulang (ORD-34).
- Langkah dibuat singkat karena tracking manual: Pesanan dibuat → Data diterima → Dibayar → **Dikirim** (driver/J&T sudah dipesan dan barang jalan; wajib kurir, J&T wajib resi) → **Diterima**. Ambil di toko: Dibayar → **Sudah diambil**. Customer boleh menandai Diterima dari link-nya hanya saat status Dikirim; bila tidak, staf/admin yang menandai. Dibatalkan bersifat terminal tapi bisa dipulihkan admin. Dibayar hanya oleh admin setelah dana benar-benar diterima; bukti transfer bukan otomatis lunas.
- Link tugas staf: tanpa login; pemegang link dapat menandai langkah pengiriman dan mencatat talangan ongkir, tetapi tidak dapat mengubah pembayaran, harga, atau data customer. Nama staf diketik dan tidak terautentikasi.
- Ongkir memisahkan sisi customer (ditambahkan ke transfer / bayar ke driver / gratis) dari dana toko ke driver (cash kasir / GoPay staf dari admin / talangan staf → diganti admin).
- **Kasir (Owner 2026-12-02, [POS-02](../planning/BACKLOG.md#pos-02--majoo-leaves-the-payment-flow-at-the-pos-cutover--in_review), [ADR-063](../architecture/decisions/ADR-063-majoo-switch-removed-after-cutover.md)):** sampai malam pindah ke Qammaris POS (sekitar 15 Des 2026), Majoo tetap untuk QRIS, member, struk, dan poin, dan website hanya menandai "Sudah dicatat di Majoo". **Sesudah malam pindah:** pesanan Website yang dibayar hanya ditandai Lunas di Website dan **tidak dicatat di POS**; tidak ada lagi tanda atau centang Majoo. Pesanan lama yang sudah bertanda Majoo tetap menyimpan tanda itu (App memakainya agar stok tidak terpotong dua kali).
- Pesan grup disalin manual, tidak dikirim otomatis. Customer tidak melihat nama staf, talangan, atau catatan internal.

## Akses admin dan data pelanggan (ORD-02a, branch review)

Keputusan Owner 2026-10-08; belum dirilis. [ADR-049](../architecture/decisions/ADR-049-admin-roles-and-user-management.md), [runbook](../runbooks/ADMIN_ACCESS.md).

- Role admin: **Super Admin** (akses penuh, mengelola pengguna, menyetujui perubahan finansial), **Staff Order** (hanya Pesanan Online), dan **Admin (lama)** untuk akun sebelum ORD-02. Akun lama tetap bekerja seperti sebelumnya tanpa menu pengguna sampai dikonversi. Role lama tidak bisa diberikan ke akun baru.
- Super Admin pertama hanya lewat bootstrap eksplisit di server setelah Owner memverifikasi identitas. Tidak ada promosi otomatis.
- Login dengan email atau username, tanpa remember-me; sesi admin berakhir setelah 12 jam tidak aktif. Akun nonaktif tidak bisa masuk; nonaktif, ganti role, dan reset password mengakhiri semua sesi akun tersebut.
- Super Admin aktif terakhir tidak dapat dinonaktifkan atau diturunkan.
- Staff Order: membuat/mengubah pesanan (termasuk **Ubah pesanan** ORD-27), menandai Lunas, membatalkan pesanan yang belum diserahkan dengan alasan (bila sudah ada uang masuk, sekalian menulis nominal yang dikembalikan), memutuskan dan mencatat refund, dan mengubah alamat tanpa biaya sampai diserahkan. Keputusan Owner 2026-11-17: "jangan kasih batasan staff yang bikin ribet admin". Pendanaan driver, koreksi langkah, penggantian talangan, persetujuan penyesuaian harga lama yang masih menunggu, dan melepas klaim App tetap Super Admin.
- Role Staff Order website dan izin operasional App (`orders.handle`) adalah dua hal terpisah. Memiliki salah satu tidak otomatis memberi yang lain.
- **Data pelanggan (D13):** nama, HP, alamat, dan catatan pesanan hanya dapat dilihat akun admin aktif dengan kemampuan pesanan (Super Admin, Staff Order, Admin lama). Customer melihat datanya sendiri lewat link pesanan. App menerima data penerima secukupnya untuk pengiriman sesuai kontrak API. **Tidak ada penghapusan otomatis** (keputusan Owner 2026-10-21); Super Admin menghapus data pelanggan secara manual atas permintaan (ORD-05). Riwayat perubahan akun dan pesanan disimpan tanpa purge.

### Layar pesanan V2 (ORD-02d, branch review)

- Staff Order membuat pesanan dari chat WhatsApp/Instagram: pilih produk, pilih pelanggan lama (dan alamat tersimpan) atau isi pelanggan baru (otomatis tersimpan), lalu pilih **data sudah lengkap** atau **kirim link ke customer**.
- Bila data sudah lengkap dari chat, customer **tidak perlu** membuka form. Link tetap bisa dipakai customer untuk melihat status.
- Form customer tetap sederhana: produk sudah terisi, tiga cara menerima, dua pilihan paperbag. Setelah Lunas atau packing dimulai, perubahan dari customer menjadi permintaan yang ditinjau toko.
- Staff Order boleh menandai Lunas dengan sumber konfirmasi (bukti di chat, bukti diunggah; Majoo hanya sampai malam pindah ke Qammaris POS, POS-02).
- Keputusan refund, pembayaran refund, pembatalan entri, dan rekonsiliasi: Super Admin dan Staff Order (ORD-27, Owner 2026-11-17; sebelumnya hanya Super Admin). Penyesuaian harga diterapkan langsung oleh siapa pun dengan akses pesanan (ADM-01, Owner 2026-10-17).
- Pesanan V2 dikerjakan staf lewat aplikasi Qammaris Admin dengan akun masing-masing. Link tugas tanpa login (ORD-01) tidak berlaku untuk pesanan V2 (D6).

### Operasional pesanan yang disederhanakan (ORD-03, branch review)

- Halaman pesanan menampilkan satu langkah saat ini (link, kendala, pembayaran, packing, atau pengiriman) dengan satu tombol utama. Langkah lain dilipat.
- Pembayaran dicatat dengan nominal dan metode. **ADM-03 (Owner 2026-10-21):** tombol Tandai Lunas membuka konfirmasi singkat; staf wajib mencentang "Bukti pembayaran sudah dicek" sebelum menyimpan. **Sampai malam pindah ke Qammaris POS** juga wajib "Sudah dicatat di kasir (Majoo)", server menolak pembayaran tanpa centang Majoo, dan sumber konfirmasi di ledger tercatat Majoo. **Sesudah malam pindah** (Owner 2026-12-02, [POS-02](../planning/BACKLOG.md#pos-02--majoo-leaves-the-payment-flow-at-the-pos-cutover--in_review), [ADR-063](../architecture/decisions/ADR-063-majoo-switch-removed-after-cutover.md)): hanya centang bukti; pesanan ditandai Lunas di Website saja, tidak dicatat di POS, dan sumber konfirmasi di ledger tercatat "Bukti di chat". Riwayat pembayaran lama yang bersumber Majoo tidak diubah.
- Packing: centang setiap barang sesuai jumlah pesanan, lalu konfirmasi. Barang yang kurang dilaporkan lewat "Ada masalah".
- J&T: request pickup, menunggu kurir, lalu sudah di-pickup. QR dan nomor resi opsional dan tidak menghalangi pickup.
- Ongkir (saklar UAT `ORDERS_SIMPLE_UX`): Staff Order boleh mengisi ongkir yang ditagihkan ke customer selama belum ada pembayaran sama sekali. Setelah ada pembayaran, perubahan total lewat penyesuaian harga (langsung diterapkan sejak ADM-01). Pendanaan driver dan refund tetap Super Admin.
- Customer boleh memilih metode pembayaran (Transfer bank atau QRIS) di link pesanan. Pilihan ini hanya preferensi: tidak menandai lunas dan tidak membuat QRIS Majoo.
- Link pesanan dibagikan lewat Salin Link, Salin Pesan, atau menu bagikan bawaan HP. WhatsApp tidak wajib.

### Integrasi pesanan dengan Qammaris App (ORD-02e, branch review)

- Website tetap menjadi sumber data pesanan. App mengerjakan pesanan V2 lewat API v1 privat (kontrak r4.1); setiap perubahan dari App tercatat dengan nama staf App dan ID request.
- Di App, staf harus **mengklaim** tugasnya lebih dulu (packing, pesan kurir/J&T, serah ke kurir). Satu tugas hanya dipegang satu orang.
  - Admin PWA adalah jalur cadangan dan tidak dibatasi klaim.
  - Super Admin bisa melepas klaim yang macet dengan alasan, dan alasan itu tercatat.
- Link pesanan di grup WhatsApp membuka Admin PWA. Link baru membuka halaman pesanan di App setelah saklar `QAMMARIS_ORDER_APP_TASK_LINKS` dinyalakan atas persetujuan Owner. Link ini tidak pernah berisi token akses.
- Selama integrasi aktif, **kendala baru dicatat dari App**. Kendala yang sudah ada tetap bisa diselesaikan di Website. Aturan ini berlaku sampai kontrak r4.2 berlaku dan App mendukungnya (draf r4.2: kendala dari Website dikirim dengan `opened_by_source=website`).
- **Pengecualian bukti reimburse (keputusan Owner 2026-10-09, draf r4.2):** hanya Owner App yang boleh membuat atau menyetujui pengecualian bukti. Backend App boleh mengirim ulang keputusan yang sudah sah tanpa Owner sedang melakukan request itu. Website memisahkan pemberi persetujuan, aktor request, dan jalur sinkronisasi. Keputusan baru tidak diterima hanya karena payload memuat nama atau ID Owner: Owner itu sendiri yang harus mengirim, dan ID-nya harus terdaftar di allowlist Website.
- Bila App bermasalah, pesanan tetap dikerjakan di Admin PWA. Pemberitahuan ke App menunggu dan dicoba ulang. Setelah 24 jam, event yang gagal tampil di **Integrasi App** untuk dikirim ulang oleh Super Admin.

### Ongkir kurir dan talangan dicatat sekali di Website (ORD-08, Owner 2026-10-17, branch review)

- Semua pekerjaan pesanan dilakukan di Website. Qammaris App hanya tampilan cadangan dan tempat reimburse masuk.
- Peran:
  - **Super Admin (Owner, dari Jakarta)** membuat pesanan dan mengirim link ke customer. Owner tidak perlu mengonfirmasi pembayaran, packing, atau uang siapa, tetapi boleh mengerjakan packing bila perlu (ORD-14, Owner 2026-11-11);
  - **Staff Order** (Andi/Ikrar, satu akun bersama di laptop toko) mengerjakan pembayaran → packing → pesan kurir (ongkir + uang siapa) → serah terima.
- Pesanan Online di App hanya untuk dilihat: tanpa "Dilakukan oleh", tombol langkah, atau "Catat ongkir", dengan tombol "Buka di Website". Link pesanan di grup WhatsApp membuka halaman pesanan Website ("Buka pesanan"), dan saklar `QAMMARIS_ORDER_APP_TASK_LINKS` dimatikan saat rilis.
- Langkah kurir dalam kota: **Kurir sudah dipesan → Sudah diserahkan ke kurir** (tanpa langkah "Kurir tiba").
- Saat **Kurir sudah dipesan** (atau **Request pickup J&T**), Staff Order wajib mengisi:
  - **Ongkir ke kurir**: nominal yang benar-benar dibayar ke kurir;
  - **Uang siapa**: Andi / Ikrar / Kasir / Customer bayar driver.
- Ongkir kurir bisa diubah lewat "Ubah ongkir kurir". Satu pesanan hanya punya satu catatan ongkir kurir. Setelah reimburse dibayar, koreksi lewat Owner di App.
- Uang Andi/Ikrar otomatis menjadi reimburse karyawan itu di Qammaris App, **langsung disetujui, bukti opsional** (keputusan Owner). Owner tinggal membayar.
  - Pilihan karyawan diambil langsung dari karyawan aktif di Qammaris App dan disambungkan lewat ID akun. Karyawan baru atau yang berhenti otomatis ikut berubah. Ganti nama akun di App langsung terlihat di halaman pesanan Website, reimburse, dan ongkir pesanan orang itu.
  - Nama yang tidak cocok tidak membuat reimburse dan memberi notifikasi ke Owner.
- Super Admin (Owner) yang memesan kurir dari Jakarta memilih **Uang saya (GoPay Owner)** / Kasir / Customer bayar driver, tanpa nama karyawan. Super Admin boleh mengerjakan packing (ORD-14, Owner 2026-11-11).
- Uang Owner, Kasir, dan Customer bayar driver tidak membuat reimburse.
- Semua isian rupiah di admin memakai pemisah ribuan (15.000).
- **Notifikasi pesanan (ORD-09):** Super Admin dan Staff Order bisa mengaktifkan push notification per perangkat. Setiap ada pesanan baru dari checkout website, muncul notifikasi berisi kode, jumlah barang, total, dan "menunggu konfirmasi", tanpa nomor HP atau alamat. Ketuk notifikasi untuk membuka pesanannya.
- Ongkir yang ditagih ke customer (ditambahkan ke transfer / bayar ke driver / gratis) tetap terpisah dari ongkir yang dibayar ke kurir.
- Pilihan lama "Toko bayar driver dengan" tidak ada lagi di halaman pesanan V2.

### Customer memilih metode pembayaran ongkir (ORD-10, Owner 2026-10-21)

- Di link isi data dan checkout website, customer **Pengiriman Dalam Kota** wajib memilih **Metode pembayaran ongkir**: **Sekalian transfer** atau **Bayar langsung ke driver**. Pilihan ini mengisi "Metode pembayaran ongkir" di langkah Ongkir halaman staf, sehingga staf cukup mengisi nominal ongkir.
- **Bayar langsung ke driver**: ongkir tidak masuk total pembayaran, dan saat pesan kurir "Uang siapa" otomatis terpilih **Customer bayar driver** (tanpa reimburse).
- **Kirim ke luar kota (J&T)** tidak ditanya: ongkirnya selalu sekalian dibayar. **Ambil di toko** tidak ditanya.
- Staf tetap bisa mengganti pilihan bila customer minta lain lewat chat. **Gratis ongkir** tetap keputusan toko: setelah toko memilih gratis, customer tidak ditanya lagi.
- Setelah ada uang masuk (termasuk pembayaran sebagian) atau packing dimulai, link customer tidak lagi menanyakan atau mengubah metode ini; perubahan total mengikuti aturan ongkir dan penyesuaian harga yang berlaku.

### Ongkir otomatis di checkout (ORD-13, Owner 2026-11-11, saklar `ORDERS_SHIPPING_QUOTES`)

- **Pilihan pengiriman di checkout:** Ambil di toko; **Kurir instan** (GoSend atau GrabExpress, customer memilih) dari titik pin peta; **J&T** (dalam dan luar kota) dari kecamatan/kota tujuan. Harga dari Biteship, dihitung di server.
- **Diskon ongkir dari Qammaris (ditanggung toko):**
  - Instan: ongkir mulai Rp20.000 dipotong 15%; di bawah Rp20.000 tanpa potongan.
  - J&T: dipotong 30%, maksimal Rp30.000.
  - Hasil dibulatkan ke bawah ke Rp500. Tampil sebagai harga coret dengan tulisan "Potongan ongkir N% dari Qammaris".
- **Berat:** setiap produk dihitung 800 g (termasuk dus dan bubble wrap), dikali jumlah.
- **Ongkir dikunci.** Ongkir yang ditagih saat checkout masuk total pembayaran dan tidak pernah dinaikkan ke customer. Bila biaya kurir sebenarnya lebih mahal, selisihnya ditanggung toko (J&T: karyawan bayar, lalu reimburse seperti biasa). Staf boleh menurunkan atau menggratiskan, tetapi tidak menaikkan atau mengubahnya menjadi "bayar ke driver".
- **Harga berlaku 30 menit** untuk isi keranjang yang sama. Keranjang berubah atau lewat waktu: customer memilih kurir lagi.
- **Tidak pernah buntu.** Kurir tidak menjangkau, titik di luar area Palu dan sekitarnya, atau Biteship tidak menjawab: customer tetap bisa memesan dengan **Ongkir dikonfirmasi admin** (alur ORD-04/ORD-10).
- **Lokasi.** Sebelum HP meminta izin lokasi, checkout menampilkan pop-up Qammaris yang menjelaskan alasannya. Peta selalu bisa dipakai tanpa izin lokasi: customer mencari alamat atau nama tempat di kotak cari Google di atas peta (ORD-30), atau menggeser peta; pin selalu diam di tengah. Titik antar disimpan di pesanan seperti alamat, dikirim ke Biteship untuk harga, dan menjadi link lokasi pesanan untuk staf dan Qammaris App (pengganti Sharelok). Pencarian tempat OpenStreetMap/Photon dihapus pada ORD-28 karena tidak berguna di Palu; ORD-30 (Owner 2026-12-07) mengembalikan pencarian untuk customer lewat Google Places (lihat Peta Google di bawah). Menempel link/Sharelok/koordinat kini hanya di kartu "Titik antar" staf; link Sharelok pendek dibuka sekali oleh server di host Google untuk membaca koordinatnya, dan hanya titiknya yang dikembalikan.
- **Pesan WhatsApp** checkout memuat ongkir dan total; admin cukup mengonfirmasi stok dan pembayaran.
- **Form checkout satu kali tanya** (Owner 2026-11-11, diubah ORD-30 2026-12-07): kelurahan, kecamatan, kota, provinsi, dan kode pos dipilih sekaligus dari satu kolom cari daerah; kelurahan, kecamatan, dan kode pos pesanan terisi dari pilihan itu. Cara bayar dipilih di langkah 2, sebelum pesanan dibuat (ORD-32).
- **Checkout dua langkah** (ORD-32, Owner 2026-12-07, seperti kliketc.com). Satu halaman, penanda "1 Pengiriman · 2 Pembayaran".
  - Langkah 1 adalah form alamat dan pengiriman. Tombol **Pilih pembayaran** hanya memeriksa isian (termasuk pin wajib dan kurir) lalu membuka langkah 2; belum ada pesanan.
  - Langkah 2 menampilkan ringkasan (penerima, alamat atau "Ambil di toko", kurir dan ongkir) dengan **Ubah**, lalu pilihan cara bayar tanpa pilihan awal: **QRIS** (hanya bila gambar QRIS toko ada) dan **Transfer <bank>** dari rekening terverifikasi. Pilihan memakai logo asli bila filenya ada (BRI; QRIS dari file resmi ASPI di atas kotak gelap), selalu dengan namanya.
  - **Pesanan baru dibuat saat customer menekan Bayar** dengan cara bayar terpilih; server menolak tanpa pilihan atau dengan cara yang sedang tidak tersedia, dan tidak ada pesanan dibuat. Bila ada produk 2 pcs atau lebih (atau ongkir dikonfirmasi admin), tombolnya tetap **Pesan & minta cek stok** dan cara bayar ikut disimpan.
  - Tombol Back browser dari langkah 2 kembali ke langkah 1. Bila ditolak server, halaman terbuka lagi di langkah yang salah isiannya.
- **Langkah pembayaran** (Owner 2026-11-11). Pesanan dan pembayaran tetap manual lewat WhatsApp; bedanya data sudah lengkap.
  - **Boleh langsung bayar** bila setiap produk hanya 1 pcs dan total sudah final (ongkir otomatis atau ambil di toko): halaman pesanan langsung menampilkan cara bayar yang dipilih saat checkout saja (ORD-32): **QRIS** sebagai gambar yang bisa langsung dipindai (lebar penuh, maksimal 320 px di HP) dengan total dan "Simpan gambar QRIS", atau **Transfer** dengan bank, nomor rekening, nama pemilik, dan tombol salin; lalu tombol **Kirim bukti bayar ke WhatsApp**. Tautan kecil **Ganti metode pembayaran** menyimpan cara lain tanpa membuka WhatsApp selama belum lunas (tidak tampil bila sudah lunas atau dibatalkan). Pesanan lama tanpa pilihan tetap menampilkan pilihan Transfer bank/QRIS. Tidak ada yang otomatis tercatat lunas.
  - **Menunggu admin** bila ada produk 2 pcs atau lebih ("Tersedia" belum menjamin jumlah) atau ongkir dikonfirmasi admin: halaman menampilkan ikon jam "Menunggu admin cek stok"/"menghitung ongkir" dan tombol kirim pesanan ke WhatsApp; cara bayar muncul setelah admin mengonfirmasi.
  - **Link pesanan customer** ikut di pesan WhatsApp ("Cek status pesanan saya") dan bisa disalin di atas halaman pesanan, selain menu Pesanan Saya.
  - **WhatsApp tetap wajib** di kedua kasus. Di admin alurnya tetap Konfirmasi pesanan → Tandai Lunas; kartu konfirmasi menandai "Customer sudah bisa bayar langsung" atau "Perlu cek stok: produk × jumlah".
  - **Rekening tampil langsung**: setiap rekening terverifikasi tampil dengan tanda bank, nomor, nama pemilik, dan tombol salin; total juga bisa disalin. Rekening dikelola Super Admin di halaman Rekening pembayaran.
  - **QRIS statis** di-upload Super Admin di halaman Rekening pembayaran (PNG/JPG/WebP, minimal 300 × 300 piksel); sebelum ada, QRIS tidak ditawarkan di checkout dan tampil "Segera tersedia" di pilihan halaman pesanan lama.
  - QRIS toko sudah di-upload (Owner 2026-11-24). Pesan "Total & Instruksi Pembayaran" yang dikirim staf menautkan gambar QRIS itu; customer tidak perlu minta QRIS lewat chat. QRIS tidak ditampilkan di checkout sebelum pesanan dibuat, karena kode pesanan dan total final baru ada setelahnya.

Keputusan: [ADR-057](../architecture/decisions/ADR-057-checkout-shipping-quotes-biteship.md). Akun dan kunci: [runbook Biteship](../runbooks/BITESHIP.md).

### Member dan gratis ongkir dalam Kota Palu (MEMBER-01, Owner 2026-12-09, saklar `ORDERS_MEMBER_BENEFITS`, kode rilis 2026-12-09, saklar masih mati)

- **Satu member untuk Website dan Qammaris App**, dikenali dari nomor WhatsApp. Member dan tier (Silver, Gold, Platinum, Diamond) dipegang App; Website hanya bertanya ke App. Website tidak punya login member.
- **Gratis ongkir dalam Kota Palu** untuk kurir instan (GoSend, GrabExpress) ke kelurahan di Kota Palu: **Gold dan Platinum** dengan belanja minimal **Rp300.000**, **Diamond** tanpa minimal. Belanja dihitung dari harga produk sesudah potongan, tanpa paperbag dan tanpa ongkir. Batas minimal dibaca dari pengaturan tier di App. **J&T tidak ikut gratis.**
- Tier dikenali dari **nomor HP yang diketik di checkout**. Tidak ada kode lewat WhatsApp (Owner: tanpa WhatsApp otomatis). Website tidak menampilkan nama, poin, atau total belanja member.
- Di checkout tampil harga kurir dicoret, **Gratis**, dan **Benefit Gold** (sesuai tier). Tulisan yang sama ada di halaman pesanan, pesan WhatsApp, dan instruksi pembayaran.
- **Titik antar juga harus di Kota Palu.** Kelurahan Palu dengan titik antar di Sigi atau Donggala membayar ongkir biasa.
- Gratis ongkir terikat nomor HP dan kelurahan saat ongkir dihitung. Kalau salah satunya diganti, customer memilih kurir lagi.
- **Paling banyak 3 nomor HP berbeda per checkout** (Owner 2026-12-12, audit pra-rilis WEB-05). Nomor ke-4 dan seterusnya dihitung seperti bukan member: ongkir biasa, tanpa label tier, tanpa pesan alasan. Nomor yang sudah diperiksa tetap mendapat benefitnya; 0812…, 62812… dan +62 812… dihitung satu nomor. Keterbatasannya: batas ini berlaku **per checkout**. Checkout baru (sesudah pesanan dibuat) mulai dari nol, dan orang yang sengaja membuka sesi baru (jendela samaran, hapus cookie) bisa mencoba 3 nomor lagi. Yang tetap membatasi lintas sesi hanya batas lama per IP pada hitung ongkir: 30 kali per menit dan 300 kali per jam. **Tanpa langkah cek nomor tambahan untuk staf** (Owner: "kan cuma masalah gratis ongkir, bagian dari hospitality kita"). Pesanan yang dibuat staf tidak dibatasi.
- App tidak menjawab, nomor bukan member, atau saklar mati: ongkir seperti biasa. Staf tetap bisa menggratiskan ongkir sendiri.
- **Saklar dinyalakan pada malam pindah kasir** (Owner 2026-12-10), sesudah App menjawab tier di production. Langkahnya di [runbook malam pindah](../runbooks/POS_CUTOVER_MAJOO.md#6-gratis-ongkir-member-member-01).
- Ongkir yang sudah gratis tidak ditagih lagi walau pesanan diubah staf kemudian (aturan "ongkir dikunci").
- **Belanja di Website menambah total belanja tier saja, tanpa poin dan tanpa stamp** (Owner 2026-12-09). Penghitungannya di App dan belum aktif.
  - **Belanja Website yang lama ikut dihitung mundur** (Owner 2026-12-10). App menghitungnya sendiri pada malam pindah kasir dari pesanan Website yang sudah selesai; Website tidak menulis apa-apa. Karena itu nomor HP pesanan yang selesai tetap bisa dibaca App sesudah 30 hari, sedangkan nama dan alamat penerima tetap disembunyikan.
  - Pesanan dihitung untuk **nomor HP di pesanan itu**, nomor yang sama dengan yang tiernya dilihat staf. Kalau nomornya diganti, hitungannya ikut nomor baru.
- **Staf melihat tier** ("Member Gold") di halaman Pelanggan dan di "Data penerima" pesanan. Bukan member, belum bertier, atau App tidak menjawab: tidak tampil apa-apa.
- **Pesanan yang dibuat staf dari chat: ongkir otomatis gratis** (Owner 2026-12-09) bila nomor HP di pesanan adalah member yang tiernya punya gratis ongkir dan belanjanya memenuhi minimal tier. Berlaku untuk **semua kurir, juga luar kota (J&T)**, tanpa perlu kelurahan. Checkout website tetap dengan aturan Kota Palu di atas.
  - Harga kurir otomatis (halaman pesanan staf, Ubah pesanan, link pesanan): tampil **Gratis · Benefit Gold**, pesanan mencatat ongkir Rp0 dan tiernya.
  - Ongkir yang diketik staf dengan "Ditambahkan ke pembayaran customer": tersimpan sebagai **"Gratis ongkir (ditanggung toko)"**, tier tercatat di riwayat pesanan.
  - **Hanya nomor yang dimasukkan staf.** Kalau customer mengisi atau mengganti nomor HP sendiri di link pesanan, pesanan itu tidak lagi gratis otomatis (supaya orang tidak bisa memakai nomor member lain); staf tetap bisa menggratiskan sendiri. Di link, pilihan gratis hanya bisa dikirim dengan nomor HP yang ada di pesanan.
  - Tidak diubah: ongkir yang dibayar customer langsung ke driver, pesanan yang sudah ada pembayarannya, pesanan tanpa nomor HP.
  - Tier dibaca saat ongkir diisi. Produk atau nomor yang diubah sesudahnya tidak otomatis menagih ongkir lagi, dan ongkir yang tidak diisi ulang tidak berubah; staf yang mengubahnya.
- Belum termasuk: memindahkan pelanggan Website lama ke daftar member App (menunggu persetujuan Owner tersendiri).

Keputusan: [ADR-067](../architecture/decisions/ADR-067-member-identity-by-whatsapp-number.md). Kontrak dengan App: [draft](../integrations/MEMBER_BENEFITS_V1_DRAFT.md).

### Pesan kurir instan dari admin lewat Biteship (ORD-14, Owner 2026-11-11, saklar yang sama)

- **Tombol "Pesan kurir sekarang"** muncul di Pengiriman untuk pesanan Pengiriman Dalam Kota yang punya titik antar, setelah lunas dan dipacking, bila toko yang memesan kurir.
- **Titik antar (ORD-20, Owner 2026-11-12):** dari checkout website, atau dipasang customer sendiri di peta pada **link pesanan** (juga untuk pesanan buatan admin), atau link Google Maps berkoordinat yang diisi staf di Link lokasi. Tanpa titik, admin melihat petunjuk "Minta customer memasang titik lewat link pesanan" dan jalur pesan manual tetap ada.
- **Titik antar di pesanan WhatsApp (ORD-23, Owner 2026-11-15):** selama ongkir otomatis (Biteship) aktif, formulir link pesanan **mewajibkan** titik di peta untuk "Pengiriman Dalam Kota", sehingga pesanan WhatsApp bisa dipesankan kurir lewat Biteship seperti pesanan website. Staf juga bisa memasang atau memindah titik dengan peta yang sama di **Data penerima** dan di **Buat pesanan → Isi sekarang** (tersimpan sebagai Link Google Maps berkoordinat). Titik checkout website (yang menentukan ongkir instan) tidak bisa diubah di sini; titik terkunci setelah kurir dipesan. Ambil di toko dan luar kota tidak butuh titik.
- **Tempel Sharelok / koordinat (ORD-24, Owner 2026-11-15):** staf cukup menempel Sharelok dari WhatsApp, link Google Maps, atau koordinat (`-0.8951, 119.8561`) di kolom lokasi Data penerima / Buat pesanan; yang terbaca langsung menjadi titik antar (hanya di area Palu). Link pendek Sharelok dibuka sekali ke Google untuk membaca titiknya; bila tidak terbaca, formulir menolak dengan petunjuk (buka link di Google Maps lalu salin koordinatnya, atau pasang titik di peta) dan link itu tidak disimpan (ORD-28). Kotak cari di peta juga menerima koordinat atau link.
- **Titik antar yang aman (ORD-28, Owner 2026-12-06, sesudah QAM-0073):**
  - **Titik di lokasi toko ditolak.** Titik dalam radius 100 m dari toko (`orders.shipping_quotes.store_pin_radius_metres`) bukan alamat customer, melainkan peta yang belum digeser. Ditolak di Buat pesanan, Data penerima, Ubah pesanan, titik dan formulir di link pesanan, dan setiap hitung ongkir kurir instan; pesan untuk staf: "Titik antar jatuh di lokasi toko. Tempel Sharelok dari customer atau geser peta ke lokasi customer."
  - **Pesanan lama yang masih menyimpan titik di toko tidak bisa dihitung ongkirnya atau dipesankan kurir lewat Biteship** sampai titiknya diperbaiki; Pengiriman menampilkan alasannya. Jalur pesan manual tetap ada.
  - **Di formulir admin, Pengiriman Dalam Kota wajib punya titik antar yang terbaca** sebagai titik di Palu, selama kurir masih bisa dikirim ke titik itu (belum diserahkan, belum ditutup, kurir belum dipesan). Mengoreksi data lain pada pesanan yang sudah diserahkan atau ditutup tidak terhalang titik lama. Formulir link pesanan customer tidak berubah (wajib titik seperti ORD-23).
  - **Kecuali bila customer memesan kurir sendiri** ("Kurir dipesan oleh: Customer", Owner 2026-12-06): toko tidak mengirim driver, jadi di Data penerima dan Ubah pesanan titik antar opsional, dengan keterangan "(opsional, kurir dipesan customer)". Titik yang tetap diisi diperiksa seperti biasa (tidak boleh di toko atau di luar Palu). Begitu diubah kembali ke "Toko", titik wajib lagi, dan kurir Biteship tetap tidak bisa dipesan tanpa titik; bagian Pengiriman menampilkan "Belum ada titik antar" beserta tempat memperbaikinya. Buat pesanan tidak punya pilihan pemesan kurir (pesanan baru selalu mulai dengan toko), jadi di sana titik tetap wajib.
  - **Peta titik antar** (link pesanan, checkout): tombol "Pakai titik ini" belum tersedia selama tengah peta masih di lokasi toko, dengan petunjuk "Peta masih di lokasi toko…"; begitu peta digeser keluar, tombol aktif.
  - **Kotak cari tempat di peta diganti kolom tempel** (Owner 2026-12-06; sejak ORD-30 kolom tempel hanya di kartu staf, peta customer kembali memakai kotak cari Google): link Google Maps dan koordinat dibaca langsung di browser, link Sharelok pendek dibaca server ("Membaca link…"), lalu peta pindah ke titik itu supaya hasilnya terlihat sebelum "Pakai titik ini". Titik di toko atau di luar Palu ditolak dengan pesan yang sama seperti di formulir; link yang tidak terbaca dijelaskan beserta langkah berikutnya. Untuk halaman publik (checkout, link pesanan) pembacaan link dibatasi 10 kali per menit dan 60 kali per jam per alamat IP dan hanya menerima link pendek Google Maps.
  - **Di formulir admin peta ada langsung di kartu "Titik antar"** (Owner 2026-12-06): satu kolom tempel dengan tombol "Cari", peta tepat di bawahnya, lalu baris hasil. Tidak ada tombol "Ubah titik di peta", jendela peta, atau "Pakai titik ini": pin adalah tengah peta, dan titik yang terlihat di peta itulah yang tersimpan bersama formulir. Menempel link atau menekan "Cari" memindahkan peta; menggeser peta mengisi kolom. Peta yang masih di lokasi toko berarti belum ada titik antar. Kartu mengingat titik yang diberikan staf (titik tersimpan, atau tempelan terakhir yang terbaca): bila peta tergeser dari titik itu, baris hasil menyebutnya ("Digeser dari titik yang ditempel; tekan Cari untuk kembali."), dan "Cari" atau Enter mengembalikan kolom dan peta ke titik itu; yang tersimpan tetap isi kolom saat formulir disimpan. Menggulir halaman tidak menggeser pin (roda mouse baru memperbesar peta sesudah peta diklik; di ponsel satu jari menggulir halaman, dua jari menggeser peta). Peta hanya tampil untuk Pengiriman Dalam Kota.
  - **Staf langsung melihat apa yang terbaca:** sesudah menempel Sharelok/koordinat atau menggeser peta, kolom "Titik antar" menampilkan "Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan" dan tautan Cek di Google Maps; Sharelok pendek dibaca saat itu juga. Sebelum "Pesan kurir sekarang", panel Biteship menampilkan alamat tertulis di samping titik antar yang sama. "Sekitar <kecamatan>" adalah pusat kecamatan terdekat, bukan batas wilayah; sistem tidak mencocokkan alamat tertulis dengan titik secara otomatis.
  - Alamat tersimpan pelanggan yang titiknya jatuh di toko tidak ikut disalin ke pesanan dan tidak diingat lagi.
- **Peta Google (ORD-24, Owner 2026-11-15, aktif sejak 2026-12-07):** peta titik antar memakai Google Maps bila `GOOGLE_MAPS_BROWSER_KEY` terisi; tanpa key (atau Google gagal dimuat) tetap memakai peta OpenStreetMap. Owner memilih kuota gratis Google (10.000 per bulan per layanan); key dibatasi ke situs dan diberi batas harian di Google Cloud.
  - **Cari alamat di peta customer (ORD-30, Owner 2026-12-07, card #215):** di jendela peta checkout dan link pesanan ada kotak "Cari alamat atau nama tempat" di atas peta. Saat diketuk muncul baris pertama "Gunakan lokasi saya sekarang" (alur cari lokasi yang sama). Mulai 3 huruf, saran Google (Places API New, Indonesia saja, bahasa Indonesia, diutamakan sekitar tengah peta) muncul sesudah jeda ketik; memilih saran memindah peta ke titik itu (zoom dekat), lalu customer tetap mengecek pin dan menekan "Pakai titik ini". Tidak ketemu: "Alamat belum ketemu, coba nama jalan terdekat."; gagal atau offline: peta tetap bisa digeser. Tanpa key Google tidak ada kotak cari. Hanya Autocomplete dan lokasi tempat yang dipilih yang diminta ke Google (tanpa Geocoding).
  - **Kartu "Titik antar" staf (ORD-30):** kolom tetap menerima Sharelok, link Google Maps, dan koordinat seperti ORD-28. Teks lain (nama tempat) dengan "Cari" atau Enter menampilkan saran Google di bawah kolom (hanya bila key ada); memilih saran memindah peta dan mengisi kolom dengan titik itu. Placeholder kolom "Tempel link atau cari alamat" (tanpa key: "Tempel link atau koordinat"). Ringkasan ongkir di langkah Pembayaran tidak lagi punya tautan "Buka titik antar di Maps"; titik dilihat di kartu Titik antar (peta dan "Cek di Google Maps"). "Sekitar <kecamatan>" hanya disebut bila titik dalam 30 km dari toko.
  - **Cara menerima staf (ORD-30, Owner 2026-12-07):** di Buat pesanan → Data penerima → Isi sekarang, Data penerima, dan Ubah pesanan, "Cara menerima" berupa tiga pilihan besar (Ambil di toko, Pengiriman Dalam Kota, Kirim ke luar kota) dengan nilai yang sama seperti sebelumnya. Selama belum dipilih, grup disorot dengan "Pilih cara menerima dulu. Kolom alamat muncul setelah ini." dan alamat, kode pos, serta kartu Titik antar disembunyikan; "Buat pesanan" berhenti di grup ("Pilih cara menerima pesanan."). Jalur "Customer isi via link" tetap tanpa kewajiban ini. Ambil di toko: tanpa alamat dan peta. Pengiriman Dalam Kota: alamat dan kartu Titik antar (wajib, di area Palu). Kirim ke luar kota: alamat, Daerah pengiriman (ORD-33), dan kartu Titik antar dengan peta, titik **opsional dan boleh di luar area Palu** (tidak dipakai untuk kurir instan). **Daerah pengiriman (ORD-33, Owner 2026-12-07, card #225):** untuk luar kota staf memilih kelurahan dari pencarian yang sama dengan checkout ("Ketik untuk cari daerah pengiriman"), di Buat pesanan, Data penerima, Ubah pesanan, dan alamat tersimpan pelanggan; tidak ada kolom kode pos lagi. Kelurahan wajib; server memeriksanya di tabel kelurahan sendiri dan mengisi kode pos, kecamatan, dan kelurahan dari tabel itu. Pesanan dan alamat luar kota lama tanpa kelurahan tetap bisa dibuka dan disimpan dengan kode posnya selama alamatnya tidak diubah ("Kode pos tercatat: …"). Kelurahan di Kota Palu, Kab. Sigi, atau Kab. Donggala saat Kirim ke luar kota dipilih memunculkan "Daerah ini di sekitar Palu. Ganti ke Pengiriman Dalam Kota?" dengan tombol Ganti, tanpa berganti sendiri. Bila titik dan pilihan tidak cocok dengan area kurir instan (`orders.shipping_quotes.service_area`), muncul pemberitahuan dengan tombol "Ganti" (tidak pernah berganti sendiri): "Titik ini masih di area kurir instan. Ganti ke Pengiriman Dalam Kota?" atau "Titik ini di luar jangkauan kurir instan. Ganti ke Kirim ke luar kota?".
  - **Gaya formulir alamat (Owner 2026-12-07):** checkout, Data penerima/Cara menerima staf, dan kartu Titik antar memakai paling banyak satu ikon kecil per kolom atau pilihan (di dalam kolom, kiri, abu-abu, `aria-hidden`): Nama penerima (orang), Nomor HP (telepon), cari daerah (kaca pembesar), Detail alamat (rumah), Titik antar (pin); tiga pilihan cara menerima memakai toko, skuter, dan truk. Tanpa ikon judul, lencana warna, atau emoji. Label 1–3 kata, placeholder berupa contoh singkat ("Nama lengkap", "08xx xxxx xxxx", "Nama jalan, no. rumah, patokan"), paling banyak satu baris bantuan per kolom, pesan error dan kosong satu kalimat pendek.
  - Customer bisa memasang atau mengubah titik selama kurir belum dipesan; titik harus di Palu dan sekitarnya. Titik dari checkout untuk kurir instan tidak bisa diubah lewat link (ongkirnya dihitung dari titik itu).
  - Link pesanan tetap menawarkan "kirim Sharelok lewat WhatsApp" sebagai pilihan lain; link Sharelok pendek tidak berisi koordinat, jadi belum bisa dipakai untuk pesan kurir.
- Kurir pilihan customer sudah terpilih; staf boleh ganti ke GoSend/GrabExpress yang lain (misalnya driver tidak ditemukan). Ongkir customer tidak berubah.
- **Dibayar dari saldo Biteship (dana Owner).** Saat driver mengambil paket, ongkir kurir tercatat otomatis sebagai "saldo Biteship (Owner)", tanpa memilih uang siapa dan tanpa reimburse.
- **Status berubah sendiri** dari Biteship: Mencari driver → Driver ditemukan → Driver menuju toko → Paket diambil driver (= sudah diserahkan) → Dalam perjalanan → Sudah diterima (= diterima customer). Riwayat menulis "Biteship (otomatis)". Tombol **Perbarui status** membaca ulang dari Biteship kapan saja.
- **Driver tidak ditemukan / dibatalkan kurir** sebelum paket diambil: langkah kurir kembali kosong dan staf bisa memesan ulang. Setelah paket diambil, status bermasalah (ditahan, dikembalikan) hanya dicatat di riwayat; staf mengecek dan mencatat kendala bila perlu.
- **Batalkan kurir** bisa sebelum paket diambil, dengan alasan; saldo dikembalikan Biteship. Selama kurir Biteship masih dipesan, pesanan tidak bisa dibatalkan dan kurir manual tidak bisa dicatat: batalkan kurir Biteship dulu.
- **Hasil pemesanan belum pasti** (Biteship tidak menjawab): staf mencari kode pesanan (misalnya `QAM-0023-1`) di dashboard Biteship dulu, lalu mencentang "Sudah saya cek" sebelum bisa memesan ulang, supaya driver tidak dobel.
- **Customer** melihat kurir, status singkat, nama driver dan plat, serta tombol **Lacak driver** di halaman pesanannya, ditambah "Driver akan menghubungi nomor Anda, 08…" dan tautan **Chat admin toko** bila belum bisa terhubung. Nomor HP driver hanya untuk staf.
- **Kontak tanpa chat aplikasi kurir** (Owner 2026-11-11). Customer tidak perlu aplikasi Gojek/Grab:
  - driver menerima nomor HP customer (penerima), alamat, dan catatan pesanan, lalu menghubungi customer langsung;
  - driver menerima nomor HP admin toko sebagai kontak jemput, dan catatan jemput "Ada kendala? WhatsApp admin toko 08…" (tetap bisa dihubungi walau nomor driver di aplikasi kurir disamarkan);
  - di admin, setelah driver ditemukan: **Chat driver** (WhatsApp berisi kode pesanan, nama dan nomor customer, alamat, catatan, titik antar), **Telepon driver**, dan **Kabari customer + link lacak** (WhatsApp ke customer berisi driver, plat, link lacak, dan link status pesanan). Bila nomor driver ternyata samaran dan WhatsApp tidak tersambung, staf menelepon.
  - Kabar otomatis lewat WhatsApp ("driver sudah dekat") belum dipakai (butuh layanan WhatsApp berbayar).
- **Status kurir Biteship hanya otomatis (Owner 2026-11-11, ditegaskan ORD-28, Owner 2026-12-06):** selama driver Biteship masih memegang pesanan, tidak ada tombol "Sudah diserahkan ke kurir", "Driver sudah ambil paket", atau "Tandai diterima customer", dan server menolak pencatatan manual itu dari admin maupun dari Qammaris App (`409 invalid_transition`). Saat driver mengambil paket, pesanan otomatis tercatat diserahkan; saat paket sampai, tercatat diterima. Bila status terlambat, tekan **Perbarui status**. Customer tetap bisa menekan "Pesanan sudah saya terima" di halamannya. Bila Biteship sendiri mengakhiri antaran sesudah paket diambil (dikembalikan, dibatalkan), tombol manual kembali tersedia. Tombol sementara "Driver sudah ambil paket" (2026-11-12) dicabut: pada QAM-0073 tombol itu membuat pesanan tercatat Selesai padahal driver membatalkan.
- **Jalur manual tetap ada:** "Pesan manual di aplikasi kurir"; setelah kurir manual dicatat, tombol "Sudah diserahkan ke kurir" muncul seperti biasa. Pesanan tanpa titik dari checkout (dibuat staf), J&T, dan ambil di toko tetap seperti sebelumnya.
- **Kartu Pembayaran pesanan website** di admin hanya menampilkan total, cara bayar pilihan customer, dan Tandai Lunas; rekening dan QRIS sudah tampil di halaman pesanan customer. Pesanan buatan staf tetap punya "Salin Total & Instruksi Pembayaran".
- **Halaman customer tidak meminta Sharelok** bila pesanan sudah punya titik lokasi (dari checkout atau diisi staf).

Keputusan: [ADR-058](../architecture/decisions/ADR-058-admin-courier-booking-biteship.md).

### Ubah pesanan (ORD-27, Owner 2026-11-17)

- Staf (Staff Order atau Super Admin) bisa **mengubah pesanan** dari halaman pesanan, tombol **Ubah pesanan** di kartu Produk dipesan: ganti produk (mis. stok habis), ubah jumlah, tambah atau hapus produk, dan ganti cara pengiriman (Ambil di toko / Dalam kota / Luar kota) dengan ongkir otomatis Biteship atau ongkir manual. Berlaku juga setelah dibayar.
- Batas: hanya sebelum barang diserahkan ke kurir/customer, dan tidak selama kurir Biteship masih dipesan (batalkan kurir dulu). Pesanan minimal satu produk; untuk tidak jadi sama sekali, pakai Batalkan pesanan.
- Produk lama tetap dengan harganya saat dipesan; produk baru memakai harga katalog saat diubah. Ongkir yang diketik staf menggantikan harga ongkir dari checkout; titik antar checkout tetap dipakai.
- Produk berubah setelah mulai/selesai packing: pesanan kembali ke **perlu packing ulang**. Hanya pengiriman yang berubah: packing tetap.
- Produk berubah pada pesanan **keep yang stoknya sudah dipisahkan** (ORD-35): tanda "Stok sudah dipisahkan" dilepas. Halaman pesanan menampilkan "Produk berubah: stok keep perlu dipisahkan ulang." di atas sampai staf menekan "Stok sudah saya pisahkan" lagi sesudah memisahkan produk yang baru. Risiko: selama jeda itu App menghitung botol keep kembali di rak, jadi bisa terjual di kasir atau website; staf segera memisahkan ulang. Hanya pengiriman yang berubah: tanda tetap.
- Produk berubah pada pesanan dengan pilihan kurir atau ongkir: pilihan kurir dibuang dan di kotak Ongkir tampil "Produk berubah. Hitung ongkir lagi." (juga bila pilihan itu gratis, Rp0, atau harga kurir yang sudah tersimpan di pesanan), sampai staf mengetik ongkir atau memilih kurir lagi. Kolom ongkir yang tadi diisi pilihan kurir di halaman itu dikosongkan, supaya Rp0 tidak tersimpan tanpa sengaja; ongkir ketikan dan harga kurir yang sudah tersimpan tidak dihapus otomatis.
- Selisih: total baru dibandingkan dengan yang sudah dibayar (dikurangi yang sudah dikembalikan). **Kurang bayar** → pesanan kembali belum lunas dengan sisa yang perlu dibayar (terlihat di admin dan di link customer), lalu staf menandai Lunas seperti biasa. **Lebih bayar** → kotak "Customer lebih bayar Rp X" dengan tombol **Sudah dikembalikan** (lewat transfer/QRIS/tunai, catatan opsional); nominalnya selalu kelebihan bayar itu sendiri.
- Setelah disimpan, staf mendapat pesan WhatsApp siap kirim ke customer: daftar produk baru, pengiriman, total baru, sudah dibayar, dan kurang/lebih bayar, plus link pesanan.
- Riwayat mencatat "mengubah pesanan" dengan produk lama → baru, pengiriman lama → baru, total lama → baru, selisih, dan catatan staf.

### Urutan checkout: alamat dulu, baru pilih pengiriman (ORD-16, diubah ORD-26 Owner 2026-11-16)

- Customer belum tentu tahu toko di Palu, jadi checkout tidak bertanya "dikirim atau ambil" atau "dalam atau luar kota" di awal. Dengan ongkir otomatis aktif, checkout berurutan (ORD-30, Owner 2026-12-07, card #215, meniru alur kliketc.com):
  1. **Alamat pengiriman** (tidak ada bagian "Informasi kontak" terpisah): **Nama penerima**; **Nomor HP** dengan awalan `+62` tampilan (boleh diketik 812…, 08…, 62…, atau +62…; server tetap memvalidasi dan menormalkan); satu kolom **Kelurahan, Kecamatan, Kota, Provinsi, Kode Pos** ("Ketik untuk cari daerah pengiriman") yang membuka layar cari penuh (panel di tengah di desktop), baris seperti "Lere, Palu Barat, Palu, Sulawesi Tengah, 94221", dan pilihan tampil utuh dengan tombol × untuk menghapus; **Detail alamat** (nama jalan, nomor rumah/gedung, lantai/unit, plus patokan); kartu **Pin alamat (opsional)** "Tandai titik alamat untuk menggunakan kurir instan" dengan tombol "Tandai lokasi" yang aktif sesudah daerah dipilih dan hanya tampil untuk daerah dekat toko (Palu, Sigi, Donggala di Sulawesi Tengah); sesudah titik dipasang tampil ringkasan, peta kecil, dan "Ubah titik";
  2. **Pilih pengiriman**, masing-masing dengan harga: Instan GoSend/GrabExpress (setelah titik dipasang), Reguler J&T (dari daerah), dan **Ambil sendiri: Ambil di toko** (alamat toko tertulis, tanpa ongkir, selalu ada);
  3. paperbag dan catatan; ringkasan. Di HP ada bar bawah tetap "Total tagihan Rp…" (diketuk membuka rinciannya) bersama tombol kirim; di desktop ringkasan tetap di kanan. Halaman checkout tanpa menu dan footer situs.
- **Pin alamat wajib di area kurir instan (ORD-30, Owner 2026-12-07):** pengiriman ke kelurahan di **Kota Palu, Kab. Sigi, atau Kab. Donggala (Sulawesi Tengah)** wajib punya pin alamat, untuk semua kurir termasuk J&T. Daftar area ada di config `orders.shipping_quotes.pin_required_areas` dan dicocokkan persis dengan kolom kota dan provinsi tabel kelurahan, sehingga Owner bisa menambah area tanpa mengubah tampilan. Kartu bertuliskan "Pin alamat *" dengan "Tandai titik alamat untuk menggunakan kurir instan"; kirim tanpa pin berhenti di kartu ("Tandai titik alamat di peta.") dan "Tandai lokasi" mendapat fokus; server menolak pesanan yang sama dengan kalimat itu. Ambil di toko tidak pernah butuh pin. Di luar tiga area tidak ada kartu pin (hanya J&T). Pin di dalam kotak layanan (`service_area`): kurir instan dan J&T. Pin di luar kotak itu tetap diterima dan disimpan untuk staf, tanpa pilihan instan (harga instan tetap menolaknya), dengan baris "Di luar jangkauan kurir instan. Pakai J&T." Pin di lokasi toko tetap ditolak. Link pesanan dengan blok alamat yang sama memakai aturan yang sama. Baris Biteship tanpa kelurahan (bila daftar kelurahan tidak cocok) tetap memakai pin opsional seperti sebelumnya.
- **Ambil di toko tidak pernah buntu (ORD-30):** memilihnya tidak menyembunyikan alamat; kotak alamat tetap terlihat, tidak wajib, dengan catatan "Ambil di toko dipilih, jadi alamat boleh dikosongkan."; kurir bisa dipilih lagi kapan saja dan alamat kembali wajib.
- **Daerah = kelurahan (ORD-30):** pencarian memakai tabel kelurahan/desa sendiri (kode Kemendagri + kode pos, sumber di [ADR-064](../architecture/decisions/ADR-064-kelurahan-reference-and-google-place-search.md)), paling banyak 20 hasil, nama yang tepat lebih dulu dan daerah sekitar toko di atas. Saat dipilih, server mencari area Biteship kecamatan + kota itu dengan kode pos yang sama (atau kecamatan + kota yang sama) dan mengingatnya; J&T dihitung ke area itu. Bila tabel kelurahan tidak menemukan apa-apa, hasil Biteship seperti sebelumnya yang ditampilkan.
- Sebelumnya (ORD-16/ORD-19): Metode pengiriman (Dikirim ke alamat / Ambil di toko) ditanya dulu, dan alamat dimulai dari titik antar. ORD-26 sampai ORD-29: data penerima dulu, lalu "Kecamatan atau kota tujuan", dan Ambil di toko menutup kotak alamat.
- **Link pesanan (pesanan buatan admin/WhatsApp) memakai urutan yang sama** (ORD-26): alamat dulu, lalu pilihan pengiriman dengan harga dan potongan yang sama seperti checkout; Ambil di toko tanpa alamat; bila tidak ada harga kurir, "Ongkir dikonfirmasi admin". Harga yang dipilih langsung menjadi ongkir pesanan (sekalian transfer), total final, dan customer bisa langsung membayar. Berlaku selama data customer masih langsung tersimpan (belum dibayar, belum packing, kurir belum dipesan), ongkir belum digratiskan, dan staf belum mengisi ongkir manual; selain itu link tetap seperti sebelumnya (pilih cara menerima + titik antar ORD-23).
- **Staf menghitung ongkir otomatis** (ORD-26 A): di kotak Ongkir pesanan yang diisi staf ada tombol **Hitung ongkir otomatis**: GoSend/GrabExpress ke titik antar, atau J&T ke area Biteship Daerah pengiriman yang sama dengan checkout (ORD-33; ke kode pos hanya untuk pesanan lama tanpa daerah atau kelurahan yang tidak punya area Biteship), dengan potongan yang sama seperti checkout; staf memilih satu dengan **Pakai**. Hanya sebelum ada pembayaran, sebelum kurir dipesan, dan tidak untuk ongkir dari checkout. Riwayat mencatat ongkir lama dan baru. Harga yang dipilih customer di link atau oleh staf boleh dihitung ulang sebelum dibayar; memindah titik antar menghapus harga kurir instan itu supaya dihitung lagi.
- **Langkah pesan driver selalu terlihat** (ORD-26 B): langkah Pengiriman yang belum aktif menulis "Pesan driver Biteship setelah: Titik antar · Lunas · Packing", dengan tanda yang sudah dan kata "belum" untuk yang masih kurang.
- Tidak ada pilihan kurir yang terpilih otomatis; customer memilih sendiri. Jenis pengiriman pesanan mengikuti pilihan itu.
- Ringkasan checkout menulis **Total** (produk + paperbag + ongkir yang dipilih), bukan "Total sementara". Teks keranjang dan checkout dibuat singkat (ORD-18).
- Kecamatan dan kode pos pesanan diisi dari tujuan (terisi dari titik atau dicari), untuk kurir instan maupun J&T.
- **Kecamatan dari titik (ORD-19, Owner 2026-11-12, hanya Palu dan sekitarnya):**
  - OpenStreetMap dan pusat kecamatan terdekat sepakat: kecamatan itu terisi otomatis dan harga Instan + Reguler langsung muncul;
  - tidak sepakat (misalnya Balaroa terbaca Ulujadi): customer mengetuk salah satu dari dua kecamatan;
  - OpenStreetMap tidak menjawab: pusat kecamatan terdekat (paling jauh 5 km); di Sigi/Donggala: kecamatan dari OpenStreetMap;
  - tidak terbaca sama sekali: customer diminta mencari kecamatan;
  - customer selalu bisa mengganti kecamatan lewat kolom pencarian. Kirim ke luar Palu tetap lewat pencarian, tanpa titik.
  - Sejak ORD-26 kecamatan dipilih lebih dulu. Sejak ORD-30 (kelurahan dipilih dulu) titik tidak lagi mengganti daerah; bila titik tampak di kecamatan lain, customer hanya diberi peringatan dan tombol cari kelurahan di kecamatan itu.
- **Pencarian kecamatan/kota (ORD-17, diperbaiki ORD-18):**
  - membuka layar pencarian penuh di HP (panel di tengah di desktop), setinggi area di atas keyboard, tanpa daftar Palu di awal;
  - menampilkan semua hasil Biteship (paling banyak 10) dalam daftar yang bisa di-scroll; bila 10 hasil, ada saran mengetik lebih lengkap;
  - tombol Search/Enter di keyboard hanya mencari dan menutup keyboard; customer selalu mengetuk sendiri hasilnya;
  - hasil pencarian disimpan 30 hari; area yang pernah dicari tetap bisa dihitung ongkirnya.
- **Ongkir gagal dihitung:** sambungan ke Biteship yang putus dicoba ulang sekali otomatis (hanya cek harga dan pencarian, tidak pernah pemesanan kurir). Bila tetap gagal, customer melihat tombol "Hitung ulang ongkir" di samping pilihan "Ongkir dikonfirmasi admin".
- **Titik antar:** sesudah dipilih tampil peta kecil.
- **Titik vs kecamatan:** bila customer mengganti kecamatan sendiri dan titik tampak berada di kecamatan lain (OpenStreetMap dan pusat kecamatan terdekat sama-sama menunjuk kecamatan lain), customer diberi peringatan dan tombol ganti kecamatan. Kecamatan tidak diganti otomatis. Ongkir instan selalu dari titik.

### Logo kurir dan bank, batal otomatis bila belum dibayar (ORD-15, Owner 2026-11-11)

- **Logo:** checkout menampilkan logo Gojek dan Grab di samping "Kurir instan", logo J&T di samping "J&T", dan logo kurir di setiap pilihan harga. Rekening BRI memakai logo BRI asli; bank lain tetap tanda warna. File logo dari Wikimedia Commons (public domain).
- **Batal otomatis 48 jam:** pesanan (website maupun buatan admin) yang sudah bisa dibayar tetapi **belum menerima uang sama sekali** dibatalkan otomatis 48 jam setelah pertama kali bisa dibayar:
  - bisa dibayar berarti total sudah final, dan pesanan sudah dikonfirmasi atau pesanan website boleh langsung bayar;
  - pesanan yang **sedang Keep**, sudah ada **pembayaran sebagian**, atau sudah diserahkan tidak pernah dibatalkan otomatis.
- Customer melihat "Bayar sebelum (hari, tanggal, jam WITA). Lewat dari itu, pesanan dibatalkan otomatis." Staf melihat "Batal otomatis bila belum dibayar sampai …" di kartu Konfirmasi/Pembayaran. Riwayat menulis "Sistem (otomatis)".
- Pesanan yang sudah menunggu bayar saat fitur ini dirilis mendapat 48 jam dihitung dari rilis. Saklar `ORDERS_UNPAID_CANCEL_HOURS` (0 = mati).

### Status pesanan terpisah (ORD-02c, branch review)

- Pembayaran, persiapan, kurir/J&T, penyerahan, dan diterima dicatat sebagai status terpisah.
- Pesanan **selesai** bila sudah diserahkan, Lunas, tanpa kendala terbuka, dan tanpa refund terbuka.
- Talangan/reimburse staf yang belum diganti **tidak** menahan status selesai, tetapi tetap tampil sebagai kewajiban terbuka (keputusan Owner R8).
- **Refund tidak pernah diasumsikan** (koreksi Owner 2026-10-09):
  - Pembatalan setelah Lunas tidak otomatis berarti ada utang refund.
  - Super Admin menetapkan nominal yang harus dikembalikan (boleh 0, wajib alasan).
  - Setiap pengembalian dicatat. Refund sebagian maupun penuh didukung.
  - Pesanan tampil sebagai **refund belum selesai** hanya selama masih ada sisa yang benar-benar terutang.
- **Pesanan ORD-01 yang dibatalkan setelah Lunas** ditandai **perlu rekonsiliasi**, karena riwayat refund-nya tidak tercatat. Super Admin mengisi nominal diterima, nominal yang harus dikembalikan, dan yang sudah dikembalikan. Bila belum diketahui, tanda tetap ada.
- Catatan pembayaran/refund tidak pernah diubah atau dihapus. Salah catat dibatalkan dengan entri pembatalan beralasan.
- Keputusan refund, pembayaran refund, pembatalan entri, dan rekonsiliasi oleh **Super Admin atau Staff Order** (ORD-27, Owner 2026-11-17), dan semuanya tercatat di riwayat pesanan.
- Packing baru dianggap selesai bila **setiap barang dikonfirmasi dengan jumlah persis sesuai pesanan**. Barang kurang dicatat sebagai **kendala stok**, bukan packing.
- J&T: minta pickup, QR tersedia, dan dipickup adalah langkah terpisah. Saat dipickup, pesanan otomatis tercatat diserahkan ke J&T. Resi boleh ditambahkan kapan saja.
- Kendala terbuka menahan status selesai. Kendala hanya bisa ditutup oleh pembukanya atau Owner/Super Admin.
- Pesanan yang **sudah ada pembayaran** (walau sebagian) hanya bisa dibatalkan Super Admin. Saat membatalkan, ia wajib menetapkan nominal yang dikembalikan (boleh 0).
- **Pelanggan langganan:**
  - ORD-05 (Owner 2026-10-21): pesanan dengan nama dan nomor WhatsApp yang valid otomatis tersimpan sebagai pelanggan. **Nomor yang sama = pelanggan yang sama**, walau namanya ditulis beda. Staf tetap bisa memindahkan pesanan ke pelanggan lain (misalnya anggota keluarga dengan nomor yang sama) dari halaman pesanan.
  - Alamat pengiriman otomatis tersimpan saat pesanan **diserahkan ke kurir/J&T** (alamatnya terbukti benar); alamat yang persis sama tidak disimpan dua kali. Alamat dipakai ulang dengan memilihnya, lalu disalin ke pesanan; mengubah pesanan tidak mengubah alamat tersimpan.
  - Alamat diarsipkan, tidak dihapus, dan tidak bisa diganti setelah pesanan diserahkan.
  - ORD-31 (Owner 2026-12-07): **staf boleh mengubah alamat tersimpan** (nama alamat, dalam/luar kota, alamat, Daerah pengiriman untuk luar kota sejak ORD-33, titik antar) dari halaman pelanggan. **Pesanan lama tidak ikut berubah**: setiap pesanan menyimpan salinan alamatnya sendiri; perubahan hanya berlaku saat alamat itu dipilih lagi untuk pesanan berikutnya. Alamat yang sudah diarsipkan tidak bisa diubah. Siapa yang terakhir mengubah dan kapan dicatat di alamat itu.
- **Menu Pelanggan (ORD-05):** Super Admin dan Staff Order melihat daftar pelanggan (nama, nomor WhatsApp, jumlah dan tanggal pesanan terakhir), mencari dengan nama/nomor, membuka riwayat pesanan dan alamat tersimpan, mengubah nama/catatan, serta mengubah dan mengarsipkan alamat (ORD-31).
- **Hapus data pelanggan (ORD-05):** hanya Super Admin, hanya atas permintaan, tidak pernah otomatis. Nama, nomor, alamat, dan catatan dikosongkan di pelanggan dan semua pesanannya (termasuk salinan yang terkirim ke Qammaris App lewat revisi baru); kode pesanan, barang, dan catatan uang tetap ada. Ditolak selama masih ada pesanan yang berjalan. Nomor yang sama boleh memesan lagi dan menjadi pelanggan baru.
- **Keep (D9):**
  - Default 24 jam (1–168 jam), boleh belum dibayar.
  - Staf mengonfirmasi manual bahwa stok sudah dipisahkan.
  - Lewat batas waktu, keep ditandai **perlu tindakan** dan tidak pernah dibatalkan otomatis.
  - Keep berakhir sendiri saat pesanan Lunas atau diserahkan, dan dilepas bila pesanan dibatalkan.
- **Penyesuaian harga:**
  - ADM-04 (Owner 2026-10-21): jenis **Poin member** = potongan rupiah tetap dari poin yang dipakai customer; tidak perlu alasan (tercatat "Poin member").
  - Owner 2026-10-17 (ADM-01): siapa pun dengan akses pesanan (termasuk Staff Order) menerapkan potongan/tambahan langsung, dengan alasan, tanpa persetujuan Super Admin. Total langsung berubah; siapa yang menerapkan tercatat di Riwayat. Total tidak boleh di bawah 0.
  - Pengajuan lama yang masih menunggu tetap diputuskan Super Admin.
  - **Sesudah barang diserahkan atau kurir Biteship dipesan, tagihan tidak bisa naik** (audit pra-rilis 12 Des, #250): tidak ada Tambahan, Ubah pesanan, tambah paperbag, ongkir naik, atau persetujuan permintaan yang menaikkan total, juga untuk Super Admin. Tagihan yang naik membuat pesanan Belum bayar, padahal sesudah serah terima tidak ada langkah Pembayaran lagi. Potongan, Poin member, dan perubahan yang tidak menaikkan total tetap bisa.
  - Pesanan yang sudah menerima uang lalu tagihannya jadi 0 (semua barang rusak: Potongan penuh lalu **Sudah dikembalikan**) tetap Lunas, jadi bisa Selesai sesudah kendala ditutup. Pesanan yang belum pernah dibayar tetap Belum bayar walau totalnya 0.
  - Bila customer jadi **lebih bayar**, hal itu ditampilkan. Sejak ORD-27 staf mencatat pengembaliannya langsung ("Sudah dikembalikan"), tanpa keputusan refund terpisah.
- **Permintaan perubahan customer:**
  - Customer mengubah data langsung hanya selama belum Lunas dan packing belum dimulai. Setelah itu perubahan menjadi permintaan yang ditinjau admin.
  - Staff Order menyetujui perubahan penerima/alamat sampai diserahkan. Perubahan cara pengiriman (bisa mengubah biaya) hanya oleh Super Admin, dan tidak bisa bila kurir/J&T sudah diminta.
- Peralihan ke model status baru terjadi per pesanan saat dibuat. Pesanan lama menyelesaikan alurnya sendiri; dua alur tidak pernah mengubah satu pesanan yang sama.

### Aplikasi Qammaris Admin di HP toko (ORD-02b, branch review)

- Admin bisa dipasang sebagai aplikasi "Qammaris Admin" dan dibuka dari `/admin/login`. Website publik adalah aplikasi terpisah (PWA-01, di bawah).
- Data pesanan dan customer **tidak disimpan di HP**. Setiap halaman admin diambil langsung dari server; tanpa internet hanya muncul halaman "Tidak ada koneksi".
- Perubahan hanya bisa dikirim saat online. Satu formulir Buat pesanan menghasilkan paling banyak satu pesanan, walaupun tombol ditekan dua kali atau dikirim ulang.
- **Buat pesanan dua langkah (ORD-29, kartu #211, Owner 2026-12-06, belum rilis):** langkah 1 produk dan pelanggan, langkah 2 data penerima; tetap satu formulir dan satu kali kirim, dan "Selanjutnya" baru jalan bila sudah ada produk.
  - **Minta data ke customer:** pesan WhatsApp siap kirim yang singkat, satu baris berlabel per data (Ambil di toko: nama dan nomor; Dalam Kota: nama, nomor, alamat, lalu satu kalimat meminta customer sekalian mengirim Sharelok, tanpa petunjuk cara membuatnya; Luar Kota: nama, nomor, alamat, kode pos). Menyalin pesan atau membuka WhatsApp **tidak dicatat** di pesanan dan bukan bukti pesan terkirim. Jawaban customer diketik staf sendiri ke kolomnya.
- HP toko dipakai bersama:
  - nama akun yang sedang masuk selalu terlihat;
  - **Keluar** selalu tersedia;
  - setelah keluar, tombol Kembali tidak menampilkan halaman admin lagi.
- [ADR-050](../architecture/decisions/ADR-050-admin-pwa.md).

### Aplikasi website Qammaris Perfumes (PWA-01, branch review, saklar `PUBLIC_PWA_ENABLED`)

- Pengunjung bisa memasang website sebagai aplikasi "Qammaris Perfumes" (ikon logo hitam di atas krem). Aplikasi ini terpisah dari "Qammaris Admin".
- Katalog, keranjang, checkout, status pesanan, dan Pesanan Saya **selalu diambil langsung dari server**; data pesanan dan penerima tidak disimpan oleh aplikasi.
- Tanpa internet hanya muncul halaman "Tidak ada koneksi". Pesanan tidak bisa dikirim, diantrikan, atau dikirim ulang otomatis saat offline.
- Tidak ada notifikasi atau permintaan izin notifikasi.
- Saklar mati (default): website tampil seperti sebelumnya dan aplikasi yang sudah terpasang melepas dirinya sendiri tanpa menghapus login admin, keranjang, atau Pesanan Saya.
- [ADR-047](../architecture/decisions/ADR-047-public-website-pwa.md).

## UI, akses, dan batas program

## Journal — implemented; production agent activation separate

BLOG-05 installed via approved PR31 release2026-10-08 ([evidence](../verification/blog-06/README.md)): identitas mesin Sanctum terpisah dari admin/feed; token hash, ability terbatas dan kedaluwarsa 90 hari. Agent hanya membaca/menulis draft miliknya; tayang/jadwal/arsip/aktor lain ditolak, termasuk setelah lock dan saat replay. Owner memberi/mencabut akses per draft di admin. Harga/stok/katalog/taxonomy tidak ditulis agent. Input publication/actor/unknown ditolak; PATCH membutuhkan revision dan mempertahankan field yang tidak dikirim. Foto melalui upload file milik draft dan marker ID, bukan fetch/hotlink arbitrer; HTML legacy yang tidak dikirim tetap dipertahankan. Create/upload memakai Idempotency-Key, pointer/revision replay atomik dengan mutasi/audit; key/body/token raw tidak disimpan. Audit membedakan admin/machine dan hash isi. API tetap default OFF untuk environment baru. Owner mengizinkan aktivasi produksi dan token lokal2026-10-08; satu actor/token lokal aktif dengan hak draft-only ([bukti](../verification/journal-activation/README.md)). [ADR-036](../architecture/decisions/ADR-036-journal-draft-automation.md), [kontrak](../api/JOURNAL_AUTOMATION.md).

Program [Qammaris Journal](../planning/QAMMARIS_JOURNAL.md) disetujui terpisah dari P9. Nama tampilan Journal, URL `/blog/...`/ID/slug/konten/author/media existing dipertahankan. Editor visual + HTML dengan sanitasi server; admin boleh langsung memperbarui artikel tayang. API agent draft-only milik actor, tanpa hak publish atau perubahan katalog, kode/schema sudah terpasang pada produksi BLOG-05; kredensial produksi belum diaktifkan.

BLOG-01 implemented: penggantian gambar simpan → verifikasi → ubah referensi → pertahankan gambar lama; arsip bukan hapus, pulihkan sebagai draft. Konflik revision tidak menimpa perubahan sesi lain, no-op/view count tidak mengubah revision/waktu editorial. Upload JPEG/PNG/WebP max5MB/max6000px per sisi lewat Laravel disk (default public/blog). Default author baru Qammaris Editorial, author lama tidak diubah massal. Audit admin artikel dalam transaksi mutasi, field allowlisted dan hash isi/key gambar, tanpa body/request/token/URL; tidak ada purge/backfill otomatis. Rilis/migrasi MySQL terverifikasi dalam BLOG-06; lihat batas evidence. [ADR-032](../architecture/decisions/ADR-032-blog-write-foundation.md).

BLOG-02 mengimplementasikan draft belum lengkap; publish/jadwal baru membutuhkan judul, kategori aktif, ringkasan, teks bermakna, author, gambar utama dan alt. Artikel yang sudah published/scheduled tidak otomatis diturunkan karena metadata gambar baru; setelah menjadi draft/arsip, publish berikutnya memenuhi guard baru. Excerpt/ringkasan dan subtitle/pengantar terpisah. Empat kategori existing/URL tidak diubah atau dibackfill; taxonomy/tag baru dikelola Owner melalui tambah dan status aktif, tanpa rename/delete. Read time minimum1menit/200kata. Preview admin tidak menyimpan artikel/file atau menambah view count. Editor visual/HTML memelihara sumber sampai perubahan nyata, sanitasi server tetap wajib. Marker produk hanya ID tervalidasi; nama/tautan mengikuti katalog publik, isi harga/stock dari marker kiriman dibuang. Kartu lengkap/harga/status, media resize, SEO lengkap dan API disediakan BLOG-03–05. Harga/stok dalam body lama tidak diubah otomatis; pemeriksaan editorial existing menjadi penerimaan BLOG-06. [ADR-033](../architecture/decisions/ADR-033-blog-editorial-cms.md).

BLOG-03 implemented: nama publik Qammaris Journal, URL lama tetap. Search memprioritaskan judul/ringkasan/tag aktif/nama produk dan brand terkait yang layak publik; typo hanya metadata, isi artikel berupa frasa tepat sekunder. Daftar isi muncul setelah tiga H2 nonempty; anchor unik/tabel contained dibuat saat render tanpa rewrite body. Share memakai URL bersih, tidak mengirim pesan otomatis. View count tetap internal dan tidak tampil publik.

SEO/canonical/OG tersimpan lewat write/revision/audit existing. Canonical/OG image override hanya HTTPS valid tanpa credential/fragment; gambar override metadata saja, tidak diunduh. Fallback gambar sosial adalah gambar utama. Index/follow tidak mengubah visibility; sitemap hanya artikel tayang indexable dan self-canonical. Lastmod editorial, fallback tanggal publish untuk waktu editorial legacy null, bukan view count. Cache berakhir pada jadwal terdekat dan diperbarui setelah edit. SEO-only edit tidak mengubah waktu editorial. Schema mencerminkan fakta terlihat, tidak menjamin indexing/rich results. Kartu produk lengkap/media/API tetap BLOG-04/05, bukan tahap ini. [ADR-034](../architecture/decisions/ADR-034-public-journal-search-seo.md).

BLOG-04 menambahkan media milik artikel, metadata hak pakai, checksum original, resize WebP tanpa upscale dan crop16:9/4:3/1:1 dengan titik fokus. Original/crop lama dipertahankan; arsip media tidak menghapus file dan gambar utama harus diganti dahulu. Batas5MB/6000px/12MP/kapasitas memori; GD/WebP tidak aktif memakai original dengan peringatan. Komponen gambar/galeri2–8/callout/CTA/YouTube/artikel hanya marker tervalidasi, bukan iframe/script bebas. Pilihan berurutan maksimal12produk/3artikel/12FAQ/20referensi; maksimal50komponen isi. Kartu membaca harga/ukuran/status/gambar/tautan katalog saat render, tanpa perubahan katalog. Draft/hidden/arsip tidak direkomendasikan; Habis tetap boleh. FAQ/referensi teks biasa/HTTPS. Publik dan preview memakai renderer yang sama; media/relasi editorial mengubah revision/waktu dan audit hash, no-op tidak. Tidak ada konversi massal artikel/foto; rilis kode tidak mengaktifkan kredensial API. [ADR-035](../architecture/decisions/ADR-035-journal-media-and-components.md), [panduan media](../runbooks/JOURNAL_MEDIA.md).

## UI, akses, dan batas program (current)

- Mobile-first, premium cream/charcoal/gold dengan whitespace; jangan memperluas focused task menjadi redesign/SPA/framework atau dependency baru.
- Hover hanya `(hover: hover) and (pointer: fine)`, tanpa scale/translate/resizing/reveal action; kartu/menu langsung tampil tanpa stagger. Touch memakai active, manipulation, transparent tap highlight; navigasi click/native link, bukan awal gesture scroll.
- Feedback pending langsung, reset pageshow/history. Destination skeleton menjaga native Blade navigation/query; bukan fetch/swap router. Invalid/prevented/external/new-tab/download tidak dipaksa loading. Recovery tidak replay POST; reduced motion tetap mendapat feedback.
- Loading/empty/validation/error/success/disabled/retry jelas; keyboard/focus/label/contrast wajib. Admin kembali ke context daftar valid setelah edit/cancel. UI evidence mobile+desktop dan genuine touch/Safari harus dibedakan.
- Waiver touch PR4/PR5 hanya release tersebut; bukan gate waiver permanen. Batas P9 masih [terbuka](../verification/p9-01/README.md).
- Session admin dan automation identity terpisah; credential minimal/revocable, tidak memakai akun/password karyawan/admin untuk machine client. Journal draft API sudah diimplementasikan/default OFF; katalog/order/payment machine-write API tidak disediakan program Journal.
- Scope destructive production, perubahan credential/permission, publikasi/deployment dan keputusan material memerlukan arahan sesuai [AGENTS](../../AGENTS.md). Waiver backup legacy 2026-10-06 hanya cutover itu, bukan izin destructive work berikutnya.

## About — Owner-approved store identity (2026-10-08)

- Qammaris is an experience store: every in-store product has a tester; staff help recommend according to preferences/needs. The store welcomes exploration and discussion, serving customers wholeheartedly. These are Owner-approved claims, not derived from review examples.
- Founder story is based on the two first-party LinkedIn posts signed Husein; Jakarta university/fragrance exploration, difficulty trying before buying on return to Palu, then design/renovation/store experience. Owner subsequently confirmed (2026-10-08) that the journey begins in2024 and the store opened February2026. Intermediate design/build steps remain a named sequence without invented exact dates; current-store images illustrate the concept, not a dated2024 photo archive.
- Nine Owner-supplied store/build/design/tester assets may be published. Keep original files; deploy optimized responsive derivatives through GitHub as curated site assets, independent of product/blog uploaded storage.
- Google rating is a dated observation, not automatically live. Reviewer name/excerpt/stars require verified source; no fabricated demo testimonials/count or self-serving review structured data.
- Public hours: Saturday–Thursday09:00–21:00WITA, Fridayclosed. Owner is authority where Google Maps differs; Google account editing is outside this implementation.
- Instagram Reel is opt-in click-to-load, portrait and always offers a direct source link. No dependency on video availability for reading/using About. Existing publicURL`/store/about` remains.

Implementation/release status: [ABOUT-01](../planning/BACKLOG.md), [provenance](../verification/about-experience/source-notes.md).

Owner About presentation correction2026-10-09 (ABOUT-04): replace Hero10 with actual ravikatiyar162/hero-section-2 and match its nested stagger/20px fade-up plus1200ms circOut diagonal reveal. Keep one previously supplied storefront photo and real Qammaris logo/contact/address; cream/charcoal/gold, plain copy, touch-safe native navigation and reduced-motion/no-JS. Other About sections/facts/hours/source media remain; no stock imagery or framework migration from the pasted setup prompt. [Current source/motion mapping](../verification/about-split-hero/README.md); previous Hero10/cinematic evidence retained as history. No business/order/catalog/database rule change.
## Optional visitor city statistics (Owner, 2026-10-12)

Owner approved GA4 city statistics for public discovery pages. Visitors may allow or skip Google Analytics and change the choice later. Do not collect customer/order/payment identities, private bearer links, checkout/form data or Admin activity. City reports describe approximate network location of consenting visitors, not verified customer location. Advertising personalization and automatic enhanced measurement remain off; Search Console remains the source of Google search keywords. See [analytics runbook](../runbooks/ANALYTICS.md).
