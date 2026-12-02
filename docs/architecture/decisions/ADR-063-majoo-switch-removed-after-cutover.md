# ADR-063 — Majoo leaves the payment flow behind one switch, removed after the cutover

Status: accepted (POS-02, Owner 2026-12-02, relayed by the App orchestrator). Not released.

## Context

The store moves from the Majoo cashier to Qammaris POS around 15 Dec 2026 (the "malam pindah"). Owner decisions on 2026-12-02: a paid Website order is only marked paid on the Website and is **not** recorded in the POS, and everything tied to Majoo is removed rather than kept as technical debt.

Until that night the store still sells with Majoo, and ADM-03 (Owner 2026-10-21) requires staff to record a Website payment in Majoo before marking it paid. The App also reads `payment.recorded_in_majoo` on orders paid before the switch, so it does not deduct their stock a second time.

The change cannot ship on the cutover night itself: a release that night adds risk to a night that already changes the cashier.

## Decision

- One config switch, `orders.majoo_cashier` (`ORDERS_MAJOO_CASHIER`), **default `true` = today's behaviour**. Released early with the switch on; the Owner sets it to `false` on the cutover night (a `.env` line plus `config:cache`, no deploy).
- Switch off:
  - Tandai Lunas needs only "Bukti pembayaran sudah dicek"; the server no longer requires `recorded_in_majoo`, and the ledger's default confirmation source is `proof_in_chat` instead of `majoo`. `majoo` is no longer accepted as a new source.
  - The Majoo checkbox, its error, the "tercatat di Majoo" / "· Majoo" suffixes and the legacy form's checkbox and badge are not rendered; the V2 details form no longer posts the hidden `recorded_in_majoo`.
  - The server never writes `recorded_in_majoo` any more, from any form, so a page opened before the switch cannot mark a post-cutover order as "already in Majoo" (which would stop the App deducting its stock), and saving details never clears the flag on an older order.
- Kept in both states: the `recorded_in_majoo` column, `payment.recorded_in_majoo` in the Order API, and the "Majoo" label for ledger entries whose source is `majoo` (history).
- About 1–2 weeks after the cutover, a cleanup PR (POS-04) deletes the switch and the switch-on code, and removes `payment.recorded_in_majoo` from the contract only together with the App.

## Consequences

- Rolling back is the same line set back to `true`; nothing is migrated.
- Both states are tested until the cleanup; the switch-on branch is dead code after the cutover and must not outlive POS-04.
- Product-source labels in the catalog admin ("Sumber Majoo", "Dari Majoo") describe where the App product came from, not a staff action, and are out of scope.
