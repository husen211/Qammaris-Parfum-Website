# ADR-066 — Staff name a luar kota destination by kelurahan

Status: accepted (ORD-33, Owner 2026-12-07 "Ya, samakan", card #225, relayed by the Website orchestrator). Not released. Builds on ORD-30 (ADR-064) and includes PR #224.

## Context

Since ORD-30 the checkout names its destination with one search over the kelurahan table (`wilayah_kelurahan`), and J&T is priced to the Biteship area of that kelurahan. Staff forms still asked "Kode pos (opsional)" for "Kirim ke luar kota" and priced J&T to that postcode (`ShippingQuotes::jntToPostcode`), so a staff order and a website order to the same place could get different prices, and a mistyped postcode was priced silently.

## Decision

- **One field, the checkout's search.** Wherever staff choose "Kirim ke luar kota" (Buat pesanan → Isi sekarang, Data penerima, Ubah pesanan, a customer's saved address), "Daerah pengiriman" replaces the postcode. The dialog is the checkout's (`partials/area-dialog`); the search, list and keyboard code moved to `resources/js/checkout-shipping/area-search.js` and serves both the checkout and `resources/js/ui/order-area-field.js`. Staff search through `GET admin/orders/wilayah` (`admin.orders.areas`, `orders.manage`, limiter `staff-area` 60/min per user), which answers the same rows plus whether the kelurahan is where Dalam Kota applies.
- **Only the kelurahan code is stored.** Additive nullable `wilayah_kode` on `online_orders` and `customer_addresses`. The server checks the code against its own table (`StaffDestinationRules`), and the models fill postcode, kecamatan and kelurahan from that row on save. A postcode posted by the browser is never kept.
- **J&T to the area.** `ShippingQuotes::jntToDestination()` resolves the kelurahan to its Biteship area with `WilayahAreas::resolve()` (as the checkout does) and prices `jnt()`. A kelurahan Biteship has no area for, and an older order without a kelurahan, are priced to the postcode (`jntToPostcode`, kept as the fallback). Changing the kelurahan drops a chosen J&T price.
- **Required, except for older destinations.** For luar kota the kelurahan is required. An order or saved address from before ORD-33 (luar kota, no kelurahan) still opens and saves with its postcode while its address text is unchanged; the field shows "Kode pos tercatat: …". Changing the address, or choosing luar kota anew, asks for a kelurahan.
- **No silent switch.** A kelurahan in Kota Palu, Kab. Sigi or Kab. Donggala (`pin_required_areas`) chosen with "Kirim ke luar kota" shows the existing coverage notice "Daerah ini di sekitar Palu. Ganti ke Pengiriman Dalam Kota?" with [Ganti].
- Dalam Kota, Ambil di toko, the pin card and its notices are unchanged.
- **Other ways of receiving (review 2026-12-07).** Dalam Kota keeps the kelurahan and the postcode the checkout stored, in Data penerima and Ubah pesanan, so a staff note still saves after handover. Before this, main cleared a Dalam Kota postcode on every save, which made the handed-over order refuse it. Ambil di toko clears both, and so does a change from luar kota to Dalam Kota, because a luar kota destination is not a Dalam Kota one.

## Consequences

- Staff and website J&T prices to the same kelurahan come from the same Biteship area.
- Each pick on Pembayaran or Ubah pesanan may call Biteship's area search once per kelurahan (cached by `WilayahAreas` as for the checkout).
- The migration `2026_12_08_100000_add_wilayah_kode_to_orders_and_addresses` is listed in `tools/hostinger/auto-migrations.txt`, so the deploy runs it.
- Orders and addresses anonymized under ORD-05 also lose `wilayah_kode`; a change request that moves the address or the way of receiving clears it.
