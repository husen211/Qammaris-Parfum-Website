# POS-02 — Majoo switch on the admin payment card (local, 2026-12-02)

Branch `lepas-majoo`. Local SQLite copy of the catalog, built assets (`npm run build`), headless Chrome driven over CDP. Two local servers on the same code: `ORDERS_MAJOO_CASHIER=true` (port 8012) and `false` (port 8013), set as process environment only; no `.env` was edited.

Fixture: a temporary local Staff Order account ("Tes POS Sintetis", synthetic password, never shown) and one synthetic pickup order (QAM-0032, "Contoh Sintetis", 1× Rasasi Hawas For Him, Rp 799.000). Both were deleted afterwards with the order's items, events, outbox row, auto-saved customer and the account's session files; every table's row count matched the count taken before the fixture.

| | Switch on (today, Majoo cashier) | Switch off (after the cutover) |
|---|---|---|
| Card, 375 | [kartu-on-375](kartu-on-375.jpg) | [kartu-off-375](kartu-off-375.jpg) |
| Tandai Lunas dialog, 375 | [dialog-on-375](dialog-on-375.jpg) | [dialog-off-375](dialog-off-375.jpg) |
| Card, 1440 | [kartu-on-desktop](kartu-on-desktop.jpg) | [kartu-off-desktop](kartu-off-desktop.jpg) |
| Tandai Lunas dialog, 1440 | [dialog-on-desktop](dialog-on-desktop.jpg) | [dialog-off-desktop](dialog-off-desktop.jpg) |

Checked on each of the four pages (script, not only by eye):

- Switch on: the dialog has two checks, "Bukti pembayaran sudah dicek" and "Sudah dicatat di kasir (Majoo)", exactly as before.
- Switch off: one check, "Bukti pembayaran sudah dicek"; the word "Majoo" appears nowhere on the page.
- Both: the confirm button stays disabled until every check is ticked and is enabled afterwards; no horizontal overflow at 375 or 1440. The dialog was closed with Batal; no payment was saved.

Saving a payment, the ledger source and the flag in both states are covered by `tests/Feature/MajooCutoverSwitchTest.php` rather than by the browser run.

UX rationale: the cutover removes a step that no longer exists in the store. The dialog keeps its one remaining check, so staff still confirm they have seen the proof, and the layout is otherwise unchanged; no new text was added.
