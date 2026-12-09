# ADR-067 — One member identity with Qammaris App, known by the WhatsApp number

Status: accepted (MEMBER-01, Owner 2026-12-09, card #230, relayed by the project coordinator). Not released; behind `ORDERS_MEMBER_BENEFITS` (default off). Part of the new member tier system (App plan 0038).

## Context

The store's new member tiers (Silver, Gold, Platinum, Diamond) live in Qammaris App. One benefit is given on the Website: free ongkir inside Kota Palu, for Gold and Platinum from Rp300.000 of goods and for Diamond without a minimum. The Website has no login and no member table; its `customers` rows are made from orders and keyed by a normalized WhatsApp number. The Owner wants Website and App members to be one, and forbids automatic WhatsApp messages (risk of the number being blocked), so there can be no code sent to prove a number.

## Decision

- **The App owns members and tiers; the Website asks.** No member or tier table on the Website. The checkout asks `POST /members/benefits` on the App's public API with the typed number ([contract](../../integrations/MEMBER_BENEFITS_V1_DRAFT.md)). The answer is a tier, whether that tier has free local ongkir, and its minimum from the App's settings.
- **The typed number is trusted for this one benefit.** Nothing else about the member is asked for or shown: no name, points or spend. The price answer names only the benefit ("Benefit Gold").
- **Free ongkir is a priced option, not a later correction.** `ShippingQuotes` stores an instant option with `charged` 0 and a `benefit` (tier, minimum, the amount waived, and the number and kelurahan it was priced for). The order takes it only with the same number and the kelurahan this site resolved; otherwise the customer picks a courier again. The order's `shipping_quote.benefit` keeps tier, label, minimum and waived amount, not the number. No migration.
- **Scope of the benefit.** Instant couriers (GoSend, GrabExpress) to a kelurahan whose `kota` is Palu (`orders.member_benefits.free_shipping_areas`). J&T is not free. The minimum is compared with the sum of the product lines, without paperbag and ongkir.
- **Never a dead end.** Switch off, App not configured, unknown number, timeout or an invalid answer all mean the usual ongkir. A failed lookup is cached for a minute so a slow App cannot slow every price request.
- **Few words on screen** (Owner 2026-12-09): the option shows the struck courier price, "Gratis" and "Benefit Gold"; no explanatory sentence.

## Consequences

- Someone can type a member's number to get that member's free ongkir. The loss is one local ongkir; the order's spend then counts for the real member, and staff see every order before it ships. Accepted by design; a proof by code would need automatic WhatsApp.
- A typed number reveals whether it has free ongkir (not the name or anything else). The price endpoint is rate limited as before.
- The store pays the instant courier in full for these orders; the existing courier cost and reimbursement flow is unchanged.
- The benefit is fixed when the courier is priced. Later staff changes (Ubah pesanan, a points deduction) do not take it back, following "ongkir is never raised for the customer" (ADR-057). `OnlineOrder::shippingBenefitLabel()` stops naming the benefit once staff set another ongkir.
- A kelurahan Biteship has no area for carries no kelurahan code to the order, so it gets no automatic benefit; staff can still make the ongkir free.
- Staff-made orders and the order link do not ask for the benefit yet. Telling the App which member an order counts for (Order API r4.7, `member.phone`) is the next step and needs a migration.
