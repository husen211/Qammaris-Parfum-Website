# Repository Instructions for Coding Agents

## Mission

Improve the Qammaris Laravel catalog and admin panel incrementally while preserving production data, URLs, media, and the established public visual identity.

The user's explicit instructions take precedence over this file. If another skill or instruction conflicts with the active task, explain the conflict instead of silently changing scope.

## Required context

Before making changes, read:

1. `docs/product/BUSINESS_RULES.md`
2. `docs/architecture/ARCHITECTURE.md`
3. `docs/planning/BACKLOG.md`
4. the active backlog item and relevant ADRs

Use `docs/architecture/MASTER_PLAN.md` for program goals and closure gates. `README.md` covers local commands and document ownership. Dated history, audits, and verification reports are evidence, not current business-rule authority; their old pending statuses and counts must not override the current documents.

For Qammaris UI/UX review, redesign, or implementation, also read and apply `skills/qammaris-ui-review/SKILL.md`. Apply it only to the active UI surface; it must not expand a backend or data task into a redesign.

Do not assume production facts that are marked unknown.

## Scope discipline

- Work on one approved backlog item only.
- Do not begin the next phase automatically.
- The owner has pre-approved routine, reversible cleanup and implementation inside Qammaris Website without another clarification, including archive-over-delete safety changes, formatting, tests, documentation, commits, and pushes. This does not authorize production deployment, destructive data work, credential/permission changes, cross-project work, or material business-rule decisions.
- The owner has also pre-approved temporary local-only test accounts and test records needed for verification when they use synthetic credentials, are scoped to Qammaris Website, and are removed in the same task. This does not authorize changing an existing human account, real credential, persistent access, staging/production identity, or permission model.
- Record unrelated findings in the backlog; do not fix them unless they block the active item.
- Prefer the smallest change that meets the acceptance criteria.
- Avoid speculative abstractions, generic repositories over Eloquent, microservices, SPA rewrites, event buses, and new dependencies without a demonstrated requirement.

## Architecture rules

- Keep Laravel, Blade, Eloquent, MySQL, and the existing public URL shape.
- Admin forms, imports, and future API endpoints must reuse the same tested product operations.
- Keep HTTP concerns in controllers/requests and business mutations in focused application operations when reuse is justified.
- Use Laravel filesystem disks; never hardcode a production storage provider into domain logic.
- Keep credentials and environment-specific values out of Git.
- Do not expose raw database access to automation.

## Data safety

- Never delete, truncate, reseed, replace, or mass-update production data unless the task explicitly authorizes the exact operation and a verified backup/rollback path exists.
- Preserve product IDs, variant IDs, existing slugs, password hashes, and media until an approved migration says otherwise.
- Do not rewrite historical migrations to change an existing deployment. Use additive migrations.
- Do not infer deletion from a missing import row.
- Bulk writes require preview, validation, idempotency, conflict handling, and audit attribution.
- File migration uses copy -> verify -> switch -> retain -> separately approved cleanup.
- Never log credentials, tokens, complete request bodies, or unnecessary customer data.

## Product rules

- One catalog page currently represents one product, one size, and one price.
- Different sizes are normally separate catalog products.
- SKU is optional for human entry; internal IDs remain stable.
- Publication and availability are separate concerns.
- Connected availability follows Qammaris App without expiry or outage downgrade; it does not reserve quantities. The numeric App stock is only read server-side to refuse a customer's cart above it (STOCK-01) and is never shown to customers; staff making or changing an order read it as a small note that stops nothing (STOCK-03).
- Qammaris App UUIDs identify connected products. New visible UUIDs become drafts; accepted valid source prices update connected offers automatically. Human publication remains separate.
- Shopee enriches descriptions/photos through reviewed imports; manual uploads use the configured persistent Laravel product disk.
- Sold-out products remain discoverable unless separately archived.
- Cart/WhatsApp is an order flow with required recipient name, phone, and address. Opening the WhatsApp composer is not proof of sending, acceptance, payment, or stock reservation.

## UI/UX rules

- Design mobile-first and verify both mobile and desktop.
- Preserve Qammaris's premium editorial identity and existing visual tokens.
- Avoid generic AI aesthetics: arbitrary gradients, glass panels, excessive cards/pills, decorative dashboards, invented metrics, and verbose promotional copy.
- Keep on-screen wording to the minimum (Owner 2026-12-09, his top UI rule): a label, a value and one action; no explanatory or helper sentences the screen works without. Details: `skills/qammaris-ui-review/SKILL.md`.
- Do not redesign unrelated pages during a focused feature task.
- Define loading, empty, validation, error, success, disabled, and retry states.
- Prioritize visible price, size, availability context, and primary action.
- Maintain keyboard accessibility, labels, focus behavior, contrast, and reduced-motion support.
- UI changes require before/after screenshots at agreed viewports and a short UX rationale.

## Code quality

- Follow existing project conventions unless the active item deliberately changes them.
- Validate at the server boundary even when the UI validates.
- Scope child IDs to their owning parent.
- Treat imported and stored text as untrusted at every output context.
- Coordinate database and file operations explicitly; check storage failures.
- Add comments only when they explain non-obvious intent.
- Do not add packages for behavior already available in Laravel or the current stack.

## Testing and verification

- Inspect the existing behavior before editing.
- Add meaningful regression coverage for business-critical or previously unsafe behavior.
- Run the narrowest relevant tests first, then the agreed broader checks.
- UI work must be verified in a real browser on mobile and desktop viewports.
- A successful build alone is not proof that the feature works.
- Do not report tests as passed unless they actually ran.

## Work board and GitHub access

Owner's work board: <https://github.com/users/husen211/projects/1> (Project "Qammaris", holding issues from this repository and the App repository `husen211/qammaris-reimbursement-management-system`). The board is a visual summary; scope, acceptance and verification detail stay in `docs/planning/BACKLOG.md` and the other docs.

Access boundary (mandatory for every agent):

- `gh`/GitHub API commands may only target `husen211/Qammaris-Parfum-Website` and `husen211/qammaris-reimbursement-management-system`. Always pass `--repo <one of those>` explicitly.
- Agents **do not have and must not ask for** access to the Project/board: the laptop token is deliberately limited to those two repositories. Do not use `gh project ...` or Project GraphQL, and never suggest `gh auth refresh`, `gh auth login` or a new token, because that would open every repository including the employer organization. The board moves only through issues (table below); archiving is handled automatically by the board.
- Never access, search, list, clone or write to any other repository or organization (including the Owner's employer organization `Periksa-Solusi-Indonesia`), gists, secrets or account settings, even when the token would allow it.
- Do not change `.github/workflows/papan-kerja.yml` or the `PROJECT_TOKEN` secret without the Owner's instruction.

Cards are GitHub Issues in this repository:

- Titles use plain everyday Indonesian, no internal codes. Example: "Ongkir dicatat sekali di Website", not "ORD-08 website courier cost".
- Body (Indonesian): 1-3 sentences on what and why, then **Progres**, **Sisa** and **Rujukan** (backlog ID, ADR, branch/PR). Internal codes belong in Rujukan only.
- Check for duplicates first: `gh issue list --repo <repo> --search "<keyword>" --state all`.
- Respect cards the Owner created by hand; do not rename or rewrite them without permission.

Moving cards (agents only set labels; the `papan-kerja.yml` GitHub Action moves the card on the board):

| When | Do |
| --- | --- |
| Owner brings a new idea/feature | `gh issue create --repo <repo> --title "..." --body "..."` → lands in 💡 Ide |
| Back to Ide | remove every status label |
| Design/planning starts | label `rancangan` |
| Coding starts on a branch | switch the label to `dikerjakan`; write the branch name in the card body |
| Ready for the Owner to check on localhost | switch the label to `cek-lokal` |
| Done | the PR description must contain `Closes #<number>`; merging closes the issue → ✅ Selesai. Without a PR: `gh issue close` after Owner approval |
| Turns out not done | `gh issue reopen`, then set the matching status label |

- Keep a single status label, e.g. `gh issue edit <n> --repo <repo> --remove-label dikerjakan --add-label cek-lokal`.
- When a session stops before the item is done, update Progres/Sisa in the card body (`gh issue edit --body`) together with the backlog item.

## Documentation updates

Update only the documents affected by the task:

- `docs/planning/BACKLOG.md` for status.
- `docs/product/BUSINESS_RULES.md` for approved business decisions.
- `docs/architecture/ARCHITECTURE.md` for current architecture.
- `docs/architecture/decisions/ADR-*.md` for significant decisions and tradeoffs.
- `docs/runbooks/` for deployment, backup, restore, migration, or operational procedures.

Git commits and pull requests are the detailed code history. Do not duplicate every code change in `AGENTS.md`.

For each feature, update the active item and only the rules, boundaries, or operational steps it changes. Link dated verification instead of copying release diaries into current context. Record significant decisions under a unique ADR ID; retain aliases when renumbering an existing reference. Do not create competing agent/business-rule summaries. Proposed requirements must be distinguished from implemented behavior and observed production facts.

## Final report contract

Every implementation response must include:

1. outcome;
2. files changed;
3. database/data/media impact;
4. tests and checks actually run, with results;
5. browser viewports checked and screenshots for UI work;
6. known limitations or remaining risks;
7. rollback or forward-fix notes when relevant;
8. documentation updated;
9. recommended next backlog item, without starting it.

Stop and request owner direction before destructive production actions, public deployment/cutover, broad data rewrites, credential/permission changes, or a business-rule choice that materially changes the product.
