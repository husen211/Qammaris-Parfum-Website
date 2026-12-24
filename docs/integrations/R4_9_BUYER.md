# Order API r4.9: who ordered, when that is not the recipient (MEMBER-03)

Owner 2026-12-24 (relayed by the project coordinator): the buyer and the recipient of an order are two people when it is a gift. Points, stamps, tier and order notices belong to the buyer, because they pay; the courier and the label use the recipient. Additive; OpenAPI `1.0.0-rc.4.9`. App side: QRM-1058, live before the Website sends the field (App version 1.2.0, ADR 0058 in the App repository).

## Change

| | r4.8 | r4.9 |
|---|---|---|
| `Order` required | … `totals, member, payment` … | adds `buyer` |
| `Order.buyer` | – | `null` or `Buyer` `{name, phone}` |
| `Order.member.phone` | the order's own number | the buyer's number; the same as before while the buyer is the recipient |
| OpenAPI `info.version` | `1.0.0-rc.4.8` | `1.0.0-rc.4.9` |

Only `GET /orders/{id}` and the `order` in write responses carry the field. `GET /orders` (summaries, `recipient_display`) and webhooks are unchanged.

## Rules (Website)

- `buyer` is `null` while the recipient ordered for themselves, so every order from before this release reads as it did.
- `phone` is digits (`62…`), the same number as `member.phone`. `name` is `null` while only the number is known (the customer ticked "Kirim ke orang lain" and typed their own number); it is never filled with the recipient's name.
- `buyer` is hidden together with `fulfillment.recipient` (30 days after closing, and when the customer's data is removed). A completed order keeps `member.phone`, now the buyer's.
- The buyer can change while the order lives: the customer or staff name another one. A new revision and webhook follow like any other change. After handover only a Super Admin changes it, also on a closed order, so the App must follow a later number.
- `fulfillment.recipient` is always the person who gets the parcel. Courier, label and pickup use it, never the buyer.

## What the App does

- Counts goods, points and stamps for `member.phone`. When the number changes on an order already recorded, the old member goes back to 0 and the new one gets them.
- Makes a buyer who is not a member yet a member only with `buyer.name`; without it the order counts for nobody until staff fill the name in. It never makes a member with the recipient's name for the buyer's number.
- Shows Pemesan and Penerima apart on the order, and keeps neither in its database.

## Evidence (Website)

`tests/Feature/OrderBuyerTest.php`: the field for a checkout, a staff order and a correction; hidden with the recipient; every API test validates responses against the r4.9 schema.
