# WhatsApp Business catalog from the Website feed (CAT-META-01)

The store WhatsApp Business catalog is filled from `https://qammarisparfum.id/feeds/meta-catalog.csv` ([ADR-070](../architecture/decisions/ADR-070-whatsapp-catalog-from-meta-feed.md)). Nothing is edited in Commerce Manager or WhatsApp.

## One-time setup (Owner's Chrome, Meta account that manages the store Facebook Page)

1. After the release, open the feed once: header row plus one row per product. The first catalog photos appear within a few minutes of the deploy (`qammaris:catalog-images`, 100 per minute) and the first file within about 10 minutes after most photos exist (`qammaris:catalog-feed`); until then the URL answers 503.
2. Meta Commerce Manager → create a catalog (type E-commerce, upload product info), owned by the store's business portfolio.
3. Catalog → Data sources → Add items → Data feed → scheduled feed from URL `https://qammarisparfum.id/feeds/meta-catalog.csv`, every hour, currency IDR, **replace** all items on each fetch (a product that leaves the file leaves the catalog).
4. Wait for the first fetch; check Diagnostics for rejected items (usually a photo or policy issue).
5. Store phone, WhatsApp Business → Tools → Catalog → ⋮ → Catalog settings → Connect catalog (continue as the store's Facebook identity) → pick this catalog. Connecting archives the app's own catalog (empty for the store).

## Checks

- Feed rows: published, not tester, offer price above zero, brand, catalog photo. A product missing from the feed usually has no photo yet or no brand.
- Price and Habis follow the Website page; WhatsApp can lag up to about 24 hours.
- 503 "Katalog sedang disiapkan": no file has been written yet. The feed stops changing (old file served) when a build fails or most catalog photos are missing (after moving the product disk without `product-catalog/`, a storage outage); the scheduler output says `Catalog feed not written`. Meta keeps the catalog it has. Run `php artisan qammaris:catalog-images` / `qammaris:catalog-feed` by hand to see the counts. After a real, large change (many products archived at once) run `php artisan qammaris:catalog-feed --force` once; an empty feed is never written.

## Rollback

Disconnect the catalog in WhatsApp Business (Catalog settings) or pause the data source in Commerce Manager. Removing the route needs a release; the files in `product-catalog/` can stay (they are only copies).
