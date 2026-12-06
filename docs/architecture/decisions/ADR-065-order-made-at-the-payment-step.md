# ADR-065 — The website order is made at the payment step

Status: accepted (ORD-32, Owner 2026-12-07, card #220, relayed by the Website orchestrator). Not released. Builds on ORD-30 (ADR-064, PR #218); both PRs are released together.

## Context

Since ORD-13 (ADR-057) a priced checkout made the order first and let the customer pick transfer or QRIS afterwards on `/pesanan/{token}`. The Owner wants the order to exist only once the customer has chosen how to pay and pressed pay, like kliketc.com ("Langkah 1 Info pengiriman / Langkah 2 Metode pembayaran"), so an order is never left behind by a customer who stopped before choosing.

## Decision

- **Two steps on one page** (`cart.checkout`), only with checkout pricing on (`ShippingQuotes::enabled()` and the website checkout): "1 Pengiriman · 2 Pembayaran". Step 1 is the ORD-30 form; its button "Pilih pembayaran" runs the browser checks (required fields, the ORD-30 pin rule, a courier) and opens step 2 without sending anything. Step 2 has a recap with "Ubah", the ways to pay (none preselected), the total and "Bayar". `history.pushState` makes Back return to step 1. Only "Bayar" posts `/checkout`.
- **The server requires the way to pay.** `CheckoutRequest` validates `payment_preference` against `PaymentMethods::available()`: transfer always, QRIS only while the store QRIS image exists. The same helper now backs `OnlineOrderController::pay` and the new "Ganti metode pembayaran" route, so a method is never offered in one place and refused in another. A refused submit returns to step 2 when only the way to pay was wrong, else to step 1.
- **One operation.** `CreateOnlineOrder::fromWebsiteCheckout` already stores `payment_preference` inside the order's transaction; nothing is saved before it. The stock-check case (2+ pieces, or ongkir confirmed by staff) keeps "Pesan & minta cek stok" and stores the preference too; paying still waits for staff.
- **The order page shows the chosen way alone**: QRIS as an image scannable on the page (full width up to 320px, "Simpan gambar QRIS" secondary), or transfer with bank, number, holder and copy buttons; then the existing proof-to-WhatsApp button. "Ganti metode pembayaran" (`POST /pesanan/{token}/cara-bayar`, throttled) saves another available way through `OnlineOrderDetails::choosePaymentByCustomer` without opening WhatsApp; it is refused once paid (and not shown when paid or cancelled). Orders without a preference keep the old chooser.
- **Logos.** Real logo files only, no generic icons: BRI from `public/images/partners/bri.svg`. The QRIS logo waits for an official file (see Consequences).
- The non-priced checkout (pricing off) is unchanged: one step, preference required as before.

## Consequences

- An abandoned step 2 leaves no order and no WhatsApp message; the checkout key is still used once, so a double tap on "Bayar" returns the same order.
- Without JavaScript, "Pilih pembayaran" submits directly, the server refuses the missing preference and reopens on step 2, so the order can still be placed.
- **QRIS logo pending.** The official logo is published by ASPI on its QRIS page (`https://aspi-indonesia.or.id/files/2021/12/QRIS-logo.png`, PNG 193 × 72). Downloading it needs the Owner's approval; until then `PartnerLogos` has no `qris` entry and the choice reads "QRIS" as text. When approved: save it as `public/images/partners/qris.png`, register `'qris' => 'qris.png'`, and record the source in `docs/licenses/partner-logos.txt`.
- Unchanged: Majoo / `ORDERS_MAJOO_CASHIER`, the payment-accounts admin, "Tandai Lunas".
