# Tombol "Cari" mengembalikan peta ke titik dari link (ORD-28, card #213) — 2026-12-06

Owner, after the release of PR #210: in the admin "Titik antar" card "Cari" did nothing once the map had been moved ("button search belum berfungsi"). What he asked for when he ordered the button: a point was read from the link, the map gets moved (on purpose or not), and "Cari" or Enter take it back to the pasted point.

Cause: a map move writes the map's point into the field (that is what is saved with the form), so "Cari" then read the map's own point and put the map where it already was. The customer's dialog (order link, checkout) never had this: there the map does not rewrite the field. It is not changed.

## What changed

Only the admin card (`pinCard` in `resources/js/checkout-shipping/logic.js`, texts in `admin/orders/_pin-field.blade.php`):

- The card remembers the point staff gave: the pin the page opened with, or the last paste, typing, Enter or "Cari" that was read. For a Sharelok short link it is the point the server answered, so going back asks the server nothing. Moving the map does not change it.
- When the map is moved, the field still gets the map's point as before. If that is off the remembered point, the result line says so in the same status region: "Titik terbaca: ±6,9 km dari toko · sekitar Palu Selatan. Digeser dari titik yang ditempel; tekan Cari untuk kembali." A page opened on a saved pin says "titik tersimpan"; a form the server sent back says "titik sebelumnya". No new element.
- "Cari" and Enter, while the field holds exactly what the map wrote and a point is remembered: the field becomes the coordinate link of that point, the map goes there (zoom 17 at least), the line is the plain "Titik terbaca: …" again. Anything staff type or paste is read as before and becomes the remembered point.
- Nothing remembered (the map was only moved from the store): as before, no extra sentence, "Cari" leaves the point.
- A move onto the store or outside Palu from a remembered point keeps its refusal and adds the same way back. Emptying the field, or giving text that is no usable point, forgets the remembered point.
- Unchanged: the store and outside-Palu refusals, an emptied field puts the map on the store, a resize or zoom within `MAP_MOVE_PIXELS` is no move, a late Sharelok answer changes nothing, submit waits while a link is read, and what is saved is what the field holds. No server change, no migration, nothing on the customer's pages.

UX rationale: an accidental move was invisible (the line still read "Titik terbaca") and the button meant for undoing it had no effect. The line now shows that the map is off the given point and names the button that undoes it, at the place staff already read.

## Checks

- `node --test tests/js/*.mjs`: 175 passed, 0 failed. 9 new in `tests/js/pin-card.test.mjs`, written first; 6 of them failed before the fix (coordinates → move → "Cari"; Sharelok → move → "Cari" with one server read; saved pin → move → "Cari"; new text after a move; move onto the store / outside Palu; a late Sharelok answer after going back) and 3 guarded behaviour that must stay (only a move from the store; the remembered point forgotten; back on the point by hand, resize and zoom).
- `php artisan test tests/Feature/DeliveryPinGuardTest.php tests/Feature/BiteshipCourierBookingTest.php`: 43 passed. One new test: the three admin pages give the card's script both sentences, and a form sent back by the server says "titik sebelumnya".
- `php artisan test` (all): 932 passed, 10 skipped, 3 failed; the three are the known local-only failures that pass in CI (`OrderApiWriteTest` J&T, `OrderOperationalUxTest` J&T, `ReleaseCheckTest` "everything ready").
- `npm run build`: built. Pint on the changed test file: passed.
- Real browser (headless Edge driven over DevTools against the local server, one temporary staff account, one synthetic order), at 1440×900 and 390×844, console clean in every run:
  - Released build first: pasted coordinates, map moved, "Cari" → the field and the map did not change (the bug, see the "before" screenshots).
  - Buat pesanan (step 2, Dalam Kota), 21 checks at 1440 and 18 at 390: pasted coordinates read; map moved → field holds the map point, the line names the way back and stays inside the card; "Cari" → field is the pasted point, map on it at zoom 17 or closer, focus stays on "Cari"; moved again and Enter in the field → the same, form not sent; emptied field → map on the store; moved from the store with nothing given → plain line and "Cari" leaves the point; new coordinates typed after a move → read, left as typed, and "Cari" goes back to them after another move; a Sharelok (the read request held and answered by the test) → one request, moved, "Cari" back with no second request. At 1440 also: moved, then saved without going back → the order holds the point the map was left on (3 checks).
  - Data penerima, 9 checks at each width: no map while the section is closed; opened on the saved pin; moved → "Digeser dari titik tersimpan; tekan Cari untuk kembali."; "Cari" → the field exactly as it was saved, map on the pin; moved again and Enter → the same, form not sent; new coordinates pasted, moved → "titik yang ditempel", "Cari" back on them.
  - Ubah pesanan, 8 checks at each width: the same without the closed section.
- Not checked: a real phone (the 390 run used the mouse; on a touch screen the map moves with two fingers, unchanged), a real Sharelok (the answer was supplied by the test), a screen reader itself (the sentence is in the existing polite status region), the Google map variant (no browser key locally), the "titik sebelumnya" wording in a browser (page test only), production.

## Local test data

One temporary staff account and one synthetic order ("E2E Sintetis Cari Kembali", with its item, three events, one outbox row and the customer row the form remembered) were removed by id after a dry run; every table's row count equals the count taken before the setup. `local-admin@qammaris.test` and all other local accounts and orders were not touched. The local server was started for the check and stopped afterwards.

## Screenshots

| Screen | Before (released build) | After |
| --- | --- | --- |
| Buat pesanan: map moved, then "Cari" pressed | [390](before-buat-pesanan-cari-sesudah-digeser-390.png) · [1440](before-buat-pesanan-cari-sesudah-digeser-1440.png) (nothing changes) | moved: [390](after-buat-pesanan-peta-digeser-390.png) · [1440](after-buat-pesanan-peta-digeser-1440.png); after "Cari": [390](after-buat-pesanan-cari-kembali-390.png) · [1440](after-buat-pesanan-cari-kembali-1440.png) |

After only: Data penerima moved from the saved pin ([390](after-data-penerima-peta-digeser-390.png) · [1440](after-data-penerima-peta-digeser-1440.png)) and after "Cari" ([390](after-data-penerima-cari-kembali-390.png) · [1440](after-data-penerima-cari-kembali-1440.png)); Ubah pesanan moved ([390](after-ubah-pesanan-peta-digeser-390.png) · [1440](after-ubah-pesanan-peta-digeser-1440.png)) and after "Cari" ([390](after-ubah-pesanan-cari-kembali-390.png) · [1440](after-ubah-pesanan-cari-kembali-1440.png)).
