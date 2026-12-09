# r4.7 — The member an order counts for, and the ongkir a tier waived (schema change, DRAFT)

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
- `null` when the order has no usable number, and whenever `fulfillment.recipient` is `null`: 30 days after the order closed, and after the customer's data was removed on request.
- A number typed without `0` or `62` in front (`812…`) is sent as typed and matches no member.
- It does not depend on the `ORDERS_MEMBER_BENEFITS` switch.

`totals.shipping_benefit`:

- Present while the order's ongkir is still the free one a member tier gave: `shipping_charge` is then 0. `waived` is what the customer would have paid, in whole rupiah.
- `kind` `member_free_local_shipping`: website checkout, instant courier inside Kota Palu. `kind` `member_free_shipping`: an order staff made, any courier.
- `null` otherwise, also when the price was dropped or replaced later.
- Not reported: an ongkir staff typed that became "Gratis ongkir (ditanggung toko)" for a member. It has no priced option to carry the amount; the tier is in the order history only, and the courier cost reaches the App as a Website cost (r4.5) as before.

## What the App must do

- Count a paid order's goods for the member with `member.phone`, from its own `online_order_sales` ledger. A number that is no member counts for nobody; the Website does not create members.
- Resolve the number to its own member when it records the sale and keep that. A later `null` (recipient removed) does not undo a sale already counted.
- A number can change between two reads while the order is open. The App follows the number of the revision it records the sale from.
- `shipping_benefit` is information for reports; it changes no total. `total` already excludes the waived ongkir. Its `tier` describes the waiver when the ongkir was priced, not the member: a checkout price kept after the order's number changed still names the tier of the number it was priced for.
- A write response stored before this release replays without the new fields until it is pruned.
- Write responses stored for idempotency replay hold the order as it was served, with `member.phone` beside the existing `recipient.phone`, until they are pruned.

## Evidence (Website)

`tests/Feature/OrderApiMemberPhoneTest.php`: the number as digits; follows a change by the customer and by staff; no number; gone with the recipient and with the customer's data; the waived ongkir named for both kinds and gone when the price is dropped. Every API test validates responses against the r4.7 schema.
