# ADR-073 — The buyer and the recipient of an order are two people

Status: accepted (MEMBER-03, Owner 2026-12-24, card #306, relayed by the project coordinator). Changes parts of [ADR-067](ADR-067-member-identity-by-whatsapp-number.md): its tradeoff "one number per order" and its rule for a number typed on the order link.

## Context

An order had one name and one number, asked as the recipient's. Everything followed that number: the chat buttons, the customer record, the tier benefits, and in Qammaris App the points and stamps. For a gift they all went to the wrong person. On QAM-0091 the member who ordered and paid could not use their points without staff correcting them by hand, the points of the purchase went to the recipient, and the order messages would have gone to somebody who never wrote to the store.

The Owner wants both people on the order without anybody filling in a form twice, and wants customers to use their points in the website checkout later. That needs to know whose number it is, and that the number is theirs.

## Decision

- **The recipient's columns keep their meaning; the buyer is added beside them.** `online_orders.buyer_name` and `buyer_phone` are null while the recipient ordered for themselves, so every existing order, and most new ones, read as before. `OnlineOrder::buyerPhone()` and `buyerName()` answer for both cases.
- **One place decides whose member it is:** `MemberBenefits::memberPhone($order)`, now the buyer's number. Tier, free ongkir, paperbag, points, vouchers, the customer record and `member.phone` in the Order API all ask it.
- **Buyer:** chats, order and payment messages, member benefits, customer record. **Recipient:** address, pin, label, courier contact. A recipient who did not order gets no chat button, no customer record and no member.
- **One extra field, only for a gift.** "Kirim ke orang lain" under the recipient's number opens "Nomor WhatsApp Anda". The buyer's name is not asked: a number is enough to reach them and to find the member. It stays empty until staff fill it in, unless the number was proven at the checkout, and the App makes no member without a name. Showing the member's name from the App would tell anyone the name behind a number they typed.
- **A number is proven or it is only typed.** `member_phone_proof` keeps a keyed hash of the number that was matched with its owner. Staff prove it, with "Ya" on "Customer chat dari 08…?" or by saving the Pemesan card; at the checkout the customer does, with a code sent from that WhatsApp ([ADR-075](ADR-075-customers-prove-their-number-with-a-code.md)). A number staff typed on an order they made also counts, because they took it from the chat. Points and vouchers need a proven number. A number that changes no longer matches the hash, so a proof cannot move to another number.
- **A changed recipient is a correction or somebody else, by one rule** (`MemberBenefits::changeRecipient`) for every form that asks for the recipient: the order link, a change request, Data penerima and Buat pesanan. Those forms never ask which of the two it is.
  - The same name, also written longer, or a number at most two digits away is a correction: the new number replaces the wrong one for chats, benefits, points and stamps. Keeping the old number would leave a stranger, whose number somebody mistyped, with the chats and the points of the order.
  - Another name with a clearly different number is another recipient. The number before it stays the buyer's, proven or not as it was, because whoever ordered does not change with the parcel's destination.
  - A number that was matched with the chat, or whose member has points on the order, stays the buyer's either way: somebody checked that one. After "Ya", the same name with a new number on the link is where the courier calls, and the chats stay where the customer writes from.
- **A customer staff choose in Buat pesanan is the buyer.** The person is known before the recipient is typed. When the recipient then is their own name with another number, that is their new number, and it replaces the saved one on this order, also when name and number come in two steps or somebody else was the recipient before; their customer record is left as it is. Their name put over a number that was typed for somebody else is not that: the number stays the other person's, and the saved one keeps the chats. Only the name is compared there: the saved number is known, so a number that looks like it can be a relative's.
- **Staff correct the buyer on the order page** until handover; later only a Super Admin, also on a closed order. That late correction exists because the App counts for the number it reads and moves points and stamps by itself when the number changes (App ADR 0058).
- **Points on the order hold the buyer in place.** While points or vouchers are on the order another member is refused: release them first. Once packed they cannot be released, so the buyer is final.
- **Staff can use points on website orders too**, also while the order waits for its confirmation, now that a number can be proven.

## Consequences

- On the order link a free ongkir belongs to the order's buyer, so another recipient keeps it. A corrected number changes whose order it is, so the free ongkir ends there. The page prices the couriers again when the name or number changes, but only where a price depends on it (each check costs money), and the chosen courier stays chosen. The App is not asked about the typed number, so the link does not tell whose it is.
- A tap on Kirim often comes straight from the name or number field, so the couriers stay on screen until the new prices are there. The server therefore takes an option only for the recipient it was priced for: a free one is refused for a corrected number, and the usual price is refused once the member's own number is back. An option for the corrected number stays good after that number is saved, so a form sent twice is taken twice. Both messages ask to choose the courier again, and the page then shows the right prices.
- Removing a customer's data also clears the orders somebody else sent to them, where they are the recipient, and not the buyer of those orders; and the orders where they are a buyer known only by number.
- A recipient who was saved as a customer before staff named the buyer keeps that customer record, without this order. History notes no longer carry a customer's name.
- A corrected number does not move the order to another customer record. The record an order was linked to keeps the number it was saved with, as before; the Pemesan card and the Pelanggan section move it by hand.
- The address of a gift is not saved for the buyer, since it is not theirs.
- Free local ongkir and the free paperbag at the checkout still trust a typed number (ADR-067): the loss is small, and staff see every order before it ships. With the tick that number no longer has to be the courier's contact, so a stranger's member number is easier to use; the order's chats then go to that member.
- `online_orders` gets three nullable columns and no backfill. Orders already made keep one person until staff name another.
- The older V1 orders and the staff task link keep showing one person; they cannot hold a separate buyer.

## Alternatives

- **Ask the buyer's name and number always, the recipient only when different.** Turns today's form around for every customer, while most order for themselves, and the courier needs the recipient's data in any case.
- **Take the buyer from the customer record the order is linked to.** Staff link it by hand and it can be a family member with the same number; it holds no proof and would be missing on a draft.
- **A separate `buyers` table.** One order has at most one buyer, with two fields; a table adds joins and a second place to remove personal data from.
