# ADR-071 — The cart refuses a quantity above Qammaris App stock

Status: accepted within STOCK-01 (Owner 2026-12-18, project thread "Tolak checkout Website melebihi stok").

## Context

The Owner tested a checkout of 16 bottles of a product with far less on the shelf: the Website accepted it and only showed "Stok dicek admin dulu". He wants no one to be able to order (and pay) more than the store has, without showing the stock number: ordering 5 of 5 works, 6 of 5 does not. Since the POS cutover Qammaris App keeps the real shelf count in MySQL (`products.stock_qty`), but the feed only sends Tersedia/Habis, and the Website rule was "quantity is not a reservation or proof of stock".

## Decision

- **Live check, not a stored number.** A new App endpoint `POST /api/public/v1/products/stock` (same machine key as the feed) answers the shelf count per App UUID (negative = 0; unknown, inactive or merged = null; Mongo catalog = 503). The Website asks it when a product is added, a quantity raised, checkout opened and the order made. Nothing is stored on the Website, so a stale feed cannot let an order through.
- **Free stock = shelf minus confirmed orders still on the shelf.** The App cuts stock for a Website order only when it is packed, handed over or its keep is set aside. An `active` order (confirmed by Staff Order) before that point still needs its goods, so the Website subtracts those quantities itself (it owns the order data). Draft checkouts are not counted: no reservation for orders nobody confirmed; Staff Order still checks stock at Konfirmasi, and unpaid orders expire after 48 hours. (Changed by STOCK-02: App-confirmed draft lines are counted, see Consequences.)
- **The customer sees only "Stok tidak cukup" / "Stok habis"**, never the number. Lowering a quantity is always allowed so a cart above stock can be fixed.
- **Fail open.** If the App does not answer (or answers another shape), the switch `ORDERS_STOCK_CHECK` is off, or the product is not linked to the App, nothing is refused and the earlier flow (admin checks stock for 2 pcs or more) stays. Losing sales during an App outage was judged worse than a rare manual stock check.

## Alternatives not taken

- **Numeric stock in the product feed.** Feed delay (scheduler, safe delay) would leave minutes where the stored number is wrong; it also spreads a number the Owner does not want shown.
- **Reserving stock at checkout.** Abandoned checkouts would block real buyers and the POS, and the App does not model website reservations.
- **Refusing when the App is down.** Would stop all Website orders during an App outage.

## Consequences

- One small App call per cart change/checkout; the App sees only UUIDs.
- The POS can still sell the last bottle while a confirmed Website order waits to be packed (the App does not know about the hold); that case is unchanged.
- STOCK-02 (Owner 2026-12-18, "gaperlu cekstokk hpus aja"): a checked quantity pays directly. `CheckoutStock::review()` returns the lines the App actually answered and that fit; the order saves that per line (`online_order_items.stock_checked`, additive column, default false). A line of 2 pcs or more waits for the admin stock check unless it is saved as checked (`OnlineOrderItem::needsStockCheck()`), so an App outage, a manual product, the switch off or an order from before STOCK-02 keeps the admin check, and a later App link or switch change never re-decides an existing order. A draft counts in the held quantity once money came in (until confirmed), or while it has an App-checked line or may be paid: for the ORD-15 window from creation (48 h if that is off) or until its ORD-15 deadline plus 15 minutes for the sweep, whichever is later; never longer, even with the sweep off. Only drafts inside that window (or with money in) are loaded on each cart check. A customer who checks out the last bottles and starts a second checkout is refused until the first draft lapses; their first order still holds them. So two customers cannot both be offered payment for the last bottles, a checked draft waiting for ongkir keeps its bottles, and a draft nobody checked holds nothing. Anyone can hold stock for up to the ORD-15 window by placing payable checkouts; checkout is rate-limited per client and staff can cancel such drafts. Staff raising a checked line's quantity clears its flag, so the admin check comes back. Two orders submitted in the same instant can still both pass (no lock); Konfirmasi remains the backstop.
- STOCK-03 (Owner 2026-12-24): orders made or changed by staff are **not** refused above stock, because the shelf can hold more than the system says and a refusal there loses a real sale. Staff see the App's count as a small note beside a quantity above it (`CheckoutStock::forStaff()`); customers still never see a number.
- STOCK-04 (Owner 2026-12-24): the catalog keeps saying Tersedia while a Website order holds the last bottle, because asking the App on every page view would cost a call per visitor. A browser refused with nothing left sees that product as sold out, with "Kabari saya", until the App says a bottle is free.
