# MEMBER-02 langkah 1: penyesuaian "Poin member" dihapus (lokal, 2026-12-13)

Lokal di container cloud: `php artisan serve` dengan database SQLite sementara berisi satu akun Super Admin sintetis dan satu pesanan sintetis (dibuat lewat `CreateOnlineOrder`, dihapus bersama database sementaranya). Chromium headless lewat Playwright, deviceScaleFactor 2, kartu **Opsi lanjutan** dibuka.

| Layar | Before | After |
| --- | --- | --- |
| Opsi lanjutan, 390 | [before](before-opsi-lanjutan-390.png) | [after](after-opsi-lanjutan-390.png) |
| Opsi lanjutan, 1440 | [before](before-opsi-lanjutan-1440.png) | [after](after-opsi-lanjutan-1440.png) |

Diukur di browser: pilihan **Jenis** sebelum = Potongan, Poin member, Tambahan; sesudah = Potongan, Tambahan (390 dan 1440). Keterangan kartu jadi "Penyesuaian harga, batalkan pesanan". Isian **Alasan** selalu tampil dan wajib.
