# ADR-072 — Sold-out products sort last in public lists

Status: accepted within CAT-SOLDOUT-01 (Owner 2026-12-21, project thread "Tandai produk habis di katalog Website").

## Context

After testing the storefront the Owner found that a sold-out product is easy to miss: the card only carries a small red dot and the word "Habis" under the price, and sold-out best sellers lead the first catalog page. He asked for a grey photo with "Habis" written on it, and for sold-out products to stay in the catalog but never on the first pages: they belong at the very back until they are ready again.

[ADR-020](ADR-020-public-catalog-state-and-inquiry-boundary.md) and [ADR-027](ADR-027-relevant-typo-tolerant-search.md) made an explicit sort and search relevance the first ordering key.

## Decision

- **One ordering key ahead of everything.** `Product::scopeSoldOutLast()` orders `availability_status = 'sold_out'` after every other status. The catalog (also collection and brand pages) applies it before search relevance and before any sort, so sold-out products fill the last pages of every list; among themselves they keep the chosen order. The same stored value drives the Habis filter and label, so the three cannot disagree; nothing is cached or written, and a product that is ready again returns to its normal place with the next request.
- **Related products and the homepage rail follow.** Related products list ready ones first. The Produk Terlaris rail rotates the ready best sellers daily as before and appends sold-out ones only when fewer than 10 are ready.
- **The card says it on the photo.** A sold-out card greys its photo (CSS filter on the image and its balanced canvas) and shows "Habis" across it. The label is `aria-hidden`: the status line under the price already states it, including "Restok segera".

## Alternatives not taken

- **Hiding sold-out products from the catalog.** The Owner wants them kept; "Kabari saya" (WAIT-01) and search engines depend on them staying listed.
- **Only the default order.** A price or newest sort would still put sold-out products on page one, which is what the Owner asked to stop.

## Consequences

- With a price sort, a sold-out product no longer sits at its price position; the Habis filter lists them alone.
- A search for an exact product name that is sold out shows other matches first.
- "Tanyakan ketersediaan" (unknown) is not sold out and keeps its place.
- The product page itself is unchanged.
