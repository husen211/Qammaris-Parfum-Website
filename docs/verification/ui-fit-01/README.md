# Nothing cut off on iPad and phones; branded error pages (UI-FIT-01, issue #247) — 2026-12-12

From the pre-release audit of 12 Dec 2026 (WEB-11 to WEB-16). Owner: "UI kepotong itu sekalian diperbaikin aja", plus the error pages. Backlog entry UI-FIT-01, decision [ADR-068](../../architecture/decisions/ADR-068-cart-backup-and-branded-error-pages.md).

## How it was checked

Local server on the branch (`php -S 127.0.0.1:8115`, sqlite copy of the local database, one temporary super admin removed afterwards), headless Chrome over DevTools at device scale 2. On every admin page and size a script measured whether any element ran past the page or past a clipping parent (`scrollWidth > clientWidth`, element right edge beyond the viewport).

Sizes measured: 360×780, 390×844, 768×1024, 834×1194 (iPad portrait), 1024×768, 1440×900, 1920×1080. Before: cut off at 768/834 (stepper), 768/834/1024 (Pesanan Online header, Produk table), 360/390 (Pelanggan detail grew to 432 px). After: nothing cut off at any size on the four admin pages; the checkout bar keeps "Total tagihan" on one line at 360 and 390 with Rp 1.602.000 and with Rp 12.345.000 (button 48 px high, one line).

Screenshots kept here: 390, 834 (admin pages) and 1440, `before-*` from `main` (675c5f6), `after-*` from the branch.

| Item | Before | After |
| --- | --- | --- |
| WEB-11 order stepper | [390](before-pesanan-detail-390x844.jpg) · [834](before-pesanan-detail-834x1194.jpg) · [1440](before-pesanan-detail-1440x900.jpg) | [390](after-pesanan-detail-390x844.jpg) · [768](after-pesanan-detail-768x1024.jpg) · [834](after-pesanan-detail-834x1194.jpg) · [1440](after-pesanan-detail-1440x900.jpg) |
| WEB-12 Pesanan Online header | [390](before-pesanan-daftar-390x844.jpg) · [834](before-pesanan-daftar-834x1194.jpg) · [1440](before-pesanan-daftar-1440x900.jpg) | [390](after-pesanan-daftar-390x844.jpg) · [834](after-pesanan-daftar-834x1194.jpg) · [1440](after-pesanan-daftar-1440x900.jpg) |
| WEB-13 Produk list | [390](before-produk-390x844.jpg) · [834](before-produk-834x1194.jpg) · [1440](before-produk-1440x900.jpg) | [390](after-produk-390x844.jpg) · [834](after-produk-834x1194.jpg) · [1440](after-produk-1440x900.jpg) |
| WEB-14 Pelanggan detail | [390](before-pelanggan-detail-390x844.jpg) · [834](before-pelanggan-detail-834x1194.jpg) · [1440](before-pelanggan-detail-1440x900.jpg) | [390](after-pelanggan-detail-390x844.jpg) · [834](after-pelanggan-detail-834x1194.jpg) · [1440](after-pelanggan-detail-1440x900.jpg) |
| WEB-15 checkout bar (step 2, Rp 1.602.000) | [390](before-checkout-langkah2-390x844.jpg) · [1440](before-checkout-langkah2-1440x900.jpg) | [390](after-checkout-langkah2-390x844.jpg) · [1440](after-checkout-langkah2-1440x900.jpg) |
| WEB-16 404 | [390](before-404-390x844.jpg) · [1440](before-404-1440x900.jpg) | [390](after-404-390x844.jpg) · [1440](after-404-1440x900.jpg) |
| WEB-16 404 under /admin | [390](before-404-admin-390x844.jpg) · [1440](before-404-admin-1440x900.jpg) | [390](after-404-admin-390x844.jpg) · [1440](after-404-admin-1440x900.jpg) |
| WEB-16 419 (other form) | [390](before-419-390x844.jpg) · [1440](before-419-1440x900.jpg) | [390](after-419-390x844.jpg) · [1440](after-419-1440x900.jpg) |
| WEB-16 419 on "Pesan" after the session ended | [390](before-419-checkout-390x844.jpg) · [1440](before-419-checkout-1440x900.jpg) | [390](after-419-checkout-390x844.jpg) · [1440](after-419-checkout-1440x900.jpg) |
| WEB-16 429 | [390](before-429-390x844.jpg) · [1440](before-429-1440x900.jpg) | [390](after-429-390x844.jpg) · [1440](after-429-1440x900.jpg) |

The 419-on-checkout shots: cart filled, name and phone typed, session cookie removed, then "Pilih pembayaran"/"Pesan" pressed. Before: Laravel's dark "Page Expired" with no way back (the cart lived only in the expired session). After: back on the checkout with the cart (from the backup cookie), the typed name and phone, and "Sesi habis. Periksa pesanan, lalu tekan lagi."

QC round 1 (same day): the stepper labels now show from a 24rem stepper, so 768 and 834 keep them (measured: at most two lines, about 81 px and 94 px a step, nothing clipped; 390 keeps the "Langkah x dari 5" line). The error page logo link is 44×44.

## Tests

- `ResponsiveLayoutTest` (5): the classes each page relies on, and that the old screen-width classes and `truncate` are gone.
- `ErrorPagesTest` (7): 404 public and under `/admin`, 419 with a same-site and a foreign referer, 429, 500 without the exception message, 503 reload.
- `CheckoutSessionExpiryTest` (8): backup cookie (HttpOnly, lax, 7 days, ids and quantities only), restore into a new session without inactive or malformed lines, a broken cookie removed, emptying clears it, 419 after expiry returns to the checkout with input, token-only change keeps the session cart, no cart goes to the cart page, a JSON 419 stays 419.
- Existing checkout, cart, admin order, customer and product suites; `npm run build`; Pint on changed PHP files. Results in the PR.

## Limits

- Production `SESSION_LIFETIME` is 720 minutes per the release runbooks; not checked on the server (no production access in this work). The backup covers a longer gap either way.
- On a shared device the next visitor sees the cart left there (product names and quantities only) for up to 7 days.
