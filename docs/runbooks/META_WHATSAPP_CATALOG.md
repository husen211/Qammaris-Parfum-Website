# WhatsApp Business catalog from the Website feed (CAT-META-01)

The store WhatsApp Business catalog is filled from `https://qammarisparfum.id/feeds/meta-catalog.csv` ([ADR-070](../architecture/decisions/ADR-070-whatsapp-catalog-from-meta-feed.md)). Nothing is edited in Commerce Manager or WhatsApp.

## One-time setup (Owner's Chrome, Meta account that manages the store Facebook Page)

1. After the release, open the feed once: header row plus one row per product. The first catalog photos appear within a few minutes of the deploy (`qammaris:catalog-images`, 100 per minute).
2. Meta Commerce Manager → create a catalog (type E-commerce, upload product info), owned by the store's business portfolio.
3. Catalog → Data sources → Add items → Data feed → scheduled feed from URL `https://qammarisparfum.id/feeds/meta-catalog.csv`, every hour, currency IDR, **replace** all items on each fetch (a product that leaves the file leaves the catalog).
4. Wait for the first fetch; check Diagnostics for rejected items (usually a photo or policy issue).
5. Store phone, WhatsApp Business → Tools → Catalog → ⋮ → Catalog settings → Connect catalog (continue as the store's Facebook identity) → pick this catalog. Connecting archives the app's own catalog (empty for the store).

## Checks

- Feed rows: published, not tester, offer price above zero, brand, catalog photo. A product missing from the feed usually has no photo yet or no brand.
- Price and Habis follow the Website page; WhatsApp can lag up to about 24 hours.
- 503 "Katalog sedang disiapkan": most catalog photos are missing (right after the first deploy, or after moving the product disk without `product-catalog/`) or storage failed. Meta keeps the previous catalog; wait for `qammaris:catalog-images` to catch up (100 per minute) or copy `product-catalog/` along with the originals.
- Clearing the feed cache is never needed for correctness; it rebuilds after 10 minutes (`meta-catalog-feed.csv`).

## Rollback

Disconnect the catalog in WhatsApp Business (Catalog settings) or pause the data source in Commerce Manager. Removing the route needs a release; the files in `product-catalog/` can stay (they are only copies).
