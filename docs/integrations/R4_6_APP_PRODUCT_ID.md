# r4.6 — App product UUID on every order line (schema change, DRAFT)

**2026-12-19:** served by production (current OpenAPI `1.0.0-rc.4.8`); the file name no longer says DRAFT. The status below is the record of how it was agreed.

Status: **DRAFT (2026-12-02)**, Website side only. Additive: the App runtime ignores fields it does not know, so the Website can release it before the App reads it. The App adopts a byte-identical copy of the OpenAPI file when it starts reading the field.

Origin: Owner decision 2026-12-02 (relayed by the App orchestrator): the store moves from the Majoo cashier to Qammaris POS around 15 Dec 2026. Paid Website orders are marked paid on the Website only and are not recorded in the POS. The App deducts stock for Website orders itself (`online-order.stock.ts`, locked per `line_id` + `revision`) and needs the App product behind each line, which `product_id` (a Website catalog ID) does not give.

## Change

| | r4.5 | r4.6 |
|---|---|---|
| `Order.items[]` required | `line_id, product_id, variant_id, brand, name, volume_ml, unit_price, quantity, line_total` | adds `app_product_id` |
| `items[].app_product_id` | – | UUID string \| null |
| OpenAPI `info.version` | `1.0.0-rc.4.5` | `1.0.0-rc.4.6` |
| OpenAPI sha256 | `af70e965…f652d` | see `tests/Unit/OrderApiContractTest.php` |

Only `GET /orders/{id}` and the `order` in write responses carry items. `GET /orders` (summaries) and webhooks are unchanged.

## Rules (Website)

- `app_product_id` = `external_product_id` of the line's current Website product identity with provider `qammaris_app`.
- It is read when the order is served, not snapshotted on the line. When an App draft follows an App merge (CAT-APP-MERGE-01, `FollowQammarisAppMerge`), older order lines report the surviving UUID.
- `null` when the product has no App identity (Shopee-only or manual product) or the catalog product no longer exists. `product_id` stays the historical Website catalog ID.
- One query loads the products and one loads their App identities, however many lines the order has.

## What the App must do

- Read `app_product_id` per line; treat `null` as "not an App product" (no stock deduction, show the line name).
- A line's UUID can change between two reads after an App merge; the App's own merge map resolves the old UUID to the same product.
- `payment.recorded_in_majoo` stays in the contract. Before the cutover, `true` means the stock was already deducted in Majoo. Its removal is a later change agreed by both sides (Website backlog POS-04).

## Evidence (Website)

`tests/Feature/OrderApiAppProductIdTest.php`: linked line → UUID; Shopee-only, manual and deleted product → `null`; merged product → the UUID it holds now; the same number of queries for a 2-line and a 30-line order. Every API test validates responses against the r4.6 schema.
