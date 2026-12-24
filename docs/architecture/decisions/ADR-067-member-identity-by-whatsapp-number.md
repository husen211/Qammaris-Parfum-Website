# ADR-067 — One member identity with Qammaris App, known by the WhatsApp number

Status: accepted (MEMBER-01, Owner 2026-12-09, card #230, relayed by the project coordinator). Released 2026-12-09 (PR #231 to #234) behind `ORDERS_MEMBER_BENEFITS`, turned on in production on the POS cutover night (2026-12-12 18:54 UTC). Part of the new member tier system (App plan 0038).

## Context

The store's new member tiers (Silver, Gold, Platinum, Diamond) live in Qammaris App. One benefit is given on the Website: free ongkir inside Kota Palu, for Gold and Platinum from Rp300.000 of goods and for Diamond without a minimum. The Website has no login and no member table; its `customers` rows are made from orders and keyed by a normalized WhatsApp number. The Owner wants Website and App members to be one, and forbids automatic WhatsApp messages (risk of the number being blocked), so there can be no code sent to prove a number.

## Decision

- **The App owns members and tiers; the Website asks.** No member or tier table on the Website. The checkout asks `POST /members/benefits` on the App's public API with the typed number ([contract](../../integrations/MEMBER_BENEFITS_V1_DRAFT.md)). The answer is a tier, whether that tier has free local ongkir, and its minimum from the App's settings.
- **The typed number is trusted for this one benefit.** Nothing else about the member is asked for or shown: no name, points or spend. The price answer names only the benefit ("Benefit Gold").
- **Free ongkir is a priced option, not a later correction.** `ShippingQuotes` stores an instant option with `charged` 0 and a `benefit` (tier, minimum, the amount waived, and the kelurahan and a keyed hash of the number it was priced for). The order takes it only with the same number and the kelurahan this site resolved; otherwise the customer picks a courier again. The order's `shipping_quote.benefit` keeps tier, label, minimum and waived amount, not the number. No migration.
- **Scope of the benefit.** Instant couriers (GoSend, GrabExpress) to a kelurahan whose `kota` is Palu (`orders.member_benefits.free_shipping_areas`). J&T is not free.
- **The pin must be in Kota Palu too** (QC review 2026-12-09). The courier is priced to the pin, and the kelurahan is only what the customer chose. OpenStreetMap's kecamatan for the pin (`PinKecamatan`, the lookup behind the checkout's pin warning, cached per pin) must be one of Palu's (`orders.shipping_quotes.kecamatan`). Without an answer the pin must lie within 5 km of one of their centres. An instant option's pin becomes the order's pin, so it cannot be moved afterwards. The minimum is compared with the sum of the product lines, without paperbag and ongkir.
- **Never a dead end.** Switch off, App not configured, unknown number, timeout or an invalid answer all mean the usual ongkir. A failed lookup is cached for a minute per number, so one buyer does not wait again and again. There is no shared breaker: while the App is down, each new number waits for the timeout (at most 5 s) once a minute.
- **Few words on screen** (Owner 2026-12-09): the option shows the struck courier price, "Gratis" and "Benefit Gold"; no explanatory sentence.

## Consequences

- Someone can type a member's number to get that member's free ongkir. The loss is one local ongkir; the order's spend then counts for the real member, and staff see every order before it ships. Accepted by design; a proof by code would need automatic WhatsApp.
- A typed number reveals whether it has free ongkir (not the name or anything else). The price endpoint is rate limited per IP as before (30/minute, 300/hour). Since the Owner's decision of 2026-12-12 (pre-release audit WEB-05) one checkout asks the benefit for at most 3 different numbers; later numbers are priced like any number, with no tier and no reason. A new checkout or a new session starts again from zero, so the per-IP limit stays the only bound across sessions. No extra number check for staff.
- The store pays the instant courier in full for these orders; the existing courier cost and reimbursement flow is unchanged.
- The benefit is fixed when the courier is priced. Later staff changes (Ubah pesanan, a points deduction) do not take it back, following "ongkir is never raised for the customer" (ADR-057). `OnlineOrder::shippingBenefitLabel()` stops naming the benefit once staff set another ongkir.
- OpenStreetMap's boundaries around Palu are not always right. A Palu pin it places in Sigi or Donggala pays the usual ongkir; staff can waive it by hand. Without an OpenStreetMap answer, a pin just outside Palu but within 5 km of a kecamatan centre is treated as Palu.
- After the order is placed, the customer can still change the recipient number or the way of receiving on the order link while it is unpaid; the recorded ongkir of Rp 0 stays, like any checkout price. Staff see the order before it ships.
- A kelurahan Biteship has no area for carries no kelurahan code to the order, so it gets no automatic benefit; staff can still make the ongkir free.
- Telling the App which member an order counts for (Order API r4.7, `member.phone`) is the next step and needs a migration.

## Addendum 2026-12-09: orders staff make from chat

Owner, asked whether staff-made orders should need a kelurahan to be free automatically: no. Once the customer staff entered is a member whose tier has free ongkir, the ongkir is free, also out of town.

- **The order's number decides, not a place.** `MemberBenefits::forStaffOrder` applies to an order with `created_by` set (staff made it): every courier priced for that order, instant or J&T, is free when the tier is eligible and the goods reach its minimum. Goods are the lines being priced less the order's approved discounts, without paperbag and ongkir. An order from the website checkout (`created_by` null) keeps the Kota Palu rule above, also on its order link.
- **Where it applies.** `ShippingQuotes::forOrder()` carries the order, so the staff page's "Hitung ongkir otomatis", Ubah pesanan and the order link all price it free with the same `benefit` record (`kind` `member_free_shipping`). A free option is refused when the switch is off or the order holds another number by then, and on the order link also when another number is typed with it.
- **A typed ongkir** has no priced option to carry the benefit. `waiveTypedFee` makes the order "Gratis ongkir (ditanggung toko)" (`store_free`), the store's existing free delivery, and writes the tier in the order history. It leaves alone ongkir paid to the driver directly and an order that already has a payment.
- **Read when the ongkir is set.** Nothing re-prices an order when its number or products change later; staff set the ongkir again. Staff could always make an ongkir free by hand, so this automation saves a step and is not a control on staff.
- **Only the number staff entered** (QC review 2026-12-09). The customer can change the number on the order link, so the benefit would follow any member's number its holder typed, with J&T anywhere free. When the customer types or changes the number on the link of a staff-made order, the history gets a `customer_number_set` event, and from then on `forStaffOrder` gives that order nothing, on every path; staff make it free by hand if it is right. An order without a number, filled in by the customer, is treated the same. There is no reset: it would need a record of who set the number last, and step 2 did not add one (see the addendum below).
- On the order link a free option is accepted only with the order's own number typed; another number is refused with "Gratis ongkir hanya untuk nomor HP member di pesanan ini." The customer keeps the number, or sends the form with "ongkir dikonfirmasi admin".
- An order with a payment is never priced free (its total is not changed under the customer).
- The App is asked before the order row is locked (`updateByAdmin`, `ChangeOnlineOrder`); inside the transaction the answer comes from the cache.
- The store now also pays J&T in full for these orders.

## Addendum 2026-12-09: the number an order counts for

The App counts a paid Website order for a member's tier spend (Owner: spend only, no points or stamps). Order API r4.7 names the number in `member.phone`.

- **It is the order's own number**, as digits in the form the Website already sends to `/members/benefits`. It is the number staff see on the order, with its tier beside it, so what counts is what is shown, and staff correct it by correcting the number.
- **Nothing is stored for it.** A first version kept a separate "first number" in a new column so that a recipient number changed on the order link would not move the spend. The independent review showed the cost: the stored number could outlive the removal of its owner's data when the order had since been linked to another customer, and it stayed on a typo the customer had already corrected, with no screen where staff could see or fix it. A hidden second number was dropped.
- **Moving the spend is not an abuse.** Whoever holds an order's link can only make that order count for another number, which they could have typed in the first place. Free ongkir is different, because it costs the store: it keeps the "only the number staff entered" rule above.
- **Personal data.** `member.phone` is gone after the customer's data is removed. Until 2026-12-10 it was also `null` whenever the recipient was (30 days after closing). The Owner then decided that Website orders from before the member link count for the tier. The App can only count them if it can read whose each past order was, so a completed order now keeps `member.phone` after the recipient is hidden. Name, address and the number as typed stay hidden as before, a cancelled order keeps nothing, and the App stores only its own member, never the number. The alternative, an export file with numbers carried from the Website server to the App, would have moved the same data with less control. Accepted limit: data removal reaches the orders linked to that customer; a completed order with the same number under another customer, or under none, is no longer covered by the 30-day rule and is cleared by hand.
- **Not tied to the free-ongkir switch.** The fields are additive, as r4.4 to r4.6 were, and the App ignores them until it reads them.
- Tradeoff: one number per order. A gift order with the receiver's number counts for the receiver. A separate buyer field waits for the Owner asking for it; the API field already has its own name, so adding one later does not change the contract.

## Addendum 2026-12-24: the free paperbag (PAPERBAG-01)

Owner 2026-12-24: the paperbag that is free for Gold and up at the kasir is free on the Website too, with the tier's minimum purchase. The App answers it beside the ongkir (`free_paperbag`), so the Website again holds no tier list and no threshold.

- **One place decides whose tier counts:** `MemberBenefits::memberPhone($order)`. Today it is the order's number. When an order gets a separate buyer, only that method changes.
- **Stored on the order.** `online_orders.packaging_benefit` keeps the tier; `packaging_fee` is 0. The Order API is unchanged: an order with a paperbag and `packaging_fee` 0 already reads as "Pakai paperbag" in the App.
- **Free stays free.** Before money comes in, a paperbag that was charged becomes free when the number, the goods or the choice changes. The other way round nothing is charged again, as with the free ongkir: the customer was told "Gratis". Choosing the paperbag anew starts over. Points or a discount given later lower the goods below the minimum without charging Rp4.000 again; the alternative, a total that rises while a discount is given, was worse than the amount at stake.
- **A number typed on the order link counts**, unlike the ongkir of a staff-made order. The benefit is Rp4.000 at most, and the same person could type any number in a new checkout. One order link asks 3 different numbers at most, like one checkout.
- **The price shown at the checkout is kept** for that checkout, number and goods as long as a priced courier is (30 minutes), so a tier that changes in between cannot raise the order.
- An App that does not answer, or an older one without the field, means the usual price; the order is never held up.
