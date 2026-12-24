# ADR-075 — Customers prove their number with a code they send, and pay with points at the checkout

Status: accepted (MEMBER-03 step 2, Owner 2026-12-24, card #306, relayed by the project coordinator). App side: App ADR 0058. Changes [ADR-067](ADR-067-member-identity-by-whatsapp-number.md) ("there can be no code sent to prove a number") and builds on [ADR-073](ADR-073-buyer-and-recipient-are-two-people.md).

## Context

Members who shop on the Website by themselves could not use their points and vouchers; staff did it for them after a chat. There is no login, and the Owner forbids automatic WhatsApp messages, so the store cannot send a code. Anybody can type a member's number, so a typed number may not open a balance, let alone spend it.

## Decision

- **The customer sends the code.** "Pakai poin" opens their own WhatsApp with a ready message to the store's number. Qammaris App makes the code, reads the incoming chat through the store's WhatsApp provider and keeps only the number that sent it. The store sends nothing, so the rule about automatic messages stays whole.
- **The sender is the buyer**, whatever was typed. The recipient's form stays as it is; a proven number that is not the recipient's ticks "Kirim ke orang lain" by itself. `member_phone_proof` (ADR-073) is written with the order, so staff need no "Ya" either. The page posts the buyer it shows, and the server uses the proof only when that is the proven number, so an order is never made for a number the page did not show ("Ganti nomor" in another tab, or whose request got lost). A lost "Ganti nomor" is sent again until the server has answered, also after a reload in the same tab. It names the number it gives up, so a number proven since, in another tab, stays.
- **A proof belongs to one checkout, not to a browser.** It hangs on the `checkout_key`, for two hours at most, and is dropped with the order. The next order starts without a number: phones and computers are shared, and nobody has to log out.
- **It lives in the cache, sealed.** Codes with the proven number, the wallet and what was typed are encrypted records whose names and key are derived from `APP_KEY` and the checkout key. The file cache never deletes expired files, so a readable record would leave numbers and addresses on the disk. A table would need its own cleaning and would hold personal data of people who never ordered.
- **The page asks without its session.** Every `web` request writes the whole session back. A question every few seconds would bring back a cart that was just ordered in another tab. The three routes therefore carry a token, the checkout key signed with `APP_KEY`, and no cookie.
- **The form is kept as it is, not as it was.** A phone may drop the page while WhatsApp is open. A copy made only at that tap would bring back an older address or courier after a later reload, so from then on the page sends its form whenever it changes.
- **The order first, then the points.** An order that exists can always be finished; points taken for an order that was never stored would have to be found and returned. The wallet is read again just before, so a refusal after that is rare. When it happens the order goes on at the full price and says why; nobody has paid yet.
- **An unanswered request belongs to the customer until it is settled.** The same request goes out again from the order page and every minute from `qammaris:orders:settle-member-points`. A refusal after an unanswered try says nothing about what the lost try did, so the request then turns into "give everything back". Until the App has answered nothing can be paid and no total is shown.
- **Rp0 is paid.** When points and vouchers cover the final total there is no payment to record, so `OnlineOrderMoney` counts the order as paid. A total that is Rp0 for another reason still needs a payment first.
- **One switch stops everything.** The Owner's switch at the App is read at most a minute old, also for a number that is proven already.

## Consequences

- Whoever is talked into sending the code of somebody else's checkout gives that checkout their points. The message says what it is for; without a login nothing prevents it. The Owner accepts or refuses this when turning the switch on.
- A number WhatsApp hides (`hidden`), a chat that arrives late and an App that does not answer all leave a checkout that works without points.
- Points stay on an order that waits for its payment, at most 48 hours (ORD-15). An order of Rp0 that staff never confirm keeps its goods and points, like any paid order.
- `php artisan cache:clear` ends the proofs of customers who are in the middle of a checkout: they send a code again.
- `online_order_adjustments.requested_by` may now be empty: a customer is not a user. The migration stays nullable on rollback.
- Free ongkir and the free paperbag are still judged on the goods before points and vouchers, so using points never raises another line of the total.

## Alternatives

- **An OTP sent by the store.** Needs automatic WhatsApp messages, or an SMS provider with a price per message.
- **A login.** Asks every member for an account to do what they do a few times a year; a full login was postponed by the Owner on 2026-12-13.
- **Remember a proven number for 30 days.** Fewer taps the next time, but the balance would open for anybody with the phone or the shared computer.
- **Take the points before the order is stored.** See "the order first": a crash in between would lose the member's points without an order to give them back from.
