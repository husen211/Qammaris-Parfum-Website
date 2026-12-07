# ADR-064 — Kelurahan reference table for the checkout destination, Google place search in the pin map

Status: accepted (ORD-30, Owner 2026-12-07, card #215, relayed by the Website orchestrator). Not released.

## Context

The Owner wants the checkout address block to work like kliketc.com: one field that finds "Kelurahan, Kecamatan, Kota, Provinsi, Kode Pos", then the written address, then an optional pin for instant couriers. Until now the destination search asked Biteship's `/v1/maps/areas`, which only knows kecamatan + city + postcode; a customer could not type their kelurahan. Biteship still needs its own area id to price J&T.

On the pin map, ORD-28 (card #209) removed the OpenStreetMap/Photon place search because it found almost nothing in Palu, and gave customers a paste field instead. Customers rarely have a Sharelok of their own address at hand, and the Google map has been live since 2026-12-07 (ORD-24), with Places API (New) already enabled on the same key.

## Decision

### Kelurahan reference

- New table `wilayah_kelurahan` (additive migration `2026_12_07_100000`): `kode` (Kepmendagri, `72.71.02.1009`, primary), `kelurahan`, `kecamatan`, `kota` ("Palu", "Kab. Sigi"), `provinsi`, `kodepos` (nullable), `search` (lower-case words). 83,762 desa/kelurahan, all with a kode pos.
- Source data, verified licence: [cahyadsn/wilayah](https://github.com/cahyadsn/wilayah) `db/wilayah.sql` (MIT, © 2017–2025 Cahya DSN; names and codes from Kepmendagri) and [cahyadsn/wilayah_kodepos](https://github.com/cahyadsn/wilayah_kodepos) `db/wilayah_kodepos.sql` (MIT, © 2024 Cahya DSN). MIT allows commercial use with the notice kept; the notice and both copyright lines are in `database/data/wilayah_kelurahan.NOTICE.md`. Government names and codes are not protected works (UU 28/2014 Pasal 42).
- The data is committed as `database/data/wilayah_kelurahan.tsv.gz` (730 KB), built by `tools/wilayah/build-wilayah-data.php` from those two files (downloaded 2026-12-07). No package is added.
- **How it reaches production:** the migration itself loads the file (`Wilayah::import()`, read line by line, upsert by `kode` in batches of 500, each batch committed on its own), so the existing deploy step `php artisan migrate --force` in `tools/hostinger/deploy-production-release.sh` fills it. The table is created only when missing: MySQL commits `CREATE TABLE` at once, so a load that stops halfway (memory, timeout) leaves the table without the migration recorded, and the next `migrate` simply finishes the load ([runbook](../../runbooks/WILAYAH_KELURAHAN.md)). `php artisan qammaris:wilayah-import` re-runs the same idempotent import (for example after a data refresh). Tests skip the automatic import and load a small fixture.
- `GET /checkout/wilayah?q=` (same route, same `shipping-area` throttle) answers up to 20 kelurahan rows: every typed word must match; a name typed in full, then a name typed from its start; within those Kota Palu / Kab. Sigi / Kab. Donggala first, then Sulawesi Tengah, then the rest. When the table finds nothing, Biteship's rows are returned as before.
- `GET /checkout/wilayah?kode=` resolves a picked kelurahan to Biteship's area: search Biteship for "kecamatan + city", keep areas whose kecamatan and city match, prefer the one with the kelurahan's postcode, else the first of the same kecamatan and city. The pair kode → area id is cached for 30 days (`wilayah-area-v1:{kode}`), like the Biteship area cache. No match: Biteship's rows for that query are offered and nothing is remembered.
- Orders keep posting `delivery_area_id` / `delivery_area_label` (label now includes the kelurahan) plus `delivery_area_kode`. The order takes kelurahan, kecamatan and postcode from the table **only** when the cached pair says this kode resolved to the posted area id; a forged pair falls back to Biteship's area alone.

### Google place search in the pin map

- Customer dialogs (checkout, order link): the paste field is removed; a combobox "Cari alamat atau nama tempat" sits above the map, only when the Google map is in use. Focus lists "Gunakan lokasi saya sekarang" first (the existing locate flow). From 3 characters, 300 ms after typing stops, `AutocompleteSuggestion.fetchAutocompleteSuggestions` with an `AutocompleteSessionToken`, `includedRegionCodes: ['id']`, `language`/`region` `id`, and `locationBias` a 30 km circle around the map's centre. Picking a row calls `place.fetchFields({ fields: ['location'] })`, centres the map at zoom 17 and starts a new session token. The customer still presses "Pakai titik ini".
- Staff card "Titik antar": paste stays (Sharelok, link, coordinates). Other text with "Cari" or Enter shows the same Google suggestions under the field; picking one moves the map and writes the point into the field like pasted coordinates.
- Google SKUs used: Maps JavaScript API Dynamic Maps (already, ORD-24), **Places API (New) Autocomplete Requests** (session) and **Place Details Essentials** (location field only) closing each session. No Geocoding API, no other Places fields.
- Without a browser key (OpenStreetMap fallback) there is no search box; locate and drag remain.
- Wording (Owner style rule, 2026-12-07): the staff field's placeholder is "Tempel link atau cari alamat" ("Tempel link atau koordinat" without a key); search states are one short sentence each (`placeTexts` in `checkout-shipping/logic.js`). A kecamatan is named only for a point within 30 km of the store (`NEAR_STORE_KM` in JS and `DeliveryPin`).

### Pin required inside the instant-courier areas (Owner 2026-12-07)

- `orders.shipping_quotes.pin_required_areas` lists `{kota, provinsi}` pairs (Palu, Kab. Sigi, Kab. Donggala in Sulawesi Tengah). `DeliveryPin::requiredFor()` compares a kelurahan row's own `kota` and `provinsi` exactly; no label regex. The service-area box cannot decide this (it is lat/lng, and kelurahan rows have no coordinates).
- The checkout and the order link's shared address block post `pin_latitude`/`pin_longitude` with every courier. `DeliveryPin::deliveryRules()` makes them required when the destination is covered, excluded for pickup, any readable point otherwise, never on the store. The pin becomes `location_url` also with J&T; an instant quote writes the same point.
- **Review 2026-12-07:** "covered" is decided on the server from what it resolved (`DeliveryPin::requiredForDestination`), never from the posted kode alone: the kelurahan counts only with the Biteship area this site resolved it to (`WilayahAreas::destination`); otherwise Biteship's own cached label of the posted area decides by its city and province (`requiredForLabel`); with no area the site can vouch for, Pengiriman Dalam Kota still needs the pin (it only exists in those areas), and an instant price needs none (it is priced to a pin, which becomes the order's). Biteship's own rows (when the list finds nothing, or a kelurahan has no Biteship area) carry `pin_required` from the same rule, and a J&T price must belong to the posted area. "Pin required" and "instant couriers offered" are separate checks in the browser (`pinCardFor`, `instantOffered`). "Ongkir dikonfirmasi admin" with a pin outside the instant box is Kirim ke luar kota (browser and server, `DeliveryPin::manualDelivery`), and staff forms always accept the pin an order already holds, so an older Dalam Kota order with such a pin can still be saved. Posted `district`/`subdistrict` are ignored with checkout pricing.
- The area lookup answers `pin_required` for a resolved kelurahan, so the card shows "Pin alamat *" and the browser stops a submit without a pin (capture listener before the page's own busy state). A pin outside `service_area` is kept: instant options are not requested (and `ShippingQuotes::answer` still refuses them), J&T stays.
- A Biteship row without a kelurahan (`kode`) keeps the earlier optional card around Palu/Sigi/Donggala; it is not covered by the rule.
- A refused checkout or order-link form now always returns to its page (`$redirectRoute`, `getRedirectUrl()`): the session's previous URL could be one of the page's JSON lookups, which showed raw JSON instead of the error (present on `main` since the area lookup existed).

### Staff "Cara menerima" and the pin outside Palu

- The staff forms (Buat pesanan → Isi sekarang, Data penerima, Ubah pesanan) show three radios with the existing `fulfillment` values instead of a select. Elements marked `data-show-for` (address, kode pos, Titik antar card) appear only for their choices; `resources/js/ui/order-fulfillment-choice.js` also blocks "Buat pesanan" in the browser while nothing is chosen. Server validation is unchanged (fulfillment is still required when staff fill in now, not on the link path).
- Kirim ke luar kota keeps the Titik antar card with its map, optional. Its point is validated only as readable coordinates or a Google URL (`MapsLink::anywhereRule()`), not against the Palu box, because it never feeds the instant courier. Pengiriman Dalam Kota keeps `MapsLink::rule()` (Palu box) and the ORD-28 store-radius guard.
- The card compares the shown point with `orders.shipping_quotes.service_area` and offers the other choice in a notice with "Ganti"; it never switches on its own.

## Consequences

- The table is reference data: about 84k rows, read-only, searched with `LIKE` on one lower-case column (SQLite locally, MySQL in production; around 20 ms per query locally). A future refresh is a new data file plus `qammaris:wilayah-import`; rows are never deleted by the import.
- J&T pricing still depends on Biteship's area; a kelurahan whose kecamatan Biteship names differently falls back to Biteship's own rows.
- The public `POST /titik-antar/baca` (Sharelok reader for customers, ORD-28) is no longer used by any page; it is left in place and recorded as a follow-up.
- Rollback: revert the release; the table can stay (unused) or be dropped by `migrate:rollback` of this one migration.
