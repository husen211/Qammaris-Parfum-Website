# Alamat tersimpan bisa diubah (ORD-31, card #217) — 2026-12-07

Owner: in admin → Pelanggan → a customer, "Alamat tersimpan" could only be archived. A customer can have several saved addresses, so staff need to correct them.

## What changed

- Each saved address shows its type ("Rumah · Dalam kota") and has **Ubah** beside **Arsipkan**. Ubah opens the form under that address on the same page (`aria-expanded` / `aria-controls`, focus to "Nama alamat"): Nama alamat, Jenis (Dalam kota / Luar kota), Alamat, Kode pos (shown for Luar kota only, as in Ubah pesanan), and the admin "Titik antar" card (`admin/orders/_pin-field`, included unchanged; its map shows while Dalam kota is chosen). Simpan says "Menyimpan…" and is disabled while saving (the admin's existing `data-busy-label`). Batal puts the saved values back, closes the form and returns focus to Ubah.
- `PATCH admin/customers/{customer}/addresses/{address}` (`admin.customers.addresses.update`), in the existing `can:orders.manage` customer group. `CustomerAddressUpdateRequest`:
  - scopes the address to the customer before anything is validated: another customer's address, or an anonymized customer, is 404;
  - Alamat and Kode pos use the order forms' rules (`OnlineOrderDetailRules`: Luar kota needs 15 characters, kode pos 5 digits, no kode pos kept for Dalam kota); Nama alamat the 40-character rule of saving an address; the pin `DeliveryPin::staffRules(false)` after `MapsLink::normalise()`, like the order forms (optional, as when an address is saved at handover; never on the store; an order that reuses the address still asks for a pin for Dalam Kota);
  - uses its own error bag: a refused save comes back with only that address's form open, the errors under its fields, the first invalid field focused, and nothing in the page's general alert.
- `OnlineOrderCustomers::updateAddress()` checks `orders.manage` itself, locks the row, refuses an archived address ("Alamat ini sudah diarsipkan, jadi tidak bisa diubah."), and records the edit only when something changed.
- Attribution: no audit table exists for customers or addresses, so one additive migration adds nullable `customer_addresses.edited_by` and `edited_at` (`updated_at` cannot say it: reusing an address also moves it). The card shows "Diubah 7 Des 2026, 10.30 oleh …".
- Old orders: an order copies the address fields when it is created or when an address is picked, and never reads the saved address back. Editing the address changes nothing on those orders (tested: fields, revision and `updated_at` identical; the order page still shows the old address).
- Not built: "Tambah alamat" by hand. It needs its own rule for an address identical to one already saved (`saveAddress` reuses it instead of adding a second); recorded in the backlog row.

- Style (Owner 2026-12-07, relayed by the main session; the order forms follow the same rule): one small gray icon inside each field on the left (Nama alamat: tag, Alamat: house, Kode pos: hash), a bike and a box on the Dalam kota / Luar kota choices, short placeholders ("Rumah / Kantor", "Nama jalan, no. rumah, patokan", "94111"), and one help line in the form ("Pesanan lama tidak ikut berubah."). Icons are Lucide paths inline in this view (`aria-hidden`, no package; the shared `<x-icon>` component is left to the ORD-30 work to avoid a conflict). The "Titik antar" card is the shared partial, unchanged here, so its own look follows ORD-30. This form's two longest errors read "Alamat minimal 15 karakter." and "Nama alamat maksimal 40 karakter.".

UX rationale: the fix sits where staff already look for the address and keeps the archive action next to it. One form at a time, opened in place, so a phone keeps the context of which address is being changed; the pin card is the same one staff know from Buat pesanan and Ubah pesanan.

## Screenshots

Before (current `main`, `1abd15f`): `before-alamat-390.png`, `before-alamat-1440.png`.

After: `after-tertutup-*` (closed, with Ubah), `after-ubah-dalam-kota-*` (Rumah opened, map on its pin), `after-galat-*` (refused save: Luar kota with a 10-character address), `after-tersimpan-*` (saved, "Diubah … oleh …"). Each at 390×844 and 1440×900.

The 1440 "after-tertutup" shows "Rumah Ibu" because the 390 run had already saved it; same flow at both widths.

## Checks actually run

- `php artisan test tests/Feature/CustomerAddressEditTest.php`: 7 passed (edit with normalisation and attribution, unchanged save keeps the attribution, Dalam kota → Luar kota; another customer's address 404 also with invalid input; archived refused; validation incl. store pin and unreadable pin, own error bag; old order unchanged; guest redirected, customer role 403, the operation's own gate; anonymized customer 404).
- `php artisan test` (full, with a clean `.env` from `.env.example`): 939 passed, 10 skipped, 3 failed. The 3 are the known laptop-only failures (`OrderApiWriteTest` and `OrderOperationalUxTest` J&T QR without GD, `ReleaseCheckTest` "everything ready"). With the main checkout's own `.env` copied in, 139 tests fail because its local App, Biteship and checkout settings leak into the tests; two of those (`OrderCustomerDirectoryTest`) were confirmed to fail the same way on clean `main`.
- `node --test tests/js/*.mjs`: 175 passed. `npm run build`: succeeded.
- Real browser: headless Edge driven over DevTools against `php artisan serve` with a **copy** of the local SQLite database (the shared local database was not touched), one temporary Super Admin and one synthetic customer "UJI ORD31 Sintetis" with two addresses. At 390×844 and 1440×900, all scripted checks passed:
  - closed: 2 addresses, forms hidden, `aria-expanded="false"`, no horizontal overflow;
  - Ubah on the Dalam kota address: form open, focus in Nama alamat, map shown and loaded, card "Titik terbaca: ±1,5 km dari toko · sekitar Palu Timur", Kode pos hidden, every field has a label, five decorative icons (three fields, two choices), field text starts after the icon (40 px padding, icon ends at 32 px), both choices 44 px tall, no overflow;
  - store coordinates typed in the pin card: refused at once with the card's own message; back to the saved pin → ok;
  - Ubah on the Luar kota address: Kode pos shown, no map; switched to Dalam kota → Kode pos hidden, map shown; Batal → form closed, `aria-expanded="false"`, focus on its Ubah, values and Luar kota restored;
  - refused save: Simpan read "Menyimpan…" and was disabled; back on the page only that form open, focus in Alamat, `aria-invalid` on Alamat only, "Alamat minimal 15 karakter." under it, no error on the other address and no page alert, Luar kota kept;
  - valid save: success message "Alamat disimpan. Pesanan lama tetap memakai alamat yang tercatat saat itu.", the page lands on that address (`#alamat-…`), the card shows the new label, address and "Diubah … oleh UJI ORD31 Admin".
- The screenshots were taken again after the style pass, with the Leaflet map (server started with an empty `GOOGLE_MAPS_BROWSER_KEY`: this laptop's key refuses `127.0.0.1:8031`, and Google then draws its error panel in the map).
- Console: clean with the Leaflet map. With this laptop's Google Maps browser key the page logs `RefererNotAllowedMapError` for `127.0.0.1:8031` and an `IntersectionObserver` error from Google's own script; reproduced only with that key, not with Leaflet (the key is not allowed for this local origin).
- Found and fixed during the browser check: with `#alamat-…` in the redirect after a refused save, the browser's jump to the fragment took the focus away from the invalid field. The refused save now returns to the page without a fragment and the focused field scrolls itself into view.

## Not checked

- A real phone and a screen reader (only attributes, labels and focus).
- The Google Maps variant of the map inside this form with an allowed key.
- Production.

## Local test data

Created in a copy of the local SQLite database in the session's scratch folder: one temporary Super Admin (`uji-ord31-admin`, synthetic password), customer "UJI ORD31 Sintetis" (`6281200003131`) with two addresses. Removed by id at the end, and the copy itself deleted. The shared local database and existing accounts were not touched.
