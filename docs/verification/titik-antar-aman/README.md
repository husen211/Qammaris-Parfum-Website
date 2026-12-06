# Titik antar yang aman (ORD-28, card #209) — 2026-12-06

Owner, after QAM-0073: a GrabExpress driver booked through Biteship was sent to the store itself and cancelled. The written address said Petobo; the saved pin lay 2–3 m from the store. Staff had marked the order handed over and received by hand before Biteship's status arrived, so it read Selesai while the parcel came back.

Found in the code: the map dialog opens on the store when there is no pin and "Pakai titik ini" worked without moving it; address and pin are separate fields and nothing compares them; an unread Sharelok was stored as pasted; the manual "Driver sudah ambil paket" (2026-11-12) and "Tandai diterima customer" bypassed Biteship's status.

## What changed

- One helper, `App\Support\DeliveryPin`, decides what a usable pin is. A pin within `orders.shipping_quotes.store_pin_radius_metres` (100 m) of the store is refused in admin create, Data penerima, Ubah pesanan, the order link (pin and form), every instant quote (checkout, order link, Ubah pesanan, staff "Hitung ongkir"), and once more in `startBiteshipBooking()` / `biteshipBookable()`.
- Admin forms: Pengiriman Dalam Kota needs a pin readable as a point in Palu while a courier can still be sent (`OnlineOrder::pinStillMatters()`). An unread Sharelok is a validation error with the next step. Editing a handed-over, closed or already-booked order does not fail on its old pin.
- Map dialog (admin, order link, checkout): while the centre is on the store, "Pakai titik ini" is `aria-disabled` with the hint "Peta masih di lokasi toko…" (a live region, also the button's description); pressing it anyway shows the refusal. The button stays focusable, so keyboard focus does not jump. Opened on an existing pin it is available at once.
- Admin "Titik antar": one field instead of a pin block plus an "(opsional)" Sharelok field. States: empty (optional), needed (Dalam Kota, amber), loading ("Membaca link Sharelok…"), error (store pin, unread link, not a point, outside Palu, read failed), ok ("Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan" + "Cek di Google Maps"). A pasted Sharelok is read at once through `POST admin/orders/read-pin` (signed-in order staff, `throttle:30,1`, answers only the point or `readable: false`).
- Biteship panel before booking: "Alamat tertulis" beside "Titik antar ±X km dari toko · sekitar Y" and the Google Maps check link.
- Biteship statuses automatic only: the manual pickup form is gone, "Tandai diterima customer" is hidden while a Biteship driver is on the order, and `handover()` (to `courier`) and staff/App `confirmDelivery()` are refused then. The customer's own confirmation and Biteship's webhook / "Perbarui status" are unchanged. Hand-booked couriers keep their buttons.

UX rationale: the wrong pin was invisible until a driver stood at the store. The fix puts the one fact staff can check by eye (how far from the store, near which kecamatan) next to the address at the two moments it matters: when the pin is entered and right before the driver is booked.

## What the Qammaris App receives

`POST /orders/{id}/handover` with `handed_to: courier` and `POST /orders/{id}/delivery` answer `409` with the existing error body, `error.code = invalid_transition`, and the message "Kurir pesanan ini dipesan lewat Biteship. Paket diambil dan diterima tercatat otomatis dari status Biteship, tidak ditandai manual." while a Biteship driver is on the order (said before the claim check). After Biteship's own "delivered", `/delivery` is the usual no-op. The OpenAPI contract is unchanged and its tests pass.

## Decisions left to the Owner (rule: Dalam Kota needs a readable pin)

Nothing was exempted silently. These flows now stop until a pin is given:

1. **Customer books the courier ("Kurir dipesan oleh: Customer").** Data penerima and Ubah pesanan still ask for the pin although the store sends no driver. Recommendation: exempt orders whose courier responsibility is already `customer`.
2. **"Isi sekarang" + Dalam Kota before the customer sent a Sharelok.** Staff must get the Sharelok first, place the pin on the map, or use "Customer isi via link" (the link asks the customer for the pin). Recommendation: keep; this is the intended effect.
3. **Website order with "ongkir dikonfirmasi admin" and no pin.** The first save of Data penerima / Ubah pesanan asks for a pin. Recommendation: keep.
4. **Courier booked by hand (Maxim) for Dalam Kota.** Also needs the pin before the courier is recorded. Recommendation: keep (the driver needs a point too); exempt only if staff report friction.
5. **Google not reachable while a Sharelok is pasted.** The form refuses until coordinates are pasted or the pin is placed on the map. Recommendation: keep.
6. **A customer living within 100 m of the store** cannot get a Dalam Kota pin. Recommendation: lower the radius in config if it ever happens; such an order can be Ambil di toko.

The order link's own form, unchanged: the pin is required for Pengiriman Dalam Kota only while `customerFormAsksPin()` holds (V2, automatic ongkir on, not handed over, awaiting customer or active, no checkout instant price, courier not yet booked, no Biteship booking running); otherwise it is not asked. When the link shows prices (ORD-26) the pin comes with the chosen instant courier instead.

## Not done, on purpose

- No warning when the written address names another kecamatan than the pin: the config holds approximate kecamatan centres only, no borders, and ORD-17 showed a single signal is unreliable (Balaroa). "Sekitar <kecamatan>" is shown so staff compare by eye.
- The checkout map opens on the chosen kecamatan's centre, not on the store; an unmoved kecamatan centre is not refused (the card's wording "sesudah peta digeser" would need that). Suggested follow-up if wanted.
- An old website order whose checkout price still carries a pin on the store: changing only the pin in Ubah pesanan keeps that price and its pin. Change the ongkir there as well (which drops the checkout price), or book by hand. No such order is known.
- If Biteship's "delivered" never arrives and "Perbarui status" does not bring it, only the customer's confirmation closes the delivery (or Biteship ending the delivery, which frees the manual button).
- QAM-0073, production data and production config were not touched. No migration.

## Checks

- `php artisan test` (sequential): 919 passed, 10 skipped, 3 failed. The three failures are the known local-only ones that pass in CI (`OrderApiWriteTest` J&T, `OrderOperationalUxTest` J&T, both needing the GD extension, and `ReleaseCheckTest` "everything ready").
- `node --test tests/js/*.mjs`: 124 passed, 0 failed.
- `npm run build`: built (only the usual chunk-size warning).
- New and changed tests: `DeliveryPinGuardTest` (12: store radius, admin create / Data penerima / Ubah pesanan, unread Sharelok, order link pin and form, quotes, old order with a store pin cannot be priced or booked, saved address, read-pin endpoint, field states, booking panel), `BiteshipCourierBookingTest` (automatic-only statuses, hand-booked courier keeps its buttons, returned delivery frees them, unread Sharelok no longer stored), `OrderApiWriteTest` (App refusal through the existing error shape), `CheckoutShippingQuoteTest` (`store_pin`), `tests/js/delivery-pin.test.mjs` (9: button logic, field states).
- Real browser (headless Edge driven over DevTools, local server and local SQLite, a temporary Super Admin and five synthetic "UJI …" orders; see "Local test data" below) at 390×844 and 1440×900: 44 scripted checks passed (field states on paste, store pin, unread Sharelok read through the real endpoint, map opened on the store → button unavailable with hint, Enter on it refused with focus kept, dragged away → available, picked point read back and focus returned to "Ubah titik di peta", reopened on the pin, old store pin not bookable, address beside pin, no manual pickup, no "Tandai diterima customer"), no horizontal overflow on Buat pesanan. The customer's map on the order link (same script as the checkout) was checked at both widths: unavailable on the store with "Geser ke lokasi Anda", refused, available after moving.
- Not checked: a screen reader itself (only the attributes and live regions), the Google map variant (no browser key locally; `onMove` there is untested in a browser), a real Biteship booking, production.

## Local test data

The temporary Super Admin, the five synthetic orders and their four customers were removed. The cleanup matched names starting with "UJI" without regard to case, so it also removed older synthetic test data of earlier sessions from the **local development database only**: four orders (QAM-0020, QAM-0021, QAM-0023, QAM-0024, named "Uji …") with their items, events and outbox rows, and the test customer "Uji ORD14 Kurir". They were not restored (the older local backups stop at order 15). A copy of the database taken right after the cleanup is kept at `storage/app/private/local-admin-preview/catalog.sqlite.bak-20261206-after-titik-antar-cleanup`. Production and staging were never connected.

## Screenshots

| Screen | Before | After |
| --- | --- | --- |
| Buat pesanan, Dalam Kota | [390](before-buat-pesanan-390.png) · [1440](before-buat-pesanan-1440.png) | [390](after-buat-pesanan-390.png) · [1440](after-buat-pesanan-1440.png) |
| Data penerima (pin on the store) | [390](before-data-penerima-390.png) · [field](before-data-penerima-titik-390.png) · [1440](before-data-penerima-1440.png) | [390](after-data-penerima-390.png) · [field](after-data-penerima-titik-390.png) · [1440](after-data-penerima-1440.png) |
| Ubah pesanan | [390](before-ubah-pesanan-390.png) · [1440](before-ubah-pesanan-1440.png) | [390](after-ubah-pesanan-390.png) · [1440](after-ubah-pesanan-1440.png) |
| Map opened without a pin | [390](before-peta-tanpa-titik-390.png) · [1440](before-peta-tanpa-titik-1440.png) | [390](after-peta-tanpa-titik-390.png) · [1440](after-peta-tanpa-titik-1440.png) |
| Biteship panel, order with a store pin | [390](before-biteship-titik-toko-390.png) · [1440](before-biteship-titik-toko-1440.png) | [390](after-biteship-titik-toko-390.png) · [1440](after-biteship-titik-toko-1440.png) |
| Biteship panel before booking | [390](before-biteship-pesan-kurir-390.png) · [1440](before-biteship-pesan-kurir-1440.png) | [390](after-biteship-pesan-kurir-390.png) · [1440](after-biteship-pesan-kurir-1440.png) |
| Driver found | [390](before-biteship-driver-ditemukan-390.png) · [1440](before-biteship-driver-ditemukan-1440.png) | [390](after-biteship-driver-ditemukan-390.png) · [1440](after-biteship-driver-ditemukan-1440.png) |
| Parcel carried | [390](before-biteship-paket-dibawa-390.png) · [1440](before-biteship-paket-dibawa-1440.png) | [390](after-biteship-paket-dibawa-390.png) · [1440](after-biteship-paket-dibawa-1440.png) |

After only: map moved off the store ([390](after-peta-digeser-390.png) · [1440](after-peta-digeser-1440.png)); the customer's map ([390](after-peta-customer-390.png) · [1440](after-peta-customer-1440.png)); field states: read ([390](after-titik-terbaca-390.png) · [1440](after-titik-terbaca-1440.png)), on the store ([390](after-titik-di-toko-390.png) · [1440](after-titik-di-toko-1440.png)), Sharelok being read ([390](after-sharelok-dibaca-390.png)), Sharelok not read ([390](after-sharelok-tidak-terbaca-390.png) · [1440](after-sharelok-tidak-terbaca-1440.png)).
