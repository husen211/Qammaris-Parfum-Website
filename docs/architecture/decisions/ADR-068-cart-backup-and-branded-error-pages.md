# ADR-068 — Cart backup cookie, 419 at checkout, branded error pages

Status: accepted within UI-FIT-01 (audit 2026-12-12, WEB-16; Owner: "UI kepotong itu sekalian diperbaikin aja", plus the error pages). Not released.

## Context

The cart lives only in the Laravel session (`session('cart')`). The session cookie lasts `SESSION_LIFETIME` minutes from the last request (720 in production per [RELEASE_ORD_PWA_RC](../../runbooks/RELEASE_ORD_PWA_RC.md), 120 in `.env.example`). A customer who leaves the checkout open longer and then presses "Pesan" sends a POST without a valid session: the CSRF check answers 419 with Laravel's dark English "Page Expired", and the cart is gone because the session that held it expired with the cookie (the token did not merely rotate). 404 and 429 were also Laravel's default pages without brand, language or a way back.

## Decision

- **Backup cookie.** `qammaris_cart` (Laravel-encrypted, HttpOnly, SameSite lax, 7 days) holds only `variant id => quantity`. Middleware `KeepCartBackup` (appended to the `web` group) puts the cart back into a session that has no `cart` key, and after each response keeps the cookie equal to the session cart; an emptied cart or a placed order (`session()->forget('cart')`) clears it. Restore uses `CartBackup::restore()`: only active variants of published products, quantity 1–99, at most 50 lines; prices, names and availability are read again from the catalog as for any cart. No customer data is stored.
- **419 on `POST cart/checkout`** (HTML only) redirects to the checkout with what was typed (`withInput` minus `_token`, `checkout_quote`, `checkout_key`; only when `Sec-Fetch-Site` is `same-origin` or `Origin` is this host, otherwise the same redirect without the typed data) and one line, "Sesi habis. Periksa pesanan, lalu tekan lagi."; to the cart page with "Sesi habis dan keranjang kosong. Pilih produk lagi." when neither the session nor the backup has a cart. The checkout then issues a new quote and checkout key, so the order is still made only by a fresh press. JSON requests (ongkir lookups) keep their plain 419, which the checkout script already explains.
- **Error pages.** `errors/layout` is standalone (no navbar, no database), used by 404, 419, 429, 500, 503 and the 4xx/5xx fallbacks: logo, code, a title, one sentence, one button. Customers go to the catalog (404, 500), back to the previous page of this site (419, 429, other 4xx; never to another host), or reload (503). Under `/admin` the button is "Kembali ke admin" to the admin login, which sends a signed-in account to its own start page.

## Alternatives not taken

- **Longer session lifetime:** an environment change on production, outside this repository, and it would also lengthen the admin session (ADR-049 sets the admin idle limit to 12 hours).
- **Cart in localStorage:** the cart is server-side everywhere (drawer, checkout, quotes); a client copy would need a second sync path.
- **Silently re-posting the order after 419:** would make an order the customer did not confirm on a fresh page.

## Consequences

- A cart survives a closed browser or an expired session for 7 days on the same browser. On a shared device the next visitor can see that cart (product names and quantities only).
- One cookie read per web request; a catalog query only when a cart is restored.
- The cookie is written only when the cart changes; `compact()` and `stored()` keep the same limits (50 lines, quantity 1–99), so a larger cart is not rewritten on every response.
- Known limit: if an order is saved but its response never reaches the phone (so the cookie is not cleared) and the session then expires, the next press returns to the checkout with the cart from the cookie and a new checkout key, and can make a second order; staff see both and cancel one.
- The 419 redirect keeps the typed name, phone and address in the session's old input for one request, as the checkout already does after a refused submit.
