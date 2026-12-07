# ADR-065 — The website order is made at the payment step

Status: accepted (ORD-32, Owner 2026-12-07, card #220, relayed by the Website orchestrator). Not released. Builds on ORD-30 (ADR-064, PR #218); both PRs are released together.

## Context

Since ORD-13 (ADR-057) a priced checkout made the order first and let the customer pick transfer or QRIS afterwards on `/pesanan/{token}`. The Owner wants the order to exist only once the customer has chosen how to pay and pressed pay, like kliketc.com ("Langkah 1 Info pengiriman / Langkah 2 Metode pembayaran"), so an order is never left behind by a customer who stopped before choosing.

## Decision

- **Two steps on one page** (`cart.checkout`), only with checkout pricing on (`ShippingQuotes::enabled()` and the website checkout): "1 Pengiriman · 2 Pembayaran". Step 1 is the ORD-30 form; its button "Pilih pembayaran" runs the browser checks (required fields, the ORD-30 pin rule, a courier) and opens step 2 without sending anything. Step 2 has a recap with "Ubah", the ways to pay (none preselected), the total and "Bayar". `history.pushState` makes Back return to step 1. Only "Bayar" posts `/checkout`.
- **The server requires the way to pay.** `CheckoutRequest` validates `payment_preference` against `PaymentMethods::available()`: transfer always, QRIS only while the store QRIS image exists. The same helper now backs `OnlineOrderController::pay` and the new "Ganti metode pembayaran" route, so a method is never offered in one place and refused in another. A refused submit returns to step 2 when only the way to pay was wrong, else to step 1.
- **One operation.** `CreateOnlineOrder::fromWebsiteCheckout` already stores `payment_preference` inside the order's transaction; nothing is saved before it. The stock-check case (2+ pieces, or ongkir confirmed by staff) keeps "Pesan & minta cek stok" and stores the preference too; paying still waits for staff.
- **The order page shows the chosen way alone**: QRIS as an image scannable on the page (full width up to 320px, "Simpan gambar QRIS" secondary), or transfer with bank, number, holder and copy buttons; then the existing proof-to-WhatsApp button. "Ganti metode pembayaran" (`POST /pesanan/{token}/cara-bayar`, throttled) saves another available way through `OnlineOrderDetails::choosePaymentByCustomer` without opening WhatsApp; it is refused once paid (and not shown when paid or cancelled). Orders without a preference keep the old chooser.
- **Logos.** Real logo files only, no generic icons: BRI from `public/images/partners/bri.svg`; QRIS from the official ASPI file `public/images/partners/qris.png` (source in `docs/licenses/partner-logos.txt`). That file is a white mark on transparent, so it is shown unaltered on a dark tile 20px high, the BRI logo's height.
- The non-priced checkout (pricing off) is unchanged: one step, preference required as before.

## Consequences

- An abandoned step 2 leaves no order and no WhatsApp message; the checkout key is still used once, so a double tap on "Bayar" returns the same order.
- Without JavaScript, "Pilih pembayaran" submits directly, the server refuses the missing preference and reopens on step 2, so the order can still be placed.
- **QRIS logo.** Downloaded with the Owner's approval (2026-12-07) from `https://aspi-indonesia.or.id/files/2021/12/QRIS-logo.png` (PNG 193 × 72, 581 bytes), registered in `PartnerLogos`, source and checksum in `docs/licenses/partner-logos.txt`. The dark tile is this ADR's choice for a white-only file; a dark-on-light official file would replace it without the tile.

## Review 2026-12-07

- Any step 1 problem found while step 2 is shown (no courier after a requote, the pin, a browser "required" check) opens step 1 first, then its field takes the focus (`checkout-step-back`; an `invalid` listener reopens step 1 and asks the browser to report again). The step 2 history entry becomes step 1.
- Browser Forward to step 2 runs the step 1 check first (`checkout-step-check`: field validity, a courier, the pin); entries without a step (the skip link's `#main-content`) are ignored.
- A submit within 400 ms of a step change is ignored, so a double tap on "Pilih pembayaran" never presses "Bayar".
- The page intercepts step 1 only once `checkout-steps.js` has marked the form ready (`data-steps-ready`); without it the form posts and the server reopens on step 2.
- `choosePaymentByCustomer` checks `customerCanPay()` again on the locked row. A refused "Ganti metode pembayaran" returns to the order page with the reason by the chosen method. When the chosen way is no longer offered (QRIS image removed), the customer sees the chooser again and staff see the pick with a note (`admin.orders.v2._preference-unavailable`).
- Unchanged: Majoo / `ORDERS_MAJOO_CASHIER`, the payment-accounts admin, "Tandai Lunas".
