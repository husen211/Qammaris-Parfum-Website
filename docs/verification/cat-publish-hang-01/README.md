# CAT-PUBLISH-HANG-01: Publish tidak terkunci sesudah Kembali (lokal, 2026-12-15)

Laporan Owner 2026-12-15 (kartu #271): staf mengisi produk dari App (tempel foto, deskripsi) lalu Publish; sesudah dua-tiga kali berturut-turut tanpa refresh, Publish berikutnya macet di "Memuat formulir…". Kembali membawa ke halaman edit, tapi Publish lalu tidak berbuat apa-apa sampai halaman di-refresh.

## Bukti dari produksi (read-only)

- Log akses hPanel qammarisparfum.id: Publish yang macet (sekitar 17.08–17.11 WIB, produk 982) tidak pernah sampai ke server. POST produk sebelum dan sesudahnya selesai dalam 0,1–1,4 detik; tidak ada 4xx/5xx untuk staf hari itu dan tidak ada 5xx sama sekali dalam 24 jam. Log error Hostinger kosong.
- Chrome Owner (hanya baca, tidak ada yang disimpan): situs lewat HTTP/3; upload 2 MB 1,4–2,6 detik, juga sesudah diam 30–180 detik; kiriman formulir lewat service worker admin 1,4–4,4 detik. Macet tidak muncul saat dicoba.

Penyebab kiriman yang tidak sampai tidak bisa dipastikan (jaringan/browser). Yang pasti dan bisa diulang: sesudah **Kembali**, formulir tetap terkunci (penjaga kirim ganda masih menandai "sedang mengirim" dan tombol tetap nonaktif), jadi Publish diam.

## Cara uji

Container cloud, `php artisan serve` dengan SQLite sementara berisi data sintetis (akun Staff Order uji, 20 draft "Draf Uji"), service worker admin aktif. Proxy lokal di depan server menahan satu POST produk agar kiriman "macet" bisa diulang. Chromium headless lewat Playwright (skrip sementara di luar repo): buka draft, tempel foto 1200 px, isi deskripsi, Publish; lalu draft kedua, Publish ditahan, tunggu layar "Halaman masih memuat", tekan Kembali, tekan Publish lagi. Sebelum = `main` (`b9605d2`), sesudah = branch ini. Database dibuang sesudahnya.

| Langkah | 1440 | 390 |
| --- | --- | --- |
| Publish ditahan, layar memuat dengan Kembali | [sesudah](after-1-tertahan-1440.jpg) | [sesudah](after-1-tertahan-390.jpg) |
| Sesudah Kembali | [sebelum](before-2-setelah-kembali-1440.jpg) · [sesudah](after-2-setelah-kembali-1440.jpg) | [sebelum](before-2-setelah-kembali-390.jpg) · [sesudah](after-2-setelah-kembali-390.jpg) |
| Publish lagi | [sebelum: tetap di halaman edit](before-3-publish-lagi-1440.jpg) · [sesudah: "Produk tayang"](after-3-publish-lagi-1440.jpg) | [sebelum](before-3-publish-lagi-390.jpg) · [sesudah](after-3-publish-lagi-390.jpg) |

Hasil yang dibaca dari halaman:

| | Sebelum | Sesudah |
| --- | --- | --- |
| Publish biasa lewat service worker | ya (`POST /admin/products/21`) | tidak, langsung ke server |
| Sesudah Kembali: formulir `data-submitting` | `true` | kosong |
| Sesudah Kembali: tombol Publish nonaktif | ya | tidak |
| Foto tempelan masih ada | 1 | 1 |
| Publish lagi | tidak terjadi apa-apa | tayang dalam ±0,5 detik, pesan "Produk tayang" |

Publish berturut-turut tanpa ditahan: 6 kali berturut-turut lancar (0,35–0,86 detik).

Cek otomatis: `node --test tests/js/*.mjs` 199 lulus, `php artisan test` 1136 lulus (7 dilewati), `npm run build` berhasil.
