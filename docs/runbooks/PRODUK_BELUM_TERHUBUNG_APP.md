# Produk tayang yang belum terhubung ke Qammaris App (POS-03) — panduan Owner

Setelah toko pindah ke Qammaris POS, App memotong stok pesanan Website hanya untuk baris yang produknya punya UUID Qammaris App (POS-01, kontrak r4.6). Produk yang tayang di Website tetapi belum terhubung tetap bisa dipesan customer, tetapi stoknya **tidak** ikut terpotong di App. Panduan ini untuk menemukan produk itu dan memutuskan satu per satu.

Perintahnya **hanya membaca**: tidak mengubah produk, foto, pemetaan, atau pesanan. Agen tidak menjalankan apa pun di production; semua langkah di bawah dijalankan Owner.

## 1. Jalankan di production

Lewat SSH dari laptop (detail port/host di hPanel → SSH Access; sama seperti [HOSTINGER_INODE_CLEANUP](HOSTINGER_INODE_CLEANUP.md)):

```bash
ssh -p <port> u429527638@<host>
cd /home/u429527638/domains/qammarisparfum.id/current
php artisan qammaris-app:unlinked-published
```

Bila daftarnya panjang, simpan juga sebagai CSV (nama file harus baru):

```bash
php artisan qammaris-app:unlinked-published --csv=storage/app/private/belum-terhubung-$(date +%Y%m%d).csv
```

File itu ada di hPanel → File Manager → `domains/qammarisparfum.id/shared/qammaris-website/storage/app/private/`. Unduh, buka di Excel/Google Sheets, lalu hapus dari server setelah selesai (berisi nama produk saja, tanpa data customer).

## 2. Cara membaca hasil

| Kolom | Arti |
|---|---|
| `id` | ID produk Website (dipakai di perintah map) |
| `name`, `brand`, `size_ml` | Nama, brand, dan ukuran ml dari offer aktif |
| `slug` | Alamat halaman: `https://qammarisparfum.id/products/<slug>` |
| `availability` | `tersedia`, `habis`, atau `belum dicek` (stok manual yang sudah lewat 36 jam) |
| `photo` | `ya` bila ada foto aktif |
| `website_orders` | Jumlah pesanan Website (semua sumber dan status) yang memuat produk ini |

Baris paling akhir menyebut jumlahnya, misalnya `12 produk tayang tanpa UUID Qammaris App`. "Semua produk yang tayang sudah terhubung" berarti tidak ada yang perlu dikerjakan.

Utamakan produk yang `tersedia` dan punya `website_orders`: itu yang paling mungkin dipesan lagi.

## 3. Dua pilihan per produk

### A. Hubungkan ke produk App (produknya memang dijual di toko)

1. Cari UUID produk App-nya. Cara termudah, tetap hanya membaca:
   ```bash
   php artisan qammaris-app:review-mappings --catalog-label=production-$(date +%Y%m%d) --output=storage/app/private/review-$(date +%Y%m%d).csv
   ```
   Di CSV itu, cari baris dengan `product_id` = ID produk tadi. `review_status` `candidate_review` berarti ada satu kandidat: UUID-nya di kolom `source_uuid` (cocokkan `source_name`, `source_size_ml` dan harga). `ambiguous` = lebih dari satu kandidat, pilih sendiri. `unmatched` = tidak ada kandidat: cari produknya di Qammaris App, atau pilih B.
2. Pratinjau (tidak menyimpan apa pun):
   ```bash
   php artisan qammaris-app:map <id> <uuid>
   ```
   Pastikan tabelnya menunjukkan nama Website dan nama App yang memang produk yang sama (ukuran juga).
3. Simpan:
   ```bash
   php artisan qammaris-app:map <id> <uuid> --confirm
   ```
   Ini hanya menambah UUID dan status stok dari App; harga, status tayang, URL, dan foto tidak diubah saat itu. Sesudahnya produk ikut aturan produk App seperti produk terhubung lain (stok dari App, harga App yang valid diterapkan otomatis). Pemetaan tidak bisa dipindah ke UUID lain sesudahnya, jadi periksa pratinjau dengan teliti.

Perintah map menolak UUID yang belum pernah dikirim App ke Website atau yang sudah dipakai produk lain.

### B. Sembunyikan (produknya tidak dijual lagi, atau duplikat)

Admin → **Produk** → cari nama produk → ikon kotak **Arsipkan produk** → OK. Produk hilang dari katalog dan checkout; data, foto, dan pesanan lama tetap tersimpan, dan bisa dipulihkan dari tab **Diarsipkan**.

## 4. Cek ulang

Jalankan lagi `php artisan qammaris-app:unlinked-published`. Produk yang sudah dihubungkan atau diarsipkan tidak muncul lagi.
