# ADR-074 — A second door for the Owner's own assistant

Status: accepted (OWNER-API-01, Owner 2026-12-24, card #310). Contract: [Owner API v1](../../integrations/QAMMARIS_OWNER_API_V1.md). App side: QRM-1064, ADR 0060 in the App repository.

## Context

The Owner wants their own Claude to run both applications from a chat, with everything their Owner account can do: read and make orders, fill in and publish products, upload photos. Their instruction in the chat is the approval, so nothing waits for a second tap. The assistant signs in once, at Qammaris App; everything it does is logged there.

The Website had no door for that. The admin pages work with a login session and answer with pages. The Order API v1 is a frozen contract for App staff on open orders: it hides names and addresses after closing, needs a claim per task, and knows no money entries, products or customers.

## Decision

- **One set of operations, two doors.** `/integrations/qammaris-app/owner/v1` calls the same actions, form requests and gates as the admin pages. Changes to an order are declared once, in `routes/order-actions.php`, loaded by `routes/web.php` and by `routes/integrations.php`, so a new action reaches both at once. A controller that serves both asks `OwnerApi::handles($request)`: only the middleware of this door sets that flag, so no `Accept` header can turn an admin page into data.
- **The App is the only caller.** The signature, client and secret of the Order API are reused. No second secret exists to configure or to leak.
- **The person is part of what is signed.** `?actor=<App user id>` sits in the signed path, because headers are not signed. The id must be in `QAMMARIS_APP_OWNER_IDS`, which is set on the server and already names the App Owner for proof waivers. The request then runs as the Website's active Super Admin, so gates, history and audits need no new role. Order history shows `(lewat Claude)` behind the name; the event's `source` holds `claude`.
- **A change runs once.** Every change needs an `Idempotency-Key`. `IdempotentOwnerWrite` runs it in one transaction with the stored answer, and throws a refusal again so that nothing of it stays. Biteship bookings and member points leave that middleware off: they reserve, call outside, then finish, and must not hold a transaction meanwhile. Their own reservation stops a second effect. When the other side does not answer, this door says `outcome_unknown` instead of a refusal, so nobody books a second driver on a guess.
- **Only what is named changes.** The admin forms post every field; an assistant names one. `OwnerApi::fillUnnamed` fills the rest from what is stored, before the form's own rules look at it.
- **An image is the whole request body.** PHP does not keep the bytes of a multipart POST, so its signature could not be checked. `RawImageBody` turns the body into an ordinary upload; type, size and storage follow the form's rules.
- **A product never goes live by accident.** Creating always makes a draft, saving never publishes, and publishing is a request of its own that answers with what is still missing.
- **One list per page.** `OnlineOrderList`, `ProductList` and `Customer::directory` hold the filters, search and counts of the admin lists, so both doors find the same things.

## Consequences

- Whoever holds the Order API secret and a registered Owner id can do what a Super Admin can on orders, products and customers. The secret already allowed changing orders. It stays in the App's server environment, and `QAMMARIS_ORDER_API_ENABLED=false` or an empty owner list closes this door at once.
- The Website does not know which chat asked. That is in the App's log, per call.
- Product history keeps the admin's name without a mark for Claude; the App's log tells them apart.
- Removing a customer's data stays possible and cannot be undone. It asks for the same word as the admin page, and also empties the answers that are kept for a retry.
- The door counts its own requests. The limits of the admin pages count per person, so they are left off here: the assistant would use up what the Owner can still do there.
- Outside this door: staff accounts, bank accounts and QRIS, store information, Journal, imports, quiz, maintenance pages, old ORD-01 actions, and pairing a product by hand with another App product.

## Alternatives

- **Extend the Order API v1.** Its contract is frozen, tuned to App staff, and minimizes personal data on purpose. Mixing the Owner's full view into it would weaken that for every caller.
- **An MCP server on the Website.** Two logins, two logs and two sets of rules for one assistant.
- **A machine account with a password.** A second credential with full rights, and history that no longer says who decided.
- **Answer JSON on the admin routes when asked for it.** A header would then decide what an admin page gives away, and the session's CSRF protection would have to be bypassed.
