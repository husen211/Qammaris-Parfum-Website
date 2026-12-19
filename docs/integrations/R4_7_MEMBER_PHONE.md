# r4.7 — The member an order counts for, and the ongkir a tier waived (schema change, DRAFT)

**2026-12-19:** served by production (current OpenAPI `1.0.0-rc.4.8`); the file name no longer says DRAFT. The status below is the record of how it was agreed.

Status: **DRAFT (2026-12-09)**, Website side only; served by production since 2026-12-09 (PR #234). The App confirmed on 2026-12-09 that it tolerates the new fields; it does not read them yet. Additive in the same way as r4.4 to r4.6, which were each released before the App read them: the App runtime ignores fields it does not know. The App adopts a byte-identical copy of the OpenAPI file when it starts reading the fields.

Origin: Owner decision 2026-12-09 (member tiers, Website backlog MEMBER-01, [ADR-067](../architecture/decisions/ADR-067-member-identity-by-whatsapp-number.md)): Website and App members are one, known by the WhatsApp number, and a paid Website order adds to that member's tier spend. Spend only: no points and no stamps.

## Change

| | r4.6 | r4.7 |
|---|---|---|
| `Order` required | … `totals, payment` … | adds `member` |
| `Order.member` | – | `{ "phone": string \| null }` |
| `Order.totals` required | `subtotal, adjustments, shipping_charge, packaging_fee, total` | adds `shipping_benefit` |
| `totals.shipping_benefit` | – | `null` or `ShippingBenefit` `{kind, tier, waived}` |
| OpenAPI `info.version` | `1.0.0-rc.4.6` | `1.0.0-rc.4.7` |
| OpenAPI sha256 | `a7a329ce…b166c` | see `tests/Unit/OrderApiContractTest.php` |

Only `GET /orders/{id}` and the `order` in write responses carry the fields. `GET /orders` (summaries) and webhooks are unchanged and carry no number. No database change.

## Rules (Website)

`member.phone`:

- The order's own number as digits, a leading `0` replaced by `62` (`0812 3456 7890` → `6281234567890`): the form the Website sends to `POST /members/benefits`. `recipient.phone` stays as typed.
- It follows the order's number. When staff or the customer change the number, a later read names the new one.
- `null` when the order has no usable number, and after the customer's data was removed on request (the order then has no number at all).
- **A completed order keeps it after the recipient is hidden** (30 days after closing; changed 2026-12-10). Owner 2026-12-10: Website orders from before the member link count for the tier too, so the App must be able to read whose each past order was. `fulfillment.recipient` (name, address, the number as typed) is still `null` after the 30 days.
- A cancelled order counts for nothing: once its recipient is hidden, `member.phone` is `null` as well.
- A number typed without `0` or `62` in front (`812…`) is sent as typed and matches no member.
- It does not depend on the `ORDERS_MEMBER_BENEFITS` switch.

`totals.shipping_benefit`:

- Present while the order's ongkir is still the free one a member tier gave: `shipping_charge` is then 0. `waived` is what the customer would have paid, in whole rupiah.
- `kind` `member_free_local_shipping`: website checkout, instant courier inside Kota Palu. `kind` `member_free_shipping`: an order staff made, any courier.
- `null` otherwise, also when the price was dropped or replaced later.
- Not reported: an ongkir staff typed that became "Gratis ongkir (ditanggung toko)" for a member. It has no priced option to carry the amount; the tier is in the order history only, and the courier cost reaches the App as a Website cost (r4.5) as before.

## What the App must do

- Count a paid order's goods for the member with `member.phone`, from its own `online_order_sales` ledger. A number that is no member counts for nobody here; the Website never creates members itself (since MEMBER-02 the App makes a buyer who is not a member yet an App member when it records the order, App QRM-873).
- Resolve the number to its own member when it records the sale and keep only that: the App never stores, caches or logs the number itself. A later `null` (the customer's data was removed, or the order was cancelled) does not undo a sale already counted.
- A number can change between two reads while the order is open. The App follows the number of the revision it records the sale from.
- `shipping_benefit` is information for reports; it changes no total. `total` already excludes the waived ongkir. Its `tier` describes the waiver when the ongkir was priced, not the member: a checkout price kept after the order's number changed still names the tier of the number it was priced for.
- A write response stored before this release replays without the new fields until it is pruned.
- Write responses stored for idempotency replay hold the order as it was served, with `member.phone` beside the existing `recipient.phone`, until they are pruned.

## Counting past orders (Owner 2026-12-10)

The App does this itself, through this API, on the night the store moves to Qammaris POS. The Website writes nothing.

- Page `GET /orders?lifecycle=completed`, read each `GET /orders/{id}`, and count the goods of a paid order for the member with `member.phone`, by the same rule as a new order.
- The App takes its backup, runs a dry run first and shows the Owner how many members change before it writes.
- An order whose customer's data was removed has no number and counts for nobody.
- Known limit: data removal clears the orders linked to that customer. A completed order that carries the same number but is linked to another customer, or to none, keeps it; before 2026-12-10 the API stopped answering it after 30 days, now it does not. Staff clear such an order's number by hand when a removal is asked for.
- `payment.recorded_in_majoo` is on every order whatever its age; the App uses it to leave out orders whose sale is already in the Majoo history.

## Evidence (Website)

`tests/Feature/OrderApiMemberPhoneTest.php`: the number as digits; follows a change by the customer and by staff; no number; kept on a completed order after the recipient is hidden, gone on a cancelled one and with the customer's data; the waived ongkir named for both kinds and gone when the price is dropped. Every API test validates responses against the r4.7 schema.
