# Malam pindah ke Qammaris POS — lepas Majoo dari pembayaran Website (POS-02)

Keputusan Owner 2026-12-02: setelah malam pindah, pesanan Website yang sudah dibayar **cukup ditandai Lunas di Website** dan **tidak dicatat di POS**. Sampai malam itu, staf tetap mencatat di Majoo seperti sekarang. [ADR-063](../architecture/decisions/ADR-063-majoo-switch-removed-after-cutover.md).

Path di server: `root=/home/u429527638/domains/qammarisparfum.id`, `shared=$root/shared/qammaris-website` (`.env` di `shared` di-symlink ke `current/.env`).

## 1. Sebelum malam pindah

1. PR saklar Majoo (`lepas-majoo`) sudah di-merge dan dirilis atas izin Owner. Tanpa baris `ORDERS_MAJOO_CASHIER`, saklarnya **nyala** (default), jadi admin tetap sama persis dengan sekarang.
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

Ubah baris menjadi `ORDERS_MAJOO_CASHIER=true` (atau hapus barisnya), lalu `php artisan config:cache` (atau rilis berikutnya). Centang Majoo muncul lagi. Tidak ada data yang perlu dipulihkan: saklar hanya mengubah tampilan dan aturan Tandai Lunas.

## 5. Sesudahnya

Sekitar 1–2 minggu setelah malam pindah, POS-04 menghapus saklar dan kode lama. `payment.recorded_in_majoo` di Order API baru dihapus bersama App.
