# Order API r4.8 draft: points and App vouchers used on an order (MEMBER-02 step 4)

**2026-12-19:** served by production (current OpenAPI `1.0.0-rc.4.8`); the file name no longer says DRAFT. The status below is the record of how it was agreed.

Owner 2026-12-13 (relayed by the project coordinator). Additive; OpenAPI `1.0.0-rc.4.8`. App side: plan 0040 in the App repository (task QRM-877).

## What staff do

On an order staff made from a WhatsApp chat, the box **Poin & voucher member** shows the member of the order's number (name, tier, balance, App vouchers usable today). Staff type points or press **Pakai semua**, tick vouchers and press **Pakai**; **Lepas** gives everything back. Switch `ORDERS_MEMBER_REDEEM` (default off).

## Calls to Qammaris App (machine key, admin pages only)

| Call | When | Answer used |
| --- | --- | --- |
| `POST /members/wallet` `{phone, order_id}` | every staff page view where points can be used | name, tier, `points.balance` / `points.applied`, `vouchers[]` with `applied` |
| `PUT /orders/{order_id}/member-redemption` `{order_number, phone, goods_total, points, voucher_ids, actor_name}` | Pakai | `points`, `points_discount`, `vouchers[{id, kind, label, discount}]`, `voucher_discount`, `discount`, `balance_after` |
| `DELETE /orders/{order_id}/member-redemption` `{actor_name}` | Lepas | `released`, `balance_after` |

- `order_id` is the order's `id` in this API (its public id). `phone` is the order's number as digits (`member.phone`). `goods_total` = goods after the other approved discounts, without ongkir and paperbag, whole rupiah.
- PUT is declarative: what is not asked any more goes back. A 4xx answer (e.g. `409 POINTS_INSUFFICIENT`), or a 503 with the App's own `MEMBER_BENEFITS_DISABLED` / `WEBSITE_SYNC_DISABLED`, means the App changed nothing. No answer, a broken body or any other 5xx means the App may or may not have applied it: the order keeps `member_redemption_pending.unsure`, payment and packing are refused until a Pakai or Lepas gets a clear answer (both idempotent at the App).
- The Website sends a PUT while the order is open and not packed, also after a payment. While points or vouchers are on the order and it is not packed, changing the goods and price adjustments are refused on the Website (ongkir may change), so `goods_total` only changes through a new PUT. After packing (`ORDER_LOCKED`) a Potongan may still lower the order total; changing the goods is refused until a cancel.
- Cancelling the order calls nothing: the App releases when it reads the cancelled order. Returns are settled by the App from its own sales ledger.

## Order API

`totals.member_redemption`: `null` or `{points, points_discount, voucher_ids, voucher_discount, discount}`, read from the stored App answer. The discount is already inside `totals.adjustments` (one approved adjustment of kind `member_redemption`), so `total` and the App's online sales ledger count it as before. The App's redemption record stays the ledger; this field is information.

## Website data

- `online_order_adjustments.kind` (`member_redemption` or null) and `details` (the App's answer plus a keyed hash of the number it was used for).
- `online_orders.member_redemption_pending`: the request being sent, with `unsure` once an answer went missing.
- Migration `2026_12_13_100000_add_member_redemption_to_online_orders` (nullable columns, listed for the automatic deploy).
