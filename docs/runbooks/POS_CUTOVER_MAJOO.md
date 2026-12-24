# Malam pindah ke Qammaris POS — lepas Majoo dari pembayaran Website (POS-02)

Keputusan Owner 2026-12-02: setelah malam pindah, pesanan Website yang sudah dibayar **cukup ditandai Lunas di Website** dan **tidak dicatat di POS**. Sampai malam itu, staf tetap mencatat di Majoo seperti sekarang. [ADR-063](../architecture/decisions/ADR-063-majoo-switch-removed-after-cutover.md).

## Sudah dijalankan

- **Malam 12–13 Des 2026:** data toko dipindah ke Qammaris POS (pengerjaan App). Toko mulai berjualan di POS sehari dua hari sesudahnya, atas keputusan Owner.
- **Saklar Majoo (langkah 2):** dimatikan di `.env` produksi pada masa pindah; jam pastinya tidak tercatat. Cek tanpa menampilkan `.env`: `php artisan config:show orders.majoo_cashier` harus `false`. Sejak W10 (PR #292, 2026-12-19) bawaannya juga `false`.
- **Gratis ongkir member (bagian 6):** `ORDERS_MEMBER_BENEFITS=true` sejak 2026-12-12 18:54 UTC; dicek 2026-12-13 di admin Pelanggan ("Member Platinum"). Belum: satu checkout dari HP asli dengan nomor member.
- **POS-04** (hapus saklar dan kode Majoo) belum dikerjakan; butuh izin tersendiri.

Path di server: `root=/home/u429527638/domains/qammarisparfum.id`, `shared=$root/shared/qammaris-website` (`.env` di `shared` di-symlink ke `current/.env`).

## 1. Sebelum malam pindah

1. PR saklar Majoo (`lepas-majoo`) sudah di-merge dan dirilis atas izin Owner. Sebelum malam pindah, tanpa baris `ORDERS_MAJOO_CASHIER` saklarnya **nyala** (default saat itu). Sejak W10 (2026-12-19) default-nya **mati**: tanpa baris, centang Majoo tidak muncul.
2. Cek tanpa menampilkan isi `.env`: `grep -c '^ORDERS_MAJOO_CASHIER=' "$shared/.env"` harus `0` (belum ada baris), atau baris yang ada bernilai `true`.
3. Beri tahu Staff Order: mulai malam pindah, centang "Sudah dicatat di kasir (Majoo)" hilang dan pesanan Website tidak diinput ke POS.

## 2. Malam pindah (setelah toko tutup, setelah POS aktif)

Pilih salah satu cara. Keduanya hanya menambah satu baris di `.env`; tidak ada rilis, migrasi, atau perubahan data.

**A. Dengan SSH** (dari `$root/current`):

```bash
cp "$shared/.env" "$shared/.env.bak-$(date +%Y%m%d)-pos"     # cadangan
grep -c '^ORDERS_MAJOO_CASHIER=' "$shared/.env"              # 0 → tambah baris; 1 → ubah baris itu jadi false
printf 'ORDERS_MAJOO_CASHIER=false\n' >> "$shared/.env"       # hanya bila hasil di atas 0
php artisan config:cache
php artisan config:show orders.majoo_cashier                 # harus: false
```

**B. Tanpa SSH** (hPanel → File Manager, seperti rilis ORD-13/14): buka `domains/qammarisparfum.id/shared/qammaris-website/.env`, simpan salinan dulu, tambahkan baris `ORDERS_MAJOO_CASHIER=false` (atau ubah baris yang ada), simpan. Konfigurasi Laravel di-cache, jadi baris baru baru terbaca setelah `php artisan config:cache` atau rilis berikutnya: minta agen me-merge perubahan dokumen kecil ke `main` (CI menjalankan `config:cache` saat deploy), lalu lanjut ke langkah 3.

## 3. Cek (dari HP atau laptop toko, tanpa membuat pesanan)

1. Admin → Pesanan → buka satu pesanan yang **belum dibayar** dan totalnya sudah final → kartu **Pembayaran** → **Tandai Lunas**: dialog hanya berisi "Bukti pembayaran sudah dicek"; tidak ada tulisan Majoo. Tekan **Batal** (jangan simpan).
2. Buka satu pesanan lama yang sudah Lunas dengan Majoo: riwayat pembayarannya tetap menulis "Majoo" (riwayat tidak diubah).
3. Pesanan Website pertama yang dibayar setelah malam pindah: Tandai Lunas berhasil tanpa centang Majoo, dan stoknya berkurang di Qammaris App (App membaca `recorded_in_majoo = false`).

## 4. Batal / kembali

Ubah atau tambahkan baris `ORDERS_MAJOO_CASHIER=true` (sejak W10 menghapus baris **tidak** lagi menyalakan saklar), lalu `php artisan config:cache` (atau rilis berikutnya). Centang Majoo muncul lagi. Tidak ada data yang perlu dipulihkan: saklar hanya mengubah tampilan dan aturan Tandai Lunas.

## 5. Sesudahnya

Sekitar 1–2 minggu setelah malam pindah, POS-04 menghapus saklar dan kode lama. `payment.recorded_in_majoo` di Order API baru dihapus bersama App.

## 6. Gratis ongkir member (MEMBER-01)

Keputusan Owner 2026-12-10: gratis ongkir member dinyalakan pada malam pindah, dan belanja Website yang lama ikut dihitung untuk tier. Kodenya sudah rilis dengan saklar mati (PR #231 sampai #234, dan PR #236 supaya App bisa membaca pesanan lama). Malam itu hanya menambah satu baris di `.env`; tidak ada rilis, migrasi, atau perubahan data di Website. [ADR-067](../architecture/decisions/ADR-067-member-identity-by-whatsapp-number.md).

### Sebelum dinyalakan

1. Dari pengerjaan App: `POST /members/benefits` sudah menjawab di production, dan member sudah ada di App.
2. PR #236 sudah rilis (tanpa itu pesanan yang selesai lebih dari 30 hari lalu tidak terbaca nomornya dan tidak terhitung). Dari pengerjaan App: belanja Website yang lama sudah dihitung, yaitu **Langkah 8b bagian 1** di panduan malam pindah App (skrip `tier-website-backfill`, App PR #330) sudah dijalankan dengan `--apply`. Urutannya di App: uji tanpa menulis dulu, jumlah member yang berubah ditunjukkan ke Owner, `--apply` hanya atas OK Owner, dan semuanya **sebelum** "Mulai program tier" supaya member yang naik karena belanja lama tidak mendapat hadiah naik tier. Skrip itu membaca Order API Website (sekitar 60 permintaan per menit; batas Website 120 per menit), melewati pesanan yang sudah dicatat di Majoo, dan hanya menyimpan member App. Website tidak menulis apa-apa.
3. Sambungan ke App sudah terpasang di Website (dipakai sinkron produk yang sudah jalan): `php artisan tinker --execute="var_dump(app(App\\Services\\QammarisAppClient::class)->configured());"` harus `bool(true)`. Perintah ini tidak menampilkan kunci.
4. Langkah 2 dan 3 di atas (Majoo) sudah selesai.

### Menyalakan

Sama seperti langkah 2, dengan baris `ORDERS_MEMBER_BENEFITS=true`.

```bash
cp "$shared/.env" "$shared/.env.bak-$(date +%Y%m%d)-member"     # cadangan
grep -c '^ORDERS_MEMBER_BENEFITS=' "$shared/.env"               # 0 → tambah baris; 1 → ubah baris itu jadi true
printf 'ORDERS_MEMBER_BENEFITS=true\n' >> "$shared/.env"        # hanya bila hasil di atas 0
php artisan config:cache
php artisan config:show orders.member_benefits.enabled          # harus: true
```

Tanpa SSH: cara B di langkah 2, dengan baris `ORDERS_MEMBER_BENEFITS=true`.

### Cek (tanpa membuat pesanan)

Pakai satu nomor yang di App sudah Gold atau lebih, dan satu nomor yang bukan member. Satu checkout hanya memeriksa 3 nomor berbeda (nomor ke-4 selalu ongkir biasa); untuk menguji nomor lain, buka jendela samaran baru. Di checkout berhenti di langkah pertama (form alamat dan kurir): harga ongkir sudah tampil di sana. Jangan menekan **Pilih pembayaran**, **Bayar**, **Pesan & minta cek stok**, atau **Lanjut ke pembayaran**.

1. Admin → Pelanggan → buka pelanggan dengan nomor member itu: tampil "Member Gold" (sesuai tiernya).
2. Checkout di HP: keranjang Rp300.000 atau lebih, daerah di Kota Palu, titik antar di Kota Palu, nomor member: GoSend atau GrabExpress tampil harga dicoret, **Gratis**, **Benefit Gold**.
3. Ganti ke nomor bukan member: ongkir kembali seperti biasa.
4. Keranjang di bawah Rp300.000 dengan nomor member Gold: ongkir seperti biasa.

### Batal / kembali

Ubah baris menjadi `ORDERS_MEMBER_BENEFITS=false` (atau hapus barisnya), lalu `php artisan config:cache`. Ongkir kembali seperti biasa untuk pesanan baru. Pesanan yang ongkirnya sudah tersimpan gratis tetap gratis; ongkir yang dihitung ulang sesudah saklar mati dihitung seperti biasa. Tidak ada data yang perlu dipulihkan.

## 7. Poin & voucher member di pesanan (MEMBER-02 langkah 4)

Keputusan Owner 2026-12-13: pesanan yang dibuat staf dari chat WhatsApp bisa memakai poin dan voucher member App. Kodenya rilis dengan saklar `ORDERS_MEMBER_REDEEM` mati (PR #259); Owner yang menyalakan. Tidak ada rilis, migrasi, atau perubahan data saat menyalakan.

### Sebelum dinyalakan

1. Dari pengerjaan App: QRM-873 (#377) dan QRM-877 (tukar poin pesanan Website, migrasi `0054_website_tukar_poin`) sudah tayang, dan `POST /members/wallet` menjawab di production.
2. Langkah 3 bagian 6 (sambungan ke App `configured()` = `bool(true)`).

### Menyalakan

Sama seperti bagian 6, dengan baris `ORDERS_MEMBER_REDEEM=true`, lalu `php artisan config:cache` dan `php artisan config:show orders.member_redeem.enabled` (harus `true`).

### Cek (tanpa menekan Pakai)

Buka pesanan buatan staf yang masih berjalan dengan nomor member App: kotak **Poin & voucher member** di bawah total menampilkan nama, tier, saldo, dan voucher. Jangan menekan **Pakai** di pesanan sungguhan hanya untuk mencoba: poinnya langsung terpegang di App. Di pesanan checkout customer kotaknya bertanya dulu "Customer chat dari 08…?", kecuali customer sudah membuktikan nomornya di checkout.

### Batal / kembali

Baris jadi `ORDERS_MEMBER_REDEEM=false`, lalu `php artisan config:cache`. Pemakaian baru hilang; poin dan voucher yang sudah terpasang tetap tampil dan tetap bisa **Lepas**, jadi tidak ada data yang perlu dipulihkan.

### Pakai poin sendiri di checkout (MEMBER-03)

Saklarnya di Qammaris App: Pengaturan tier → **Pakai poin di Website** (Owner). Memasang webhook dan tes kirim kode: panduan App `docs/guides/pakai-poin-website-fonnte.md`. Mematikannya menghentikan pemakaian baru di checkout paling lama semenit kemudian, tanpa menyentuh server; kotak poin staf tidak terpengaruh. `ORDERS_MEMBER_REDEEM=false` mematikan keduanya. Permintaan yang belum dijawab App: `php artisan qammaris:orders:settle-member-points` (jalan sendiri tiap menit).

## 8. Salin pelanggan Website lama ke App (MEMBER-02 langkah 5)

Keputusan Owner 2026-12-13: pelanggan Website lama disalin sekali ke App (cadangan dan pratinjau dulu, tulis atas OK Owner). App membaca `GET /customers` lewat Order API (pelanggan dengan pesanan selesai atau berjalan: nama, nomor, jumlah pesanan, dan waktu pesanan terakhir; tanpa alamat dan catatan). Endpoint itu menyerahkan nama dan nomor yang biasanya disembunyikan sesudah 30 hari, jadi saklarnya `QAMMARIS_ORDER_API_CUSTOMERS` hanya menyala selama impor. Website tidak menulis apa pun.

1. Pastikan dari pengerjaan App: #377 (QRM-873) dan PR QRM-877 + QRM-875 sudah tayang, App sudah memakai pelanggan MySQL (sesudah malam pindah), Owner memberi OK, dan backup MySQL App sudah dibuat.
2. Nyalakan: sama seperti bagian 6, dengan baris `QAMMARIS_ORDER_API_CUSTOMERS=true`, lalu `php artisan config:cache` dan `php artisan config:show orders_api.customers_export` (harus `true`).
3. Jalankan skrip App `website-customer-import` (pratinjau, lalu `--apply` atas OK Owner): panduan malam pindah App, bagian "Salin pelanggan Website lama".
4. **Matikan lagi**: baris jadi `QAMMARIS_ORDER_API_CUSTOMERS=false`, `php artisan config:cache`, dan `config:show` harus `false`. Lupa mematikan tidak merusak data, tetapi daftar pelanggan tetap bisa dibaca pemegang rahasia Order API.
