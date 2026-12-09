# r4.7 — The member an order counts for, and the ongkir a tier waived (schema change, DRAFT)

Status: **DRAFT (2026-12-09)**, Website side only. Additive: the App runtime ignores fields it does not know, so the Website can release it before the App reads it. The App adopts a byte-identical copy of the OpenAPI file when it starts reading the fields.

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

Only `GET /orders/{id}` and the `order` in write responses carry the fields. `GET /orders` (summaries) and webhooks are unchanged and carry no number.

## Rules (Website)

`member.phone`:

- Digits with the country code (`6281234567890`), the same form the Website sends to `POST /members/benefits`. Not `recipient.phone`, which stays as typed.
- It is the **first number the order got**: the number typed at checkout, the number staff entered, or the first number the customer typed on the link of an order staff made without one. Stored on the order (`online_orders.member_phone`).
- Staff move it by changing the order's number themselves or by approving a change request. A number the customer changes on the order link is only the recipient's and does not move it.
- `null` when the order has no number yet, and whenever `fulfillment.recipient` is `null`: 30 days after the order closed, and after the customer's data was removed on request (the column is cleared then).
- An order from before the column has none stored; the API answers with the order's own number and stores it the next time the number changes.
- It does not depend on the `ORDERS_MEMBER_BENEFITS` switch.

`totals.shipping_benefit`:

- Present while the order's ongkir is still the free one a member tier gave: `shipping_charge` is then 0. `waived` is what the customer would have paid, in whole rupiah.
- `kind` `member_free_local_shipping`: website checkout, instant courier inside Kota Palu. `kind` `member_free_shipping`: an order staff made, any courier.
- `null` otherwise, also when the price was dropped or replaced later.
- Not reported: an ongkir staff typed that became "Gratis ongkir (ditanggung toko)" for a member. It has no priced option to carry the amount; the tier is in the order history only, and the courier cost reaches the App as a Website cost (r4.5) as before.

## What the App must do

- Count a paid order's goods for the member with `member.phone`, from its own `online_order_sales` ledger. A number that is no member counts for nobody; the Website does not create members.
- Resolve the number to its own member when it records the sale and keep that. A later `null` (recipient removed) does not undo a sale already counted.
- A number can change between two reads while the order is open (staff corrected it). The App follows the number of the revision it records the sale from.
- `shipping_benefit` is information for reports; it changes no total. `total` already excludes the waived ongkir.

## Evidence (Website)

`tests/Feature/OrderApiMemberPhoneTest.php`: first number; customer change on the link does not move it; staff change and approved change request do; an order from before the column; no number; gone with the recipient; the waived ongkir named for both kinds and gone when the price is dropped. `OrderCustomerDirectoryTest`: removed with the customer's data. Every API test validates responses against the r4.7 schema.
