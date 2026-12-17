# ADR-070 — The WhatsApp Business catalog is filled from a Website feed

Status: accepted within CAT-META-01 (Owner 2026-12-17, project thread "Rancang katalog WA otomatis dan Google review di App", card #273).

## Context

The store's WhatsApp Business account has no catalog. The Owner does not want to upload photos or change prices a second time: Qammaris App stays the source of price and stock, the Website already holds the photos and descriptions. The regular WhatsApp Business app (not the Cloud API) can connect a Meta Commerce Manager catalog (Tools → Catalog → Catalog settings → Connect catalog), and Commerce Manager can fetch a product file from a URL on a schedule (at most hourly). Updates reach the WhatsApp app within about 24 hours. No API registration, message templates or fees; the Fonnte linked device on the same number is unaffected. Meta takes JPEG or PNG photos of at least 500 × 500 px, not WebP, and does not allow opened or used cosmetics.

## Decision

- **One public CSV, `GET /feeds/meta-catalog.csv`**, served like the sitemap (no session or cookies, `X-Robots-Tag: noindex`). The request only returns the file the scheduler writes every 10 minutes (`qammaris:catalog-feed`, `App\Support\MetaCatalogFeed`, written aside and renamed); no storage checks run in a web request. Commerce Manager fetches it hourly with "replace" (a product missing from the file leaves the catalog).
- **Rows**: published products (same scope as the public catalog) with an active offer above zero, a brand and a catalog photo, except testers. The Website only knows the main department, so a product whose name contains the word "tester" or "testers" is a tester. `id` is the Website product id (stable), `link` the product page.
- **Values come from what the Website shows**: title = product name; description = brand and size, then the page description and filled notes; price = active offer price, or the compare price as regular price with the offer price as `sale_price` when the page strikes it through; `availability` = `in stock` only when the page shows the product as available, otherwise `out of stock` (Owner: Habis stays visible as Habis; "Tanyakan ketersediaan" claims no stock). Brand uses the brand page's display name where one exists. Gender, size, category and a fixed Google category fill the optional fields.
- **Catalog photos**: `ProductCatalogImages` makes one square JPEG per primary photo (photo centred on white, 500 to 1,024 px a side, quality 85) in `product-catalog/` on the product disk; the scheduler runs `qammaris:catalog-images` every minute like the POS thumbnails, each run continuing after the last photo the previous run checked. The thumbnail and catalog copies share one base class (`ProductPhotoCopies`: naming, written aside and renamed, retry marker, EXIF orientation, umask fix). Until its copy exists (about a minute after publish) a product uses its original photo when that is already JPEG or PNG, otherwise it waits outside the feed.
- **The previous file stays when a build is doubtful**: storage errors throw instead of reading as "no photo", and when fewer than half of the otherwise listable products with a photo of ours have a usable catalog photo (copies missing after a storage move, a wrong disk, right after release) the new file is not written; neither is a file with no products, or (without `--force`) one with fewer than half the products of the file served now. With "replace", such a file would empty the WhatsApp catalog. Legacy remote photo URLs do not count. Before the first good build the URL answers 503.
- **Links use `APP_URL`.** Text is taken as the page shows it (plain, not HTML); text fields lose leading `= + - @` and whitespace so the file is safe to open in a spreadsheet.

## Alternatives not taken

- **WhatsApp Cloud API / catalog API**: needs number registration, templates and billing, which the Owner already chose to avoid (Fonnte). The app-side "Connect catalog" is enough.
- **Original photo URLs**: many are WebP and some may be under 500 px; Meta would reject them.
- **Leaving sold-out products out**: the Owner asked for them to stay listed as Habis. WhatsApp may still hide out-of-stock items on its side.
- **Exclusion by App department**: the Website receives only the main department (Tester Lokal arrives as Lokal).

## Consequences

- Nothing to edit in Commerce Manager or WhatsApp; a price or stock change in the App reaches WhatsApp after the Website sync, the 10-minute feed build, the hourly fetch and WhatsApp's own delay (up to about a day).
- If most photos break at once the WhatsApp catalog stops changing (old file served) until the photos are fixed; the scheduler log shows `Catalog feed not written`.
- A tester named without the word "tester" would be listed; renaming it on the Website removes it at the next fetch.
- One extra JPEG per published product on the shared storage (about 100–200 KB each).
- Instagram Shop can use the same catalog later without code (Indonesia has limited Shops features; checkout goes through the Website link).
