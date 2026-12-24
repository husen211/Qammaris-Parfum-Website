# Qammaris Owner API v1: the Owner's assistant on the Website (OWNER-API-01)

Qammaris App is the only caller. It carries what the Owner asks their assistant (their own Claude, signed in at the App with the Owner account) to the Website, and runs it there as the Super Admin. Decision: [ADR-074](../architecture/decisions/ADR-074-owner-api-for-the-owners-assistant.md). Business rules stay where they are: this door runs the operations of the admin pages.

Base: `https://qammarisparfum.id/integrations/qammaris-app/owner/v1`. This is not the frozen [Order API v1](QAMMARIS_ORDER_API_V1.md); the two are versioned apart and this one has no OpenAPI file. The App and the Website are released by the same Owner, so a change here is additive or released on both sides.

## Requests

- Signed as in the Order API ([§3](QAMMARIS_ORDER_API_V1.md#3-autentikasi-layanan)): same client id, secret, timestamp window and headers.
- `?actor=<App user id>` on every request, inside the signed path. It must be in `QAMMARIS_APP_OWNER_IDS`.
- `Idempotency-Key` (16–128 of `[A-Za-z0-9_-]`) on every change. The same key and body answer again without a second effect; another body under a used key is refused. Once a customer's data is removed, the stored answers about them only say `redacted`.
  - Not needed for `shipping-quotes`, `biteship*` and `member-redemption*`: they call Biteship or the App halfway and keep their own reservation. After a timeout or `outcome_unknown`, read the order again before repeating one.
- 120 requests a minute, counted apart from the Order API and from what the Owner does on the admin pages. Body at most 64 KB; an image about 2 MB.
- An image is the whole body, with its own `Content-Type` (`image/jpeg`, `image/png`, `image/webp`).

## Answers

- Amounts are whole rupiah, in requests as well; times are store time (WITA) in ISO 8601.
- A change answers `{message, order|product|customer|brand|category}` with the state after it.
- An error answers `{error: {code, message, details?}, request_id}`. `message` can be shown as it is; a refusal of the shop's own rules is Indonesian, a plain form error can be English.

| Status | `code` | Meaning |
|---|---|---|
| 400 | `bad_request` | no usable `Idempotency-Key` |
| 401 | `invalid_signature`, `unknown_client`, `stale_timestamp` | the App's own credentials or clock |
| 403 | `action_not_allowed` | the actor is not a registered App Owner, or the operation is not allowed now, such as removing a customer with a running order; the message says which |
| 404 | `not_found`, `order_not_found` | |
| 409 | `revision_conflict` | somebody changed the order; `details.current_revision`. Read it again first |
| 409 | `invalid_transition` | the order, product or customer does not allow this now; the message says why |
| 409 | `idempotency_key_reused` | |
| 422 | `validation_failed` | `details.fields` |
| 503 | `outcome_unknown` | Biteship or the App did not answer, so it may have happened after all. A driver is booked again only after a look in Biteship (`checked_biteship`); points are sent again as they were |
| 413, 429, 503, 500 | `payload_too_large`, `rate_limited`, `unavailable`, `server_error` | |

## Orders

`{order}` is the number (`QAM-0091`), `order_id` or the internal id.

| Request | |
|---|---|
| `GET orders?status&search&page` | 20 a page. `status`: a filter of the admin list (`OnlineOrderList::FILTERS`), default `active`. `waiting` counts what waits for somebody |
| `GET orders/{order}` | Everything the admin page shows, also after closing: buyer, recipient, address, map link, money entries, history, member points (`member`), and the messages that fit now with their WhatsApp links (`messages`) |
| `POST orders` | `items[{variant_id, quantity}]`, `submission_token` (uuid, required; the same token answers with the order it made), `source`, and either nothing more (the customer fills in the order link) or `fill_customer: true` with `customer_name`, `customer_phone`, `fulfillment`, `packaging` and, for a delivery, `address`, `location_url` (local) or `wilayah_kode` (intercity). `customer_id` and `customer_address_id` reuse a saved customer |
| `GET areas?q=` | Kelurahan for `wilayah_kode` |
| `POST orders/{order}/shipping-quotes` | Courier prices for the order as it is, or with `items`, `fulfillment`, `location_url`, `wilayah_kode` for what it would become. Answers `for` (`order`, `change`), `options`, `message` |

Changes, all under `orders/{order}/v2/`. Each carries the `revision` it was decided on, except `customer-link`, `biteship/refresh`, `biteship/cancel` and issues.

| Path | Body |
|---|---|
| `PATCH details` | any of `customer_name`, `customer_phone`, `fulfillment`, `address`, `wilayah_kode`, `location_url`, `packaging`, `customer_note`, `staff_note`, `shipping_fee`, `shipping_payer`. What is not named stays; another `fulfillment` needs its own destination |
| `buyer` | `buyer_phone`, `buyer_name`, or `same: 1` for "the recipient ordered" |
| `confirm-website`, `preparation`, `delivery` | – |
| `customer-link` | – (the old link stops working) |
| `payments` | `amount`, `payment_method` (`transfer`, `qris`, `cash`), `reference` |
| `pack` | `packed: {line_id: quantity}` |
| `ubah` | any of `items[{line_id or variant_id, quantity}]` (the whole list after the change), `fulfillment`, `address`, `wilayah_kode`, `location_url`, `shipping_fee`, `shipping_payer`, `shipping_option`, `note`. Also answers `customer_message` |
| `shipping`, `shipping/quote` | `shipping_fee`, `shipping_payer`; or `option` from `shipping-quotes` |
| `courier-responsibility` | `responsibility` (`store`, `customer`) |
| `courier`, `courier-cost` | `provider`, `status` (`requested`, `arrived`), `reference`; `cost_amount`, `cost_payer` (`owner`, `cashier`, `customer`, `staff:<App id>`) |
| `biteship`, `biteship/refresh`, `biteship/cancel` | `courier` (`gojek`, `grab`), `checked_biteship`; `reason` |
| `jnt`, `jnt/qr` | `status`, `tracking_number`, cost as above; the QR photo as the body with `?revision=` |
| `handover` | `handed_to` (`customer`, `courier`, `customer_courier`) |
| `issues`, `issues/{id}/resolve` | `type`, `note`, `line_id`, `reported_quantity`; `note`. Also while the admin pages leave issues to the App (`QAMMARIS_ORDER_API_WEBSITE_ISSUES=false`) |
| `claims/{task}/release` | `reason` |
| `keep/{start,stock,extend,release}` | `hours`, `reason` |
| `customer`, `customer/address`, `customer/address/use` | `customer_id` or null; `label`; `customer_address_id` |
| `member-redemption`, `member-redemption/release` | `points`, `voucher_ids[]` |
| `adjustments`, `adjustments/{id}/{approve,reject}` | `direction` (`discount`, `surcharge`), `amount`, `reason`; `note` |
| `change-requests/{id}/{approve,reject}` | `note` |
| `kelebihan-bayar` | `refund_method`, `reference` |
| `cancel` | `reason`, `refund_due` when money came in |

Money entries under `orders/{order}/money/`: `refund-decision` (`refund_due`, `reason`), `refunds` (`amount`, `refund_method`, `reference`), `ledger/{entry}/reverse` (`reason`), `reconcile` (`received`, `refund_due`, `already_refunded`, `note`).

## Products

| Request | |
|---|---|
| `GET products?publication&availability&brand_id&sort&search&page` | 25 a page, the filters of the admin list. Archived products only with `publication=archived`. `variant_id` is what an order line names; `missing` says what keeps a draft from going live |
| `GET products/{id}` | adds text, notes, photos, `blockers`, the App product it follows (`app`) and links |
| `POST products` | `name`, `brand_id`, `category_id`, `description`, `gender`, `top_notes`, `middle_notes`, `base_notes` (comma lists), `size_ml`, `price`, `compare_at_price`, `sku`, `is_best_seller`. Always a draft |
| `PATCH products/{id}` | any of the same, and `availability_status` for a product without an App product. Never publishes. Notes are saved when one of the three is named, the offer when `size_ml`, `price` or `sku` is. A linked product keeps the App's price and availability |
| `POST products/{id}/publish`, `…/archive` | publishing answers 422 with what is missing |
| `POST products/{id}/photos?primary=1` | one image as the body (JPG, PNG, WebP; 2 MB; three per product) |
| `POST …/photos/{photo}/primary`, `…/move` (`direction`), `DELETE …/photos/{photo}` | the file stays in storage |
| `GET catalog` | brands, categories, and when the App feed last came in |
| `POST brands`, `PATCH brands/{id}`, `POST categories`, `PATCH categories/{id}` | `name`, `description`, `is_active` |
| `POST app-products/sync` | asks the App feed again, in the background (202) |

A new product normally starts in Qammaris App: its feed makes the draft here, with price and availability. `POST products` is for something that is not in the App.

## Customers

`GET customers?search&page` (25 a page), `GET customers/{id}` (also asks the App for `member_tier`), `PATCH customers/{id}` (`name`, `note`), `PATCH customers/{id}/addresses/{address}` (`label`, `fulfillment`, `address`, `location_url`, `wilayah_kode`), `POST …/addresses/{address}/archive`, and `POST customers/{id}/anonymize` with `confirm: "HAPUS"`, which removes the person's data for good.

## Not here

Staff accounts, bank accounts and QRIS, store information, Journal, imports, quiz, maintenance pages, actions of old ORD-01 orders, and pairing a product by hand with another App product.

## Tests

`OwnerApiOrderTest`, `OwnerApiCatalogTest`, `OwnerApiCustomerTest`. One of them fails when an order action of the admin pages is missing here.
