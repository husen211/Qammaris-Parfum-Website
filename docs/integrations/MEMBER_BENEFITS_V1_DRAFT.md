# Member benefits lookup v1 — Website asks the App for a member tier

Status: in production since the POS cutover night (2026-12-12), behind `ORDERS_MEMBER_BENEFITS` ([MEMBER-01](../planning/BACKLOG.md), [ADR-067](../architecture/decisions/ADR-067-member-identity-by-whatsapp-number.md)). Shape agreed with the App (plan 0038, Fase 5) on 2026-12-09; the file name still says DRAFT because other documents link to it.

Origin: Owner 2026-12-09. Members of the Website and of Qammaris App become one identity, known by the WhatsApp number. The App owns members and tiers; the Website asks, so a member's free local ongkir can be given at checkout.

## Request

```text
POST {QAMMARIS_APP_BASE_URL}/members/benefits        (https://api.qammarisapp.com/api/public/v1/members/benefits)
X-Api-Key: <QAMMARIS_APP_API_KEY>                    (the machine key of the product feed; App env WEBSITE_API_KEY)
Content-Type: application/json

{"phone":"62812xxxxxxxx"}
```

- POST, so the number is never part of a URL or an access log.
- The Website sends digits with the country code (`App\Support\PhoneNumber::normalize`: `0812…` → `62812…`). The App normalizes again itself and accepts `0812…`, `+62 812-…`, `62812…` and `812…`.
- Timeouts on the Website: 3 s connect, 5 s total, no redirects.

## Answer

```json
{"data":{"member":true,"tier":"gold","free_local_shipping":{"eligible":true,"min_spend":300000},"free_paperbag":{"eligible":true,"min_spend":300000}}}
```

| Field | Meaning |
|---|---|
| `member` | The number belongs to a member. |
| `tier` | `silver`, `gold`, `platinum`, `diamond`, or `null`. The tier the member's spend has reached (the App's `customers.tier_reached`); there is no tier lock. `null` for an unknown number and for everyone before the Owner starts the tier program. |
| `free_local_shipping.eligible` | The tier has free local ongkir. It does **not** say this cart qualifies. |
| `free_local_shipping.min_spend` | Whole rupiah the goods must reach (after discounts, without ongkir); `0` = no minimum; `null` when not eligible. From the App's tier settings (Gold and Platinum 300000, Diamond 0 at the start), so the Website holds no threshold. |
| `free_paperbag` | Added 2026-12-24 (PAPERBAG-01, App QRM-1054), same shape and same meaning for the paperbag: the tiers and the minimum the kasir uses. The Website treats a missing or invalid `free_paperbag` as not eligible and keeps the rest of the answer. |

- An unknown or unparseable number: `200` with `member:false`, `tier:null`, and `eligible:false`, `min_spend:null` in both benefits.
- `503` only while commerce is off or the key is not set on the App; `401` for a wrong key.
- The answer never carries a name, points, spend or any other member data: the checkout is public and the number is only typed, not proven. A proven number has its own calls, [below](#a-proven-number-member-03).

## Rules on the Website

- The Website compares its own cart with `min_spend`: the sum of the product lines, without paperbag and ongkir.
- Free ongkir applies to an instant courier (GoSend, GrabExpress) to a kelurahan in Kota Palu (`orders.member_benefits.free_shipping_areas`). J&T is not free.
- A free paperbag applies to every way of receiving, also for orders staff make. Goods are counted after the order's approved discounts.
- An answer is reused for 10 minutes per number; a failed lookup is not repeated for 60 seconds. Cache keys are a keyed hash of the number.
- Anything but a valid answer (timeout, 5xx, unknown tier, `eligible:true` without a member, a tier or a minimum) means "no benefit". The checkout never stops because of the lookup. Only the failure reason is logged, never the number or the body.

## A proven number (MEMBER-03)

Since 2026-12-24 (App ADR 0058, Website [ADR-075](../architecture/decisions/ADR-075-customers-prove-their-number-with-a-code.md)) a customer proves their number by sending a code from their own WhatsApp to the store. Same base URL and key.

| Call | Answer (`data`) | Meaning |
|---|---|---|
| `GET /members/phone-proofs` | `{"available":true}` | The Owner's switch **Pakai poin di Website** is on and incoming chats can be read. |
| `POST /members/phone-proofs` | `{"available":true,"id":"…","code":"PAKAI-POIN-XXXX-XXXX","expires_at":"…Z"}`, or only `{"available":false}` | A new code, good for 30 minutes and for one sender. |
| `GET /members/phone-proofs/{id}` | `{"status":"waiting\|verified\|hidden\|expired","phone":"62…"}` | `phone` only with `verified`. `hidden`: WhatsApp did not show the sender's number; the same code still works from another one. `404 PHONE_PROOF_NOT_FOUND`: not a code of the App (any more). |

- With the number, the checkout reads `POST /members/wallet` (name, tier, points, vouchers; one answer serves the page for 15 seconds, and it is read again when the order is made) and later uses them through [`/orders/{id}/member-redemption`](R4_8_MEMBER_REDEMPTION.md).
- Timeouts on the Website: 2 s connect, 4 s total. The page asks every 2 to 5 seconds while it waits; one answer serves all tabs of a checkout for 1.5 seconds. The App allows 6,000 of these calls per 15 minutes per IP.
- `404` on the first call (an older App), `MEMBER_BENEFITS_DISABLED` and `WEBSITE_SYNC_DISABLED` count as "not available". Any other failure says nothing about it: before the first yes the card stays away, after it the card offers "Coba lagi".

## Related, and what came after

- **Order API r4.7** (Website, additive, written 2026-12-09: [R4_7_MEMBER_PHONE.md](R4_7_MEMBER_PHONE.md)): `member.phone` on the order (the number the order counts for as a member, `null` if none) so the App adds the order's goods to that member's spend from its own `online_order_sales` ledger, and `totals.shipping_benefit` (`null` or `{"kind":"member_free_local_shipping","tier":"gold","waived":17000}`; `member_free_shipping` for an order staff made). The App matches by `member.phone`, not `recipient.phone`. The App counts it since the POS cutover.
- Owner 2026-12-09: Website orders count for the tier spend only; no points and no stamps. Superseded by MEMBER-02 (Owner 2026-12-13: points and stamps too, staff orders can use App points and vouchers). Staff orders use them through the App's `/members/wallet` and `/orders/{id}/member-redemption` (App plan 0040, Website `MemberRedemptions`, Order API r4.8 [note](R4_8_MEMBER_REDEMPTION.md)); `/members/benefits` is unchanged.
- Owner 2026-12-09 (relayed from the App tier thread): the tier lock is removed. The answered tier is the spend tier only, with no lock floor; the Majoo "Loyal" group no longer holds a member at Gold. The Website's code and tests never assumed a lock, so only this description changed.
- Moving existing Website customers into the App's members is a production data write and waits for the Owner's separate approval.
