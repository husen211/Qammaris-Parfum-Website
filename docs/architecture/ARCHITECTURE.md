# Arsitektur aplikasi saat ini

Konsolidasi AUD-02 — 2026-10-07. Ini peta kode/boundary current, bukan catatan seluruh fase atau bukti runtime baru. Keputusan bisnis: [BUSINESS_RULES](../product/BUSINESS_RULES.md); status: [BACKLOG](../planning/BACKLOG.md); [riwayat sebelum konsolidasi](../history/2026-10-07-context/ARCHITECTURE.md). Journal production release PR31/`3c8d35f` was verified2026-10-08 ([BLOG-06](../verification/blog-06/README.md)); [P9-01](../verification/p9-01/README.md) remains older bounded catalog acceptance, not fresh global closure.

## Stack dan batas tanggung jawab

Laravel 12 / PHP 8.2+ (produksi dan CI: 8.3), Blade, Eloquent, MySQL/MariaDB, Tailwind 4/DaisyUI/Vite. React islands terbatas (navbar/elemen 3D), bukan router SPA. Form requests menangani HTTP validation; focused product operations pada `app/Actions/Products` menangani mutasi yang dipakai lintas form/import/feed. Services menangani parsing, snapshots, storage, dan client source; Support menangani query state/search/copy. Tidak ada generic repository atau event bus yang perlu ditambahkan.


Eloquent menolak lazy loading di `local` dan `testing` (`Model::preventLazyLoading` di `AppServiceProvider`, DB-LAZY-01): relasi yang dibaca per baris daftar (N+1) gagal di laptop dan tes, jadi relasi daftar wajib di-eager-load (`with`). Produksi dan staging tidak berubah.
The released PREF-03 correction introduces `preference-v1.2`/`pref-03.2-provisional`: browser active-step selection plus matching server canonicalization, budget minimum/maximum, time context, explicit non-sweet avoidance, unisex preference, and source-only non-sweet/time parsing. Sillage is excluded from projection evidence. Old result snapshots/feedback remain owned and unchanged; recalculation defaults previously unasked time to unknown and discloses it. Changing answer/parser code invalidates profile fingerprints, so rollout needs guarded preview/rebuild. [Research and correction proof](../verification/pref-03/question-revision/README.md) retain dated implementation evidence; [PR51 release](../verification/pref-03/question-revision/RELEASE.md) records staging, production profile rebuild381/replay0 and active v1.2. No new migrations or product-form fields.

PREF-03 UI adaptation of 21st.dev Multistep Form is live via PR53/c8e6530: six presentation groups over the existing11/10 dynamic questions, native Web Animations exit200ms/enter300ms with height cleanup, accessible stage/back controls and submit locking. Reduced-motion/unsupported-API fallback renders immediately. No React conversion, package/backend/parser change or profile rebuild required. [UI evidence and source provenance](../verification/pref-03/multistep-ui/README.md); the preceding ec39993 UI remains code-only rollback; [live release proof](../verification/pref-03/multistep-ui/RELEASE.md).

## Preference audit and isolated backend — PREF-01/02

Public `/fragrance-quiz` keeps the existing GET/POST entry points. When the preference flag is disabled it uses `FragranceQuizController` / `FragranceQuizService` with the legacy six-question config/session result. The authorized active beta uses the new wizard/results/feedback adapter and installed separate recommendation tables; the dated PREF-01 audit below predates that release. New operator `tools/fragrance-quiz/export-public-snapshot.php` captures only website public product fields/legacy outputs in enforced MySQL read-only transaction (rollback); `audit.php` is vendor-autoload-only offline processing, no Laravel bootstrap/DB/network. `FragranceNoteNormalizer` reads explicit versioned JSON search groups and preserves raw provenance; it is not a scoring engine, sensory evaluator or imported catalog mutation.

Committed [PREF-01 evidence](../verification/pref-01/README.md) separates pending Owner labels from observed legacy output. PREF-02 adds separate profile/revision migration code/models, `ProfileBuilder`/`PreferenceAnswers`/`RecommendationEngine`, `FragranceProfileStore` preview/rebuild/admin correction with transaction/revision guards, `fragrance-profiles:build`, and `FragrancePreferenceCatalog` behind default-disabled config. Legacy public caller retained behind the flag; profile migration now installed in staging/production for the authorized PREF-03 beta. Source/parser-bound overrides go stale explicitly; live offers/publication/status remain catalog authority. Standalone `tools/fragrance-quiz/evaluate.php` processes the local hashed public capture without DB/network and enforces hold-out fingerprint freeze. [PREF-02 evidence/runbook](../verification/pref-02/README.md) records technical tests and provisional source comparison, not human accuracy. The dated provisional reader pref-02.2 added exact catalog classification/heading lists and explicit character sweetness; partial explanations disclose missing support. The dated engine pref-02.3 gave explicit level/known-short-longevity compromises negative internal points while unknowns remain zero, with nonpositive totals excluded. [Current15-case review](../verification/pref-02/quality-v3/README.md) leaves human quality gates pending. [15-case development review](../verification/pref-02/quality-v2/README.md) preserves the earlier held-out evidence as history, without asserting new independent acceptance. PREF-03 now implements additive anonymous result/feedback tables, browser-HMAC/UUID seven-day private access, native wizard/local24h drafts, structured feedback and existing-admin reports/source-guarded correction in the released beta. Flag defaultsfalse; authorized production activationtrue after selected additive staging/production migrations,381 source profiles, main CI/deploy and live checks. [Observed release](../verification/pref-03/RELEASE.md). [Website proof](../verification/pref-03/README.md) and [beta ADR039](decisions/ADR-039-preference-website-beta.md) preserve pending independent quality/device gates; [ADR-037](decisions/ADR-037-fragrance-preference-review-first.md) and [approved phased plan](../planning/QAMMARIS_FRAGRANCE_PREFERENCE.md) define their boundaries. One item active, no automatic next phase.

## Katalog dan detail publik

```text
GET /products -> web route -> ProductController + ProductCatalogState
              -> published/visible eligibility + offer/brand/media Eloquent
              -> SearchMatcher + normalized filters/explicit sorting
              -> pagination -> Blade catalog + _catalog-card
GET /products/{slug} -> visibility check -> current offer/media/availability
                     -> Blade detail + validated catalog return context
```

File entry: `routes/web.php`, `app/Http/Controllers/ProductController.php`, `app/Support/ProductCatalogState.php`, `app/Support/SearchMatcher.php`, `app/Support/CatalogAvailability.php`, `resources/views/products/`.

Search reads scoped eligible metadata, scores all terms with exact/partial before bounded alphabetic typo matching, restricts IDs and binds relevance ordering in SQL. Numbers/SKU/UUID remain strict. Explicit sort stays authoritative; no-search default is best sellers then stable latest. Ahead of relevance and every sort, sold-out products order last (`Product::scopeSoldOutLast`, CAT-SOLDOUT-01, [ADR-072](decisions/ADR-072-sold-out-products-sort-last.md)); related products and the homepage rail use the same rule. Client option search uses equivalent matcher/shared fixtures. Description matching and external search infrastructure are absent from this current discovery path. Linear metadata cost is suitable for the observed hundreds, not an unmeasured scale guarantee ([ADR-027](decisions/ADR-027-relevant-typo-tolerant-search.md)).

GET state is allowlisted and reused in controls, pagination and detail return, with canonical detail URL free of query. Native browser navigation remains. Normal eligible detail GET can increment view_count. AUD-04 reuses `_catalog-card` for the detail's existing four eligible same-brand related products, with h3 headings, visible active-offer prices and lazy images. Square contain/whitespace balancing, image fallback and native-link feedback are shared with catalog/home; the unused `_card` is removed. Query/order/context are unchanged. Implementation evidence: [verification](../verification/aud-04/README.md); [production release](../verification/audit-release/README.md).

`HomeController` selects at most ten eligible best-seller IDs (ready ones first, sold-out ones only to fill the rest) using a daily circular window in Asia/Makassar and eager-loads those records. No write/cron/global timezone change. The homepage uses catalog-card presentation without price; catalog/detail retain price.

## Admin product, taxonomy, and media

```text
Session login -> auth + admin authorization -> admin controller/FormRequest
              -> shared offer/readiness/publication/media operations
              -> Eloquent transaction + Laravel product disk -> Blade result/context
```

Entry files: `app/Http/Controllers/AuthController.php`, `app/Http/Controllers/Admin/`, `app/Http/Requests/Admin/`, `routes/web.php`. AUD-05 routes both editor writes through `SaveProductEditor`: explicit field/notes payload, transaction, offer/media/publication orchestration and new-file rollback cleanup. `ProductEditorRequest` shares stable rules/messages/comparison validation while store/update retain draft/publish, current taxonomy, owned offer and image/availability differences. HTTP redirect/context and friendly errors stay in the controller; Blade is unchanged. Existing `SyncSingleOffer`, `AttachProductImage`, `EvaluateProductPublicationReadiness`, `PublishProduct` and media lifecycle operations remain authorities. Source-connected price protection stays inside the shared offer mutation. Editor file IO remains inside the DB transaction as before; failure compensation only covers new stored paths. [ADR-029](decisions/ADR-029-shared-product-editor-save.md), [AUD-05 verification](../verification/aud-05/README.md); [approved production release](../verification/audit-release/README.md).

One product retains one active `ProductVariant`; offer is selling-price authority, base_price compatibility mirror. Draft-without-size preparation may retain source price without inventing an offer. IDs, slugs, active/archived media and provider identities survive ordinary archive/code rollback. Brand/category archive/constraints protect existing relations.

Admin photo boxes (add/edit) accept Ctrl+V, drag-and-drop or the file picker; `resources/js/ui/product-photo-paste.js` tidies images in the browser (longest side ≤ 2000 px, WebP under 2 MB, transparency on white) and writes them into the form's own file input, so uploads keep the server validation and storage path (CAT-MEDIA-PASTE-01). Pasted photos are copied to the browser's IndexedDB just before submit and restored only when the same form page returns with validation errors; `product-publish-check.js` stops a publish (or a save of a published product) with any missing publish requirement before the request and names them all above the buttons (CAT-MEDIA-PASTE-02, CAT-PUBLISH-CHECK-01). In the description field, `product-text-paste.js` splits pasted marketplace text into notes, gender and size after the admin confirms (CAT-TEXT-PASTE-01), and `compare-price-options.js` offers rounded compare-at prices from the selling price (CAT-COMPARE-PRICE-01); both only fill form fields; `product-size-options.js` offers the catalog's eight most used sizes (CAT-SIZE-OPTIONS-01). `ProductMediaStorage` resolves the configured Laravel disk (`config/media.php`, `config/filesystems.php`); public URLs come from storage, never domain-hardcoded cloud code. Last verified production uses persistent public storage. R2 adapter/copy-verifier remain available from earlier staging work; no current R2 migration requirement. New file IO must be checked/cleaned on failed attachment; soft-archived files are retained for recovery.

## App feed, webhook, and automatic drafts/prices

```text
Internal app -> POST /integrations/qammaris-app/webhook
             -> raw-body HMAC + timestamp/payload bounds + throttle
             -> database qammaris-app job -> HTTP 202
Job / 30-minute schedule -> SyncQammarisAppFeed -> read-only HTTPS cursor feed
                         -> validate page (bad change_seq order = whole page refused;
                            an invalid product row is skipped and logged
                            as qammaris_app_product_skipped and listed in
                            qammaris_app_sync_states.skipped_products until it
                            arrives valid; shown on Data Qammaris App; a skipped
                            row where any one of hidden/active/merged_into/
                            department says hidden only hides (cached snapshot + linked product,
                            audited in qammaris_app_changes), never shows; listed
                            products label stale; same ID twice in a page = newest
                            row only (a newer skipped row drops the older valid
                            one); IDs compared lowercase; more than 10 skipped
                            rows refuse the page; more than 20 listed linked,
                            not-hidden products set last_error
                            qammaris_app_too_many_skipped while sync goes on, W2)
                         -> checkpoint/source/product locks
                         -> cached UUID snapshots + identity lookup
                         -> visible new UUID: PrepareQammarisAppDrafts
                         -> mapped product: availability + SyncQammarisAppPrice
                            (optional normal_price while the App discounts the product:
                             products.app_normal_price, shown by Product::struckPrice, APP-DISCOUNT-01)
                            (draft without offer + valid price + size in name: FillAppDraftOffer, ORD-12)
                            (draft + merged_into: FollowQammarisAppMerge moves the identity or retires
                             an untouched duplicate, CAT-APP-MERGE-01)
                         -> audit + checkpoint commit together
```

Entry: `routes/integrations.php`, `app/Http/Controllers/Integrations/QammarisAppWebhookController.php`, `app/Services/QammarisAppClient.php`, `app/Actions/Products/SyncQammarisAppFeed.php`, `routes/console.php`. Integration route is outside session/CSRF web middleware; HMAC protects this single receiver. Machine API key/secret stay config/env and are read-only upstream. 202 acknowledges a persisted job, not completed sync. A failed run keeps the checkpoint, logs `qammaris_app_sync_failed` with the reason, and stores that reason code (e.g. `qammaris_app_feed_unavailable`, `qammaris_app_invalid_checkpoint`; anything else `feed_sync_failed`) in `qammaris_app_sync_states.last_error` (W2).

Revision equal/older is no-op. Feed stores hidden/active/merged/source/ETA metadata; visibility is separate from publication. Connected status has no expiry/outage downgrade. Valid newer source price updates existing selling/base/comparison price through shared operations; missing/invalid/hidden source retains price for review. Existing names/slugs/media/publication are not overwritten. New drafts parse explicit size/concentration; duplicate candidates are held, not rebound or published.

Daily product work happens on `/admin/products` (CAT-ADMIN-ONE-01): tabs Semua / Perlu dicek (`Product::needsAppCheck`: App-linked, not archived, hidden in the App or without a priced offer) / Belum tayang / Tayang / Diarsipkan, row notes from `EvaluateProductPublicationReadiness::forReview`, and the editor's App panel reads the cached snapshot. The App data page below is reached from the list footer, not the navigation. Admin app inbox reads cached source metadata, not live upstream writes. Drafts that got their App price before ORD-12 are listed on the Products page and filled once by an Owner action (`FillAppDraftOffer::applyWaiting`, audited per product). Manual sync queues the same job; historical unlinked snapshots require actor-bound immutable preview/apply. Details: [ADR-025](decisions/ADR-025-recurring-app-catalog-admin-workflow.md), [integration runbook](../runbooks/QAMMARIS_APP_INTEGRATION.md). Staging-only launch CLI contracts remain restricted; production recurring flow does not remove those guards.

## Imports and audit

```text
Auth/admin + CSRF -> bounded upload/preview -> actor-owned batch + rows
                 -> explicit guarded apply -> shared product operations -> audit
Applied image candidates -> database product-import-images jobs
                         -> allowlisted downloader -> product disk
                         -> guarded append/attachment -> per-slot outcome
```

Canonical provider CSV and internal-ID bulk maintenance remain distinct contract versions with persisted source/hash/state/actor guards and idempotent transactions. Read-only snapshot/report exports are allowlisted and formula-safe. Protected resolution and maintenance do not mutate publication/availability/slug/media/identities through unintended fields. Details: [ADR index](decisions/README.md), ADR-011–019.

Recurring Shopee entry: `AdminShopeeContentController` + Shopee requests → `ShopeeContentXlsx`/`ShopeeContentPreviewer` → actor-owned immutable `shopee-content-v1` source/rows, newer `content-v2` proposals → `ApplyShopeeContent`/external identity/offer operations. Paired Basic/Media files join by product code. Exact existing Shopee identity precedes conservative unique matching; human choice resolves ambiguity. Size override needs per-row explicit confirmation and excludes mismatched source description.

AUD-05 extracts `ShopeeContentGuard` for the unchanged batch actor/contract and row payload assertions reused by writes, image queue and image target. Existing write collaborators and controller image queues are injected; the image target no longer resolves the content-write orchestrator. No import contract/lock/dispatch changes.

Content fingerprint excludes price/stock/timestamps it does not write, protects identity/size/content/publication/hidden/media baseline, and revalidates payload integrity. Explicit recheck changes proposals/audit only. Recoverable row conflicts are held; safe rows proceed; no-op makes no product/media/job writes. Photo queue/attach repeats source/media guards and appends up to three without replacing cover. Publication is a separate readiness-checked selection. Network IO remains outside business transactions.

AUD-03 uses `ShopeeContentReview` for one read-only row summary shared by controller totals/filtering and Blade rendering. Distinct targets use `EvaluateProductPublicationReadiness::forReview` with one grouped slug query; write operations still call fresh `handle` readiness. GET does not refresh proposal fingerprints or mutate products. New Shopee blocked-image outcomes carry a reason; review distinguishes retryable download/cover dependency from protected target/media/capacity holds, with conservative legacy fallback. An applied-image hold needs editor review or a new export pair, not pending-content recheck. No new import framework or schema. Local375-row proof408→25queries: [AUD-03](../verification/aud-03/README.md); [approved production release](../verification/audit-release/README.md). [ADR-026](decisions/ADR-026-recurring-shopee-content-import.md), [Shopee runbook](../runbooks/SHOPEE_ADMIN_IMPORT.md), [P8-10 proof](../verification/p8-10/README.md).

AUD-07 adds `RecordProductAdminChange` and one additive `product_admin_changes` table. Editor saves require the authenticated actor explicitly, lock/read current product state, and record one combined committed outcome. Gallery primary/move/archive and direct restore pass that actor to existing operations; `ArchiveProduct` coordinates its state/history transaction. Changed field groups only, description/notes/SKU/key hashes and active-gallery IDs/order/primary metadata; no request body, file/URL or customer/user credential fields. Audit failure rolls back the same transaction and uses the existing new-file cleanup; unchanged operations create no record. Imports/feed retain their original separate audits and non-human callers do not invent an admin actor. IDs intentionally remain historical without FK deletion coupling; no history route/model observer/generic framework, backfill or automatic purge. Authenticated account identity does not prove physical human identity or distinguish shared-session automation. [ADR-031](decisions/ADR-031-admin-product-change-history.md), [runbook](../runbooks/ADMIN_PRODUCT_AUDIT.md), [verification](../verification/aud-07/README.md); [approved production release](../verification/audit-release/README.md).

## Restock requests to the App Daftar Tunggu (WAIT-01)

```text
Sold-out product page -> POST /products/{slug}/kabari (throttle restock-request, flag QAMMARIS_WAITLIST_ENABLED)
  (STOCK-04: also a product this browser was just refused; its request carries a note for staff)
  -> RestockRequestController (validation, honeypot) -> RestockRequests::record
     (one per product and number hash per 60 days; restock_requests row = outbox)
  -> DeliverRestockRequest job + qammaris:restock-requests:deliver (every minute)
  -> App POST /api/integrations/website/waitlist/events, signed with OrderApiSignature (order webhook client and secret)
  -> 200 delivered (contact data cleared) | 400/422 failed | other errors retried until 24 h
```

Product links for the Daftar Tunggu message (WAIT-02, read-only, outside the frozen Order API OpenAPI baseline):

```text
App GET /integrations/qammaris-app/orders/v1/product-links?app_product_ids=<id>,<id> (1-50 ids, each [A-Za-z0-9_-]{1,128})[&include=description]
  -> AuthenticateOrderApi (same client, secret and path+query signature as the Order API)
  -> ProductLinkApiController: qammaris_app identities whose product is published, active and not hidden in the App
  -> 200 {"data":[{"app_product_id","url": route('products.show', slug),"image_url","thumbnail_url"}]}; other ids are left out; bad ids -> 422 validation_failed
  -> with include=description each row also has "description" (plain text as on the product page, CRLF -> LF, cut at 3,000 characters, null when empty)
     and "notes" ({"top"|"middle"|"base": [strings]} with only filled groups, null when none); any other include value -> 422 validation_failed
```

Product descriptions for QAASi (QAASI-DESC-01): the App assistant answers aroma and notes questions from the public product page text. Only the App's `GET /api/commerce/product-descriptions` asks with `include=description`, for at most five products per question, and keeps the answer in memory for 10 minutes; the POS photo sync keeps calling without it, so its rows carry no text.

POS product photos (POS-PHOTO-01, issue #208): `image_url` is the primary photo (`ProductMediaStorage::url`, null without a stored file) and `thumbnail_url` its 320 px WebP for the Qammaris POS grid, null until generated. `ProductThumbnails` writes one WebP per photo (longest side 320, never enlarged, quality 78, about 5 KB on average) into the flat `product-thumbs/` directory of the product disk, named after the original path (nested paths get a short hash), so URLs never change content; each file is written aside, verified and renamed into place, and originals are only read. The scheduler runs `qammaris:product-thumbnails` every minute without overlap (lock expires after 10 minutes; at most 100 new files or 20 s per run, with a PHP time limit) for primary photos of App-linked products, so the first runs are the backfill and later uploads follow within a minute; nothing is generated inside the API request. A broken or missing source is skipped for a day (cache marker set before decoding). The production scheduler runs with umask 077, so the directory is set public after writing; files take the disk's public visibility.

App product-row photos (POS-PHOTO-02): `thumbnail_small_url` is the same photo at 128 px on the longest side (`ProductListThumbnails`, a `ProductThumbnails` with another size and the flat `product-thumbs-128/` directory, about 2 KB), shown in the 42 px boxes of Qammaris App's Daftar stok, Pembelian and Barang OTW; null until generated. The same `qammaris:product-thumbnails` run makes both sizes per photo (320 px first); its limit of 100 new files counts both together, and a size that throws (for example a bad directory setting) stops for that run while the other carries on.

WhatsApp catalog feed (CAT-META-01, [ADR-070](decisions/ADR-070-whatsapp-catalog-from-meta-feed.md)): `GET /feeds/meta-catalog.csv` (`routes/feeds.php`, no web middleware, `X-Robots-Tag: noindex`) returns `storage/app/feeds/meta-catalog.csv` from the `local` disk, or 503 before the first build; the request builds nothing. `qammaris:catalog-feed` (every 10 minutes) writes that file aside and renames it, from `App\Support\MetaCatalogFeed`: published, non-tester products with an active offer above zero, a brand and a catalog photo, using the page's price/compare price and `effective_availability` (`in stock` only for available), links from `APP_URL`, text kept plain. Storage errors, or fewer than half of the listable products with a local photo having a usable one, an empty result, or (without `--force`) under half the previous file's rows keep the previous file. `ProductCatalogImages` writes a square JPEG (500–1,024 px, white background, quality 85) per primary photo into `product-catalog/` of the product disk; until it exists a JPEG/PNG original stands in. `qammaris:catalog-images` runs every minute with the thumbnail limits and lock and resumes after the last checked image id (`catalog-images:after-id`, reset after a full pass). Both copy services extend `ProductPhotoCopies` (path naming, aside-write-verify-rename, one-day retry marker, EXIF orientation, public directory under umask 077). Google Merchant Center (CAT-GOOGLE-01): the same run writes `storage/app/feeds/google-merchant.txt` from the same rows (`MetaCatalogFeed::googleTsv`: tab-delimited, one line per product, only values with a double quote quoted, Google availability values, 150-character titles, `identifier_exists=no`), served by `GET /feeds/google-merchant.txt`; Free local listings (CAT-GOOGLE-02): the same run writes `storage/app/feeds/google-local-inventory.txt` (`MetaCatalogFeed::googleLocalTsv`: `store_code`, `id`, `availability` per App-linked product (`availability_source` = `qammaris_app`, flagged as `in_store` by `rows()`); store code `services.google_merchant.store_code`, empty = file not written and an old one deleted; production default in config, empty elsewhere; no shrink guard of its own because fewer lines under-claim while a kept file would over-claim stock), served by `GET /feeds/google-local-inventory.txt`. The product page states the same in-store status in one line (CAT-GOOGLE-03: `CatalogAvailability::storeStatus` is the single rule for the page line and for `in_store` in `rows()`: App-linked, not a tester, status available or sold out), linking `/store/location`. All files are written aside and verified before any is renamed, so a refused build or failed write keeps every previous file. `CatalogFeedController` serves them. `qammaris:google-local-push` (every minute) sends the local file's changed lines to the Merchant API through `GoogleMerchantClient` (service account JSON key at `services.google_merchant.credentials`, default `storage/app/google-merchant/service-account.json`, made on the server by `ensureKey()` when `client_email` is set; only its public certificate is served at `GET /feeds/google-merchant-certificate.pem`; the Cloud project is registered once before the first push), remembering what was sent in `storage/app/feeds/google-local-inventory.sent.json`; the daily file fetch stays the baseline.

Old Website customers for the one-off App import (MEMBER-02 step 5, read-only, outside the frozen OpenAPI baseline, off unless `QAMMARIS_ORDER_API_CUSTOMERS`):

```text
App script website-customer-import -> GET /integrations/qammaris-app/orders/v1/customers?cursor=&limit= (1-200)
  -> AuthenticateOrderApi -> CustomerExportApiController: non-anonymized customers with a completed or running V2
     order, by id: name + normalized number, completed/open counts and the latest of those orders; no addresses or notes;
     one notice log line per page (request id + row count only)
```

Member tier lookup (MEMBER-01, flag `ORDERS_MEMBER_BENEFITS`, [ADR-067](decisions/ADR-067-member-identity-by-whatsapp-number.md), [contract draft](../integrations/MEMBER_BENEFITS_V1_DRAFT.md)):

```text
POST /checkout/ongkir {mode: instant, latitude, longitude, phone?, area_kode?}
  -> MemberBenefits::freeLocalShipping(phone, goods, kode, latitude, longitude): kelurahan in config free_shipping_areas (Kota Palu)
       -> lookup: QammarisAppClient::memberBenefits -> App POST /api/public/v1/members/benefits {phone}, X-Api-Key
          answer cached 10 min per number (keyed hash), a failure 60 s; any failure = no benefit
       -> tier eligible and goods >= min_spend
       -> the pin is in Kota Palu: PinKecamatan (OpenStreetMap, cached) names a Palu kecamatan, or without an answer
          the pin is within 5 km of a Palu kecamatan centre
  -> ShippingQuotes::answer(..., $benefit): instant options with charged 0, percent 100 and `benefit`
     (kind, tier, label, min_spend, waived, phone_hash, kode); the browser only gets the label
POST /checkout -> CartController::placeOrder: the option's number (keyed hash) and kode must equal the order's
  -> OnlineOrder::applyShippingQuote keeps `shipping_quote.benefit` (kind, tier, label, min_spend, waived)

An order staff made (created_by set), step 4:
ShippingQuotes::forOrder($order) -> every option (instant, J&T): MemberBenefits::forStaffOrder(order, lines priced)
  -> the order's number is eligible and lines less approved discounts >= min_spend: charged 0 with `benefit`
     (staff page "Hitung ongkir otomatis", Ubah pesanan, order link; refused later for another number or switch off)
An ongkir staff typed (OnlineOrderDetails::updateByAdmin, ChangeOnlineOrder): MemberBenefits::waiveTypedFee
  -> shipping_payer store_free, tier in the order history; not for cash_to_driver or an order with a payment

The paperbag (PAPERBAG-01), from the same answer (`free_paperbag`), in `online_orders.packaging_benefit` + `packaging_fee` 0:
POST /checkout/paperbag {phone} (resources/js/checkout-paperbag.js) and CreateOnlineOrder::fromWebsiteCheckout
  -> MemberBenefits::checkoutPaperbagTier(phone, goods, checkout_key): shown as free = kept for that checkout, number and goods
Every other V2 change: MutatesV2Order::mutateV2 -> MemberBenefits::pricePaperbag, right after the paperbag snapshot
  -> only when the paperbag choice, the number or the goods after discounts changed and no money came in
  -> primePaperbag asks the App before the lock (on the order link within 3 different numbers per order)
```

Whose tier counts is decided in one place, `MemberBenefits::memberPhone($order)`: the buyer's number.

Buyer and recipient (MEMBER-03, [ADR-073](decisions/ADR-073-buyer-and-recipient-are-two-people.md), [r4.9 note](../integrations/R4_9_BUYER.md)): `customer_*` stay the recipient; `online_orders.buyer_name` / `buyer_phone` (`62…`) are set only for somebody else, and `member_phone_proof` is a keyed hash of the number proven to be the buyer's.

```text
POST /checkout {other_buyer, buyer_phone} -> CheckoutRequest -> CreateOnlineOrder::fromWebsiteCheckout
POST admin/orders/{order}/v2/buyer -> OnlineOrderDetails::setBuyer ("Ya" in the points box, the Pemesan card, "Sama dengan penerima")
  -> sets the proof, relinks the customer record, refused while the order holds another member's points
Order link, change request, Data penerima, Buat pesanan -> MemberBenefits::changeRecipient fills the recipient: somebody
  else (the number before it stays the buyer's) or a correction (the new number replaces it)
Buat pesanan with a chosen customer -> CreateOnlineOrder fills the buyer from the customer record first
Every save -> OnlineOrder::keepBuyerApart: the same number = no separate buyer; a number matched with the chat stays the buyer's
Read through OnlineOrder::buyerPhone()/buyerName() (chats, greetings, RememberCustomer) and MemberBenefits::numberProven
```

`OnlineOrder::shippingBenefitLabel()` names the benefit on the customer page, the WhatsApp messages and the staff order page while the ongkir is still the free one. `resources/js/checkout-shipping.js` sends the buyer's number typed so far and the kelurahan with an instant price request and prices again when either changes, only while `memberBenefits` is true in the page config; the couriers stay on screen meanwhile, and the total and button of the checkout's step 2 wait for the chosen one (at most 15 seconds). On the link of an unpaid order staff made (`pricesRecipient`) the typed name and number go with every price request. `ShippingQuotes::forOrder($order, $recipient)` leaves the benefit out when they give the order another member number (`benefit_withheld`, the hash of the number it is for), without asking the App about the typed one; an option with either mark has `member_price`, and only those are priced again when the recipient changes. `fitsRecipient` refuses an option priced for the other answer. Staff pages (Pelanggan, the order's "Pemesan") show `MemberBenefits::tierLabel()` ("Member Gold") from the same cached lookup.

Member points and App vouchers on an order (MEMBER-02 step 4, flag `ORDERS_MEMBER_REDEEM`, App plan 0040, [r4.8 note](../integrations/R4_8_MEMBER_REDEMPTION.md)). By staff:

```text
GET staff order page -> memberBox(): MemberRedemptions::applyRefusal(order) / releaseRefusal(order)
  -> a member's number that was only typed (NUMBER_UNPROVEN): the box asks "Customer chat dari 08…?", nothing else shown
  -> MemberRedemptions::wallet(order) -> QammarisAppClient::memberWallet(phone, order public id)   (fresh, no cache)
POST member-redemption (points, voucher_ids) -> MemberRedemptions::apply
  -> lock per order -> mutateV2: write member_redemption_pending (revision checked)
  -> QammarisAppClient::putMemberRedemption (declarative)    4xx = nothing changed; timeout/5xx = pending.unsure
  -> mutateV2: one approved adjustment kind member_redemption (amount = -App discount, details = App answer)
POST member-redemption/release -> DELETE at the App -> adjustment removed
```

Qammaris App keeps the point and voucher ledger; the Website stores only the App's answer. Payment (`RecordOnlineOrderMoney::recordPayment`) refuses while the total is not certain, packing while `member_redemption_pending` is set; `ChangeOnlineOrder` refuses while the order holds points or vouchers. Cancel calls nothing: the App releases when it reads the cancelled order.

By the customer at the checkout (MEMBER-03, [ADR-075](decisions/ADR-075-customers-prove-their-number-with-a-code.md)), with the same flag and the Owner's switch at the App:

```text
POST /checkout/poin, /checkout/poin/status {token} -> CheckoutMemberController (no session) -> CheckoutMember
  -> QammarisAppClient::createPhoneProof / phoneProof: the code to send, and the number it came from
  -> proven: memberWallet(phone) for the card (cart/_member_points, checkout-member.js), asked at most every 15 seconds
POST /checkout/poin/isian {token, draft} -> CheckoutMember::keep: the form as it is now, for a page that is loaded again
POST /checkout {points, vouchers[]} -> CheckoutMember::forOrder: is the buyer the proven number? then the wallet is read again
  -> another buyer, or something changed: CheckoutMemberRefused, back to step 2, no order (nothing picked: an order without the proof)
  -> CreateOnlineOrder::fromWebsiteCheckout: order + member_redemption_pending (source customer) in one transaction
  -> MemberRedemptions::settleForCustomer: PUT at the App    refused = full price; no answer = stays pending
POST /pesanan/{token}/poin {retry|release}, qammaris:orders:settle-member-points (every minute)
  -> settleForCustomer again (a refusal now becomes "release"), or withdrawForCustomer
```

- **Proof.** Three records per checkout in the cache, each `checkout-member:<hash of the part and checkout_key>` and encrypted with a key made from `APP_KEY` and the checkout key: `proof` (the last two codes, their state, the number) and `draft` (the form) for 120 minutes, `wallet` (the App's last answer) for 15 seconds. The token is the signed checkout key. Limiters `checkout-member`, `checkout-member-status` and `checkout-member-keep`. The App's switch is read once a minute for all; the card is rendered hidden until the App has said yes.
- **Kept form.** `checkout-member.js` sends the whole form from the first tap on WhatsApp: at most once a second while something changes, and when the page is left. Each form carries the time it was read from the page and they are stored one at a time, so one that comes in late does not replace a newer one. `CartController::showCheckout` fills it in again only when the page has no old input.
- **Certain total.** `OnlineOrder::totalIsCertain()` is the one answer to "can the App still move what the customer owes"; paying, the messages, the timeline, Pesanan Saya and held stock ask it. `coveredByPoints()` makes `OnlineOrderMoney` count a final total of Rp0 as paid.
- **Two calculators, one table of cases.** `App\Support\MemberSavings` and `resources/js/checkout-member/logic.js` are both tested with `tests/fixtures/member-savings.json`; the App decides in the end.
- **Page.** `checkout-member.js` puts the discount on the card and fires `member-points` on the form. `syncOrder` in `cart/checkout.blade.php` is the only place that works out ongkir, total, ways to pay and the button; it announces a change as `checkout-total`, and `checkout-steps.js` then ignores a tap meant for what stood there before. `checkout-member.js` does the same for the card and the ways to pay when an answer changed the card's height.

## Cart, recipient checkout, and UI navigation

```text
Detail add -> validated cart POST -> session IDs/quantity + confirmed feedback
Navbar cart link -> GET /cart -> current public offer/availability resolver
GET checkout -> server/session review fingerprint -> recipient Blade form
POST checkout -> CheckoutRequest -> current catalog + review guard
              -> InquiryWhatsApp::orderUrl -> WhatsApp composer redirect
```

`CartController`, `app/Http/Requests/Cart/`, and `app/Support/InquiryWhatsApp.php` retain routes and numeric cart JSON fields. Public labels use keranjang/pesanan; helper name is historical. Only available, published, positive-price offers proceed. Required name/phone/address and bounded optional postcode/note are not stored in order/customer tables or application logs; failed validation may use temporary session old input. No-store/no-referrer responses limit application/browser caching. Cart remains after redirect because actual WA sending is unobservable. No numeric reservation/payment/order ledger ([ADR-028](decisions/ADR-028-whatsapp-order-checkout.md)).

STOCK-01 ([ADR-071](decisions/ADR-071-checkout-refuses-quantity-above-app-stock.md)): `App\Actions\Orders\CheckoutStock::shortages()` maps cart lines of App-linked products (`product_external_identities`, provider `qammaris_app`) to App UUIDs, asks `QammarisAppClient::stock()` (`POST {base}/products/stock`, `X-Api-Key`, 2 s connect / 4 s timeout, strict answer shape) and subtracts quantities of `active` orders not yet packed, handed over or keep-set-aside. `CartController` uses it in add/update (JSON 422 "Stok tidak cukup." / "Stok habis.", lowering always allowed), index (red label, checkout disabled), showCheckout and both submit paths (redirect to the cart). Switch `orders.stock_check` (`ORDERS_STOCK_CHECK`, default on); App failure logs `checkout_stock_unavailable` and refuses nothing. STOCK-02: `CheckoutStock::review()` also lists the lines the App confirmed; `placeOrder` saves it as `online_order_items.stock_checked`, held quantities include drafts with a checked line or payable (ORD-15 window from creation, or deadline + 15 min) or paid toward, and `OnlineOrderItem::needsStockCheck()` (2 pcs or more and not `stock_checked`) replaces the old "every line is 1 pcs" test in `OnlineOrder::payableBeforeConfirmation()`, `OnlineOrderTimeline`, the admin Konfirmasi card and the checkout button. STOCK-03: `CheckoutStock::forStaff()` answers `GET /admin/orders/product-stock` (`orders.manage`, `variants[]`, optional `order` being changed) with the App's count, what other orders need and what this order may take; `resources/js/ui/order-stock-note.js` writes "Stok di sistem N" under a quantity above it on Buat pesanan and Ubah pesanan. The answer never disables or refuses anything, and `store`/`change` do not look at it. STOCK-04: a refusal with nothing left (`sold_out: true` in the JSON) is remembered in that browser's session (`App\Support\RefusedStock`); `product-cart.js` loads the product page again and `ProductController::show` asks the App once more (only for such a session) and renders the sold-out page with the WAIT-01 form, without the "juga di toko" line. The catalog, feeds and every other visitor keep Tersedia; the mark goes when a bottle fits again.

UI-FIT-01: `KeepCartBackup` (web group) mirrors the session cart into the encrypted 7-day cookie `qammaris_cart` (`variant id => quantity` only, `App\Support\CartBackup`) and restores it into a session without a cart, so an expired session no longer empties the cart. A 419 on the HTML `POST cart/checkout` (render callback in `bootstrap/app.php`) redirects to the checkout with old input (no token, quote or checkout key) and one line, or to the cart when no cart is left. Error pages (`resources/views/errors/`: 404, 419, 429, 500, 503, 4xx, 5xx) share the standalone `errors/layout` (no navbar or database) with one button; under `/admin` it leads to the admin login. [ADR-068](decisions/ADR-068-cart-backup-and-branded-error-pages.md).

ORD-04 (flag `ORDERS_WEBSITE_CHECKOUT` + `ORDERS_V2_ENABLED`): POST checkout → session `checkout_key` check → `CreateOnlineOrder::fromWebsiteCheckout()`.
- **Creation.** Guest V2 order with `created_by` null, `source=website`, lifecycle `draft`. The catalog is re-read in the transaction, and the unique `checkout_key` makes it idempotent.
- **After save.** The cart is cleared and the customer is redirected to `/pesanan/{token}`, which opens `InquiryWhatsApp::websiteOrderUrl` once.
- **Confirmation.** `OnlineOrderFulfillment::confirmWebsiteOrder()` moves draft → active.
- **Contract.** API v1 r4.2 unchanged; a draft has `queue=null`.
- **Limits.** Throttled by the named limiter `website-checkout`.
- **Phase-2 columns** (nullable): `district`, `subdistrict`, `shipping_estimate`, `shipping_estimate_source`, `weight_grams` on variants and order items; ORD-13 fills `shipping_estimate(_source)` and the JSON `shipping_quote` when checkout priced the courier (item weights stay empty; checkout counts 800 g per unit).

See [ADR-044](decisions/ADR-044-website-checkout-orders.md).

ORD-30 (checkout address after kliketc.com): reference table `wilayah_kelurahan` (kode Kepmendagri primary, kelurahan, kecamatan, kota, provinsi, kodepos, lower-case `search`), filled by its own migration from `database/data/wilayah_kelurahan.tsv.gz` (`App\Support\Wilayah::import`, idempotent upsert; re-run with `php artisan qammaris:wilayah-import`).
- `GET /checkout/wilayah?q=` → `Wilayah::search` (≤20 ranked rows) or, when empty, `App\Actions\Orders\WilayahAreas::search` (Biteship areas, cached as before).
- `GET /checkout/wilayah?kode=` → `WilayahAreas::resolve`: Biteship area of kecamatan + city, postcode preferred; cache `wilayah-area-v1:{kode}`.
- `CheckoutRequest` / `CustomerOrderDetailsRequest` accept `delivery_area_kode`; `WilayahAreas::destination()` trusts it only when the cached kode → area id equals the posted `delivery_area_id`, then the order gets subdistrict/district/postcode.
- Pin map (customer): `checkout-shipping/map-search.js` + `places.js` (Places API New autocomplete in a session, `fetchFields(['location'])`) + `suggestion-list.js` (ARIA combobox/listbox), only with the Google map. Admin card: `order-pin-card.js` uses the same `places.js`/`suggestion-list.js` when `pinTextIntent()` says the text is a search. See [ADR-064](decisions/ADR-064-kelurahan-reference-and-google-place-search.md).
- Staff "Cara menerima" (Owner 2026-12-07): `_customer-fields` and `v2/edit` render three `fulfillment` radios in `[data-fulfillment-choice]` from one partial, `admin/orders/_fulfillment-choice` (ADM-06, 2026-12-12: sized by its own width with a Tailwind `@container`, full-width rows below 42rem and three tiles above; `_customer-fields` places its columns by the card width the same way); `resources/js/ui/order-fulfillment-choice.js` shows `[data-show-for]` blocks (address, kode pos, Titik antar card) per choice, stops "Buat pesanan" while nothing is chosen, and compares the card's point with `orders.shipping_quotes.service_area` to offer the other choice (`pin:shown` event from `order-pin-card.js`). A luar-kota pin is checked by `MapsLink::anywhereRule()` (readable point or Google URL, no Palu box); Dalam Kota keeps `MapsLink::rule()`.

ORD-33 (staff luar kota destination): "Daerah pengiriman" in `admin/orders/_area-field` (Buat pesanan, Data penerima, Ubah pesanan, a saved address) posts only `wilayah_kode`; the dialog is `partials/area-dialog` and the search is `checkout-shipping/area-search.js`, shared with the checkout; `ui/order-area-field.js` binds the staff fields (no Biteship lookup in the browser). Search: `GET admin/orders/wilayah` (`AdminOnlineOrderV2Controller::areas`, limiter `staff-area`). Requests use `Admin\StaffDestinationRules` (kode checked against `wilayah_kelurahan`, required for luar kota unless an older destination keeps its address); `OnlineOrder` and `CustomerAddress` fill postcode/kecamatan/kelurahan from the row on save. J&T: `ShippingQuotes::jntToDestination()` → `WilayahAreas::resolve()` + `jnt()`, falling back to `jntToPostcode()`. See [ADR-066](decisions/ADR-066-staff-luar-kota-destination-by-kelurahan.md).

ORD-32 (order made at the payment step): with checkout pricing the checkout is two steps on one page (`data-checkout-step` on the form, `[data-step-panel]` 1 and 2, `resources/js/checkout-steps.js` + `checkout-steps/logic.js` for the recap and `history.pushState`). The page's own submit handler moves step 1 → 2 and refuses step 2 without a way to pay (unless points cover the total); only step 2 posts. `App\Support\PaymentMethods::available()` (transfer always, QRIS only with the store image) is the single list for `CheckoutRequest`, `OnlineOrderController::pay` and `changePayment` (`POST /pesanan/{token}/cara-bayar`, which calls `OnlineOrderDetails::choosePaymentByCustomer`). `orders.customer` shows only the chosen way when the order has one. See [ADR-065](decisions/ADR-065-order-made-at-the-payment-step.md).

POS-02 (flag `ORDERS_MAJOO_CASHIER`, default false since W10 2026-12-19; the store moved to Qammaris POS on 2026-12-13): `AdminOnlineOrderV2Controller::recordPayment` requires `recorded_in_majoo` and defaults the ledger source to `majoo` only while it is on; off, the source defaults to `proof_in_chat` and no form writes `recorded_in_majoo` (column and `payment.recorded_in_majoo` in the Order API kept for older orders). [ADR-063](decisions/ADR-063-majoo-switch-removed-after-cutover.md), [runbook](../runbooks/POS_CUTOVER_MAJOO.md).

ORD-04 revision (Owner UAT 2026-10-11): `OnlineOrderFulfillment::assertPaid` gates preparation, claims, courier/J&T and handover (`PaymentRequired` → API `409 invalid_transition`, `details.reason=payment_required`). `OnlineOrderStepper` derives the five-step stepper from backend state for the admin page; `OnlineOrderMessages::paymentInstructions` builds the copyable total with accounts from `store_payment_accounts` (verified, active only; `StorePaymentAccounts` operations, gate `orders.payment-accounts`). Customer side: `CustomerOrderHistory` (Pesanan Saya per browser, 10 days; each entry keeps the SHA-256 of the customer link that browser opened and is shown only while it equals the order's `customer_token_hash`; a new customer link deletes the order's entries, and a stale or hash-less entry is deleted when the list is viewed; a replayed checkout after a new link redirects to the cart instead of the new link, ORD-34). `CatalogAvailability::syncIsStale` reads `qammaris_app_sync_states`. [ADR-045](decisions/ADR-045-payment-gate-and-order-stepper.md).

AUD-06: `Support/Rupiah` shares the whole-price input rule across editor/CSV/`SyncSingleOffer`, and converts stored decimal rupiah to integer hundredths for exact multiplication/sums. Canonical decimal strings bind the quote and feed Blade/WhatsApp formatting; numeric compatibility JSON casts occur only at output. Add/update/remove totals now resolve every remaining item from current catalog data; an unresolved cart returns `cart_total: null`, never a partial/stale total. `/cart/data` retains its 409 review response. The unused session-price `cart_total()` helper is removed after tracing consumers: product JS uses success/count, cart-page JS reloads, navbar history refresh uses count only. Whole prices display without decimals; hypothetical legacy fractions retain exact display/arithmetic and are flagged in the editor, with no data rewrite. Cart wrapping handles longer totals on small screens. [ADR-030](decisions/ADR-030-whole-rupiah-and-current-cart-totals.md), [verification](../verification/aud-06/README.md); [approved production release](../verification/audit-release/README.md).

`product-cart.js` runs confirmed-success Web Animations flight with reduced-motion fallback; `cart-page.js` serializes quantity/removal mutation feedback. Header points directly to /cart, not drawer. Shared layout destination skeletons observe native same-tab links/valid submits; pageshow resets pending state and timeout recovery never replays POST. No HTML-fetch/swap router; Blade navigation recreates document/navbar DOM. Touch rules/device limits remain explicit, not inferred from mouse viewports.

## Online orders — ORD-01 (released PR55, 2026-10-12)

```text
Admin session + auth/admin + CSRF -> AdminOnlineOrderController + OnlineOrder*Request
  -> CreateOnlineOrder (Product::orderableByAdmin active offer: published or App draft, ORD-12 -> item price snapshot, hashed + encrypted tokens)
  -> OnlineOrderWorkflow (row lock, revision/from-stage guard, event in same transaction)
GET/POST /pesanan/{token}        -> OnlineOrderController (customer details until paid, status)
GET/POST /tugas-pesanan/{token}  -> OnlineOrderStaffController (shipping steps + fee advance only)
Views: OnlineOrderTimeline (per-audience allowlist) + x-order-timeline, OnlineOrderMessages -> copy/wa.me
```

Tables `online_orders`, `online_order_items` (snapshot, historical catalog IDs without cascade), `online_order_events` (append-only timeline/audit). Token lookup uses the SHA-256 hash; the `encrypted` cast copy lets admins re-copy links; regeneration invalidates. Bearer pages are throttled and send no-store/no-referrer/noindex, with a neutral 404 for unknown/expired/replaced links. `InquiryWhatsApp` gains `textUrl`/`shareUrl`/public `plainText`; at ORD-01 the cart checkout path was unchanged and stored nothing; ORD-04 later made it save a V2 order. No package, queue, scheduler, payment, or Majoo integration. [ADR-048](decisions/ADR-048-online-order-links-and-tracking.md), [runbook](../runbooks/ONLINE_ORDERS.md), [verification](../verification/ord-01/README.md).

## Admin access — ORD-02a (released PR55, 2026-10-12)

```text
Login (email|username, no remember-me) -> session auth_version + last activity
      -> RateLimiter (counted before the password check): identifier+IP 5/min, then 10 / 15 min per account (all roles; lock 15 min, 1 hour once the day
         window holds 30 failures; counted under a Cache::lock because the file cache does not increment atomically) (the 10th failure sets a separate 15-min lock key; only failures count: a
         sign-in takes its own attempt back and never resets strangers' failures in the shared bucket)
         (unknown name: per hashed name); a device whose encrypted qammaris_login_device cookie lists the account
         with its current auth_version (id.version.token, 1 year, max 5; AdminKnownDevice, re-issued on the account's own
         password change, kept on logout) uses its own bucket instead (W6)
admin.* routes -> auth + AdminMiddleware (active, auth_version, 12h idle, must-change-password)
               -> can:{catalog|blog|orders|users}.manage (+ orders.finance) -> FormRequest gate -> action gate
AuthorizationServiceProvider: super_admin | staff_order | admin (legacy) | customer
ManageAdminUser: lock all Super Admins + target, last-Super-Admin guard, auth_version bump, user_admin_changes in transaction
qammaris:grant-super-admin: explicit, previewed, audited bootstrap (actor null)
```

STAFF-CATALOG-01 ([ADR-069](decisions/ADR-069-staff-order-completes-products.md)): gate `products.edit` (Super Admin, legacy admin, and Staff Order for non-archived products) guards `admin.products.index|edit|update` and `admin.products.images.*`; `ProductUpdateRequest` authorizes with the product and, for accounts without `catalog.manage`, pins sale price, compare price and SKU to the stored values before validation. A route-table test fails if any new `admin.*` route lacks its area ability. ORD-01 order operations use `orders.manage`, `orders.finance`, and the order-aware `orders.cancel`. [ADR-049](decisions/ADR-049-admin-roles-and-user-management.md), [runbook](../runbooks/ADMIN_ACCESS.md), [verification](../verification/ord-02a/README.md).

### Order state dimensions (ORD-02c slice 1, released PR55)

- `online_orders` gains these columns (migration `2026_10_08_300001`):
  - `public_id` (ULID) and `source`;
  - `lifecycle`, `payment_status`, `preparation_status`;
  - courier: booking responsibility, provider, status;
  - `jnt_status`, `handover_status`, `handed_to`, `delivery_status`;
  - their timestamps.
- `App\Support\OnlineOrderLegacyState` maps ORD-01 `stage` to these columns. One class serves both the backfill (event times) and a transitional `OnlineOrder::saving` hook.
- The sync is one-way while the ORD-01 screens still drive `stage`. ORD-02d reverses the authority and removes the hook.
- Slice 2 ([ADR-051](decisions/ADR-051-order-cutover-and-money-ledger.md)):
  - `state_model` (`legacy`|`v2`) is fixed per order. The stage hook runs for legacy rows only; ORD-01 step operations refuse V2 rows.
  - `online_order_payments` is an append-only ledger with reversal rows.
  - `App\Actions\Orders\RecordOnlineOrderMoney` handles payments, refund decisions, payouts, reversals and reconciliation. Gate `orders.refund` = Super Admin (Staff Order too since ORD-27). A refund decision needs `OnlineOrder::refundDecidable()` (cancelled or completed; WEB-03), because it takes the order out of `paid` and packing, handover and completion need `paid`; on a running order an existing decision can only be removed (0 → `refund_due_amount` null). Partial `admin/orders/v2/_ledger` lists the ledger with reversal in the Pembayaran step and, whenever that step is not current (`OnlineOrderStepper::current() !== 'pembayaran'`), in the V2 Keuangan panel. `RecordOnlineOrderMoney::reverse` refuses a payment entry when `OnlineOrder::paymentEntriesLocked()` (completed, or active and handed over or Biteship driver booked).
  - `App\Support\OnlineOrderMoney` derives `refund_status` and the refund part of `payment_status`.
- Slice 3:
  - `App\Actions\Orders\OnlineOrderFulfillment` holds the V2 operations: preparation, packing with exact per-line quantities, courier responsibility/request, J&T with atomic `picked_up` → handover and optional tracking, handover, delivery, issues, and cancel.
  - The operations are shared by the Admin PWA (ORD-02d) and API v1 (ORD-02e). `App\Support\OrderActor` represents a Website user or an App employee.
  - Typed exceptions map to the contract error codes: `OrderRevisionConflict`, `InvalidOrderTransition`, `OrderValidationFailed` (fields), `OrderActionNotAllowed`.
  - One logical change = one revision + one event (ULID `public_id`). A repeated identical step is a no-op.
  - `App\Support\OnlineOrderV2State` sets V2 defaults, derives `stage` for rollback, and auto-completes when the completion rule holds.
  - New: `online_order_issues`; `line_id` on items; `packed_items`; App actor columns on events.
  - `ORDERS_V2_ENABLED` (default false) is the cutover switch for new orders.
- Slice 4:
  - `customers` (normalized phone, indexed, not unique) and `customer_addresses` (confirmed, archived not deleted); `online_orders.customer_id` and `customer_address_id`.
  - `App\Actions\Orders\OnlineOrderCustomers` links a customer, saves a confirmed address, and copies a saved address into an order. Nothing happens automatically.
  - ORD-31: `OnlineOrderCustomers::updateAddress()` lets staff edit a saved address (Pelanggan page, `CustomerAddressUpdateRequest`); orders keep their copied fields. `customer_addresses.edited_by` / `edited_at` record the last edit.
  - `App\Support\PhoneNumber` is the shared normalizer, also used by checkout.
- Slice 5:
  - Keep columns on `online_orders`. Ops live in `OnlineOrderFulfillment`; `keepState()` derives `expired`; the V2 normalizer converts/releases the keep.
  - `online_order_adjustments` + `OnlineOrderAdjustments`: request; approve/reject under gate `orders.approve-adjustment`, Super Admin. Approved amounts enter `customerTotal()`. #250: `OnlineOrder::chargesLocked()` (handed over or `biteshipBusy()`) is the one rule that the bill may not go up: `MutatesV2Order::mutateV2` compares `customerTotal()` before and after every V2 change and refuses a rise (`OnlineOrder::CHARGES_LOCKED`), covering Tambahan, paperbag and ongkir in `updateByAdmin`, and change requests; `ChangeOnlineOrder` and the adjustment form use the same helper. `OnlineOrderV2State::snapshotPackagingFee()` runs before money is worked out, so a paperbag switch counts in the same change. `OnlineOrderMoney::basePaymentFromLedger` treats an order that took money and now owes 0 as paid.
  - `online_order_change_requests` + `OnlineOrderChangeRequests`.
  - Shared V2 lock/revision/settle: `Concerns\MutatesV2Order`.
- `App\Support\OnlineOrderState` is the single rule set for `queue`, flags and `canComplete`, matching contract r4.1 §7/§9 and Owner R8.

### V2 order screens (ORD-02d, released PR55)

- `AdminOnlineOrderController@show` hands V2 orders to `AdminOnlineOrderV2Controller`.
- Routes: `admin.orders.v2.*` (`can:orders.manage`); `admin.orders.money.*` (`can:orders.refund`, also for ORD-01 reconciliation); `admin.orders.customer-search` (JSON).
- Each action calls exactly one V2 operation with the posted revision. Typed exceptions become a section-scoped `order_notice` (success / error / conflict) and field errors.
- `OnlineOrderDetails` is the V2 counterpart of ORD-01 data edits, the customer form, and the customer link.
- ORD-05: `RememberCustomer::link()` (same normalized WhatsApp number = same customer) runs in the order transaction of admin creation, the customer link, admin detail edits and website confirmation; `rememberAddress()` runs in `markHandedOver`. `AnonymizeCustomer` (gate `customers.delete`, Super Admin) clears customer/order/change-request/outbox personal data and bumps each order's revision so the App receives the cleared copy. Pages: `AdminCustomerController` (`admin.customers.*`, `can:orders.manage`). Backfill: `qammaris:customers:backfill` (preview unless `--apply`, no revision bump).
- ORD-10: the customer link and checkout write "Metode pembayaran ongkir" into `shipping_payer` through `OnlineOrder::customerSetsShippingPayment()` / `customerShippingPayer()` (local courier: customer choice; J&T: `added_to_transfer`). `OnlineOrderStepper::totalIsFinal()` treats `cash_to_driver` as final without an amount.
- ORD-13 (`ORDERS_SHIPPING_QUOTES` + `BITESHIP_API_KEY`): `CartController@shippingQuote` (`POST cart/checkout/ongkir`) and `@shippingAreas` (`GET cart/checkout/wilayah`) use `ShippingQuotes` / `BiteshipClient`. Options are cached one by one (`shipping-quote:<hash of checkout_key>:<id>`, 30 min, bound to `checkout_quote`), and Biteship area labels only in the site-wide `biteship-area-label:<id>` cache: the checkout's parallel price and pin requests each save the whole session they read, so lists kept in the session lost each other's entries (ORD-21); `placeOrder` resolves the posted `shipping_option` id and `CreateOnlineOrder::fromWebsiteCheckout` writes `shipping_fee`, `shipping_estimate(_source)=api` and `shipping_quote` (JSON). `OnlineOrderDetails::updateByAdmin` refuses raising it. Payment step: `OnlineOrder::payableBeforeConfirmation()` (website draft, flag on, total final, every line quantity 1) and `customerCanPay()` drive the customer page; `POST pesanan/{token}/bayar` (`OnlineOrderController@pay` → `OnlineOrderDetails::choosePaymentByCustomer`) stores `payment_preference` and redirects to WhatsApp with `InquiryWhatsApp::paymentProofMessage()`; the store QRIS is `store_info.qris_image_path` on the product media disk (`AdminStorePaymentAccountController@qris`). Front end: `resources/js/checkout-shipping.js`, lazy `checkout-shipping/map.js` (Leaflet/OSM). [ADR-057](decisions/ADR-057-checkout-shipping-quotes-biteship.md).
- ORD-14 (same flag + key, webhook needs `BITESHIP_WEBHOOK_SECRET`): `BiteshipCourier` (`book`, `refresh`, `cancel`) around `BiteshipClient::createOrder/order/cancelOrder` and three `OnlineOrderFulfillment` operations: `startBiteshipBooking` (reserve under lock, quiet save), `finishBiteshipBooking` (answer of that attempt), `applyBiteshipStatus` (re-read Biteship order → quiet driver details, or handover + `owner_fund` cost at pickup, delivered, freed step on failure). State lives in the nullable JSON `online_orders.courier_booking` (state, attempt, courier, Biteship id/status/price/link/driver, booked_by). Routes `admin.orders.v2.biteship.{book,refresh,cancel}` and `integrations.biteship.webhook` (`POST integrations/biteship/webhook/{secret}`, no session/CSRF; body only names the order). Automatic changes use `OrderActor::biteship()` (`actor_type=system`, `source=biteship`), accepted only by `run(..., allowSystem: true)`. Views: `admin/orders/v2/_biteship.blade.php`, customer page courier block. [ADR-058](decisions/ADR-058-admin-courier-booking-biteship.md).
- ORD-22: Biteship allows one order.status webhook per account; `BiteshipWebhookController` queues `ForwardBiteshipWebhook` for an `order_id` it does not know, posting the raw body to `APP_BITESHIP_FORWARD_URL` with `X-Qammaris-Biteship-Secret` (`APP_BITESHIP_FORWARD_SECRET`), 5 s timeout, 3 attempts, status-only logs; the answer to Biteship is unchanged. `qammaris:release-check` shows whether it is on. [ADR-060](decisions/ADR-060-biteship-webhook-forwarded-to-app.md).
- ORD-23: `OnlineOrder::customerFormAsksPin()` (v2, Biteship on, handover pending, `awaiting_customer`/`active`, not a website instant quote, no courier yet) puts a `[data-pin-field]` in the order link's form; `CustomerOrderDetailsRequest` requires `pin_latitude/pin_longitude` inside the Palu service area for `local_delivery`, and `OnlineOrderDetails::submitByCustomer` stores it as the Google Maps `location_url` (directly, or before a change request). Staff set the pin in the "Titik antar" card (`admin/orders/_pin-field`) of Buat pesanan, Data penerima and Ubah pesanan; it writes the `location_url` field (`OnlineOrderStoreRequest` accepts a Palu Google Maps link). ORD-28: that card holds its own map and no dialog (`resources/js/order-pin-card.js`; the field ↔ map sync is `pinCard` in `checkout-shipping/logic.js`: the centre of the map is the pin, a map on the store is an empty field, and only a centre more than `MAP_MOVE_PIXELS` from where the page last put it counts as staff moving it; `given` is the point staff gave, which a map move does not change and "Cari" / Enter go back to while the field holds what the map wrote). The map is created with `inline: true` (`createPinMap` / `googlePinMap`): wheel zoom only after a click, two-finger pan on a coarse pointer, Google's `cooperative` gestures; it is made when its box first has a size (`ResizeObserver`), so hidden steps and closed `<details>` make none. `resources/js/order-pin.js` with the map dialog serves the order link only: the saving `[data-order-pin]` and the form-filling `[data-pin-field]`.
- ORD-24: `App\Support\MapsLink` reads a pasted pin (plain coordinates, a Google Maps link, or a `maps.app.goo.gl` Sharelok followed for at most five redirects that stay on Google hosts, 5 s timeout, successes cached 30 days); `OnlineOrderUpdateRequest`/`OnlineOrderStoreRequest` store a readable one as the canonical `https://www.google.com/maps?q=lat,lng`, refuse coordinates outside the service area and keep an unreadable Google link as typed. Front end: `checkout-shipping/pin-map.js` chooses Google Maps (`google-maps.js`: Maps JavaScript API) when `services.google_maps.browser_key` is set, else Leaflet/OSM, and falls back to OSM if Google fails; `logic.js pointFromText` gives the same parsing in the browser. ORD-28: the dialog's place search (Photon, Google Places) is replaced by a paste field (`checkout-shipping/pin-paste.js`, `logic.js pinPaste`); a Sharelok short link is read through `POST admin/orders/read-pin` (order staff, `throttle:30,1`) or the public `POST /titik-antar/baca` (`ReadDeliveryPinController`, limiter `pin-read`: 10 a minute and 60 an hour per IP, short links only, answers the point or `readable: false`).
- ORD-26 ([ADR-061](decisions/ADR-061-address-first-priced-shipping-everywhere.md)): one shipping block (`cart/_shipping.blade.php`, `checkout-shipping.js`) for the checkout and the order link: area first, pin only around Palu, then Instan / Reguler / Ambil di toko (`shipping_option=pickup`). `ShippingQuotes::forOrder()` keeps an order's options per order id and lines (`orderCart()`); `answer()` and `requestRules()` serve both `cart/checkout/ongkir` and `POST pesanan/{token}/ongkir`. `OnlineOrder::customerPicksShipping()` decides when the link prices (`CustomerOrderDetailsRequest` maps `delivery`/`customer_address` and resolves the option); `staffPricesShipping()` gates the admin's `orders/{order}/v2/shipping/quotes` and `shipping/quote` (`OnlineOrderDetails::priceByAdmin`). `applyShippingQuote()` is shared with `CreateOnlineOrder`; `shipping_quote.chosen_by` marks link/staff prices, which `dropChosenShippingQuote()` clears on pickup, ongkir by admin, or a moved pin.
- ORD-27 ([ADR-062](decisions/ADR-062-staff-change-orders.md)): `ChangeOnlineOrder` replaces an order's lines (kept by `line_id`, new at catalog price) and delivery before handover, also after payment; `orders/{order}/v2/ubah` (page, save) and `ubah/ongkir` (Biteship prices for the edited lines, `ChangeOrderRequest::cartOf`). `basePaymentFromLedger` nets refunds without a refund decision; `RecordOnlineOrderMoney::returnOverpayment` records a returned overpayment. `orders.refund` includes Staff Order; owner-level overrides use `orders.owner`. ORD-35: changed lines also clear a confirmed keep set-aside (`keep_stock_confirmed_at`, read by the App's online-order stock).
- ORD-29 (card #211): the admin create form is one form in two client-side steps (`resources/js/ui/order-create-steps.js`, `data-step` on the form; no step state on the server beyond `data-step-initial` after a refused save). `App\Support\RecipientRequest` owns the "Minta data ke customer" message per cara menerima; `admin/orders/_recipient-request.blade.php` hands it to `resources/js/ui/order-recipient-request.js` (show, copy, chat link). `POST admin/orders/recipient-request` (`can:orders.manage`, `throttle:60,1`) answers the wa.me link for a typed number through `InquiryWhatsApp::textUrl()` and stores nothing.
- ORD-15:
  - `qammaris:orders:expire-unpaid` (scheduler, every 5 minutes, `ORDERS_UNPAID_CANCEL_HOURS`, default 48) keeps `online_orders.payment_due_at`: it sets the deadline when an order becomes payable (`ExpireUnpaidOrders::expirable`: `customerCanPay()`, nothing received, no active keep, not handed over), saved without a revision, and clears it otherwise; every unpaid draft/active V2 order is visited in id order with `chunkById` (a fixed batch of 200 used to let unpayable drafts crowd out new orders, W1); a Website draft that cannot be paid and has had no event for `ORDERS_ABANDONED_DRAFT_DAYS` (default 7, 0 = off; `ExpireUnpaidOrders::abandoned`) is cancelled by `OnlineOrderFulfillment::cancelAbandonedDraft`;
  - `OnlineOrderFulfillment::expireUnpaid` cancels an overdue order under the lock as `OrderActor::system()` (`actor_type=system`, `source=system`, "Sistem (otomatis)");
  - the scheduler starts the sweep and the minute tasks that can take long (member points, thumbnails, catalog photos, catalog feed) with `runInBackground()`, so `schedule:run` ends within the minute and the host's `flock -n` tick does not skip the next one (W9);
  - held stock (`CheckoutStock::heldByOrders`) counts only V2 orders: a legacy order left active holds nothing (W3);
  - logos: `App\Support\PartnerLogos` and `<x-partner-logo>` (files in `public/images/partners`).
- The ORD-01 workflow and bearer staff links refuse V2 orders.
- `CreateOnlineOrder` options (source, repeat customer, saved address) apply in the order's transaction.
- `OnlineOrderMessages::staffGroupV2` uses the stable task link `admin.orders.task`. It opens the Admin PWA order page, or the App page when `QAMMARIS_ORDER_APP_TASK_LINKS=true`.

### Order API v1 for Qammaris App (ORD-02e, released PR55)

```text
App -> /integrations/qammaris-app/orders/v1/* (routes/integrations.php)
       AuthenticateOrderApi (flag, size, client, timestamp, HMAC current|previous, rate limit)
       -> OrderApiReadController | OrderApiWriteController
          writes: OrderApiIdempotency (key reserved in the effect's transaction, READ COMMITTED, deadlock retry)
                  -> OnlineOrderFulfillment (same operations as the Admin PWA; OrderActor::app with key + X-Request-Id)
       -> OrderSerializer -> envelope validated in tests against resources/order-api/openapi-v1.json
OnlineOrder created/updated (V2) -> integration_outbox -> DeliverOrderWebhook / qammaris:orders:deliver-webhooks (every minute)
       -> App events URL, fresh timestamp/signature per attempt, give-up 24 h -> Integrasi App (Super Admin) resend
```

- Tables: `online_order_claims` (unique order+task), `integration_idempotency_keys` (7 days), `integration_outbox`, `online_order_costs` (unique `expense_ref`). The J&T QR is stored on the private `local` disk.
- App actors must hold the task claim (contract §8.1). Website users are not claim-gated. A Super Admin can release a stuck claim with a reason (`admin.orders.v2.claims.release`).
- While the API is enabled, Website users cannot open V2 issues until contract r4.2 is approved.
- `qammaris:order-api:fixtures` builds synthetic staging scenarios and refuses production.
- r4.6 draft: `items[].app_product_id` is read from the line's current `qammaris_app` identity (`Product::qammarisAppIdentity`, eager-loaded with `OrderSerializer::ORDER_RELATIONS`), never snapshotted ([r4.6](../integrations/R4_6_APP_PRODUCT_ID.md)).
- r4.7 draft: `member.phone` is the order's own number through `PhoneNumber::normalize` (`OrderSerializer::memberPhone`); a completed order keeps it after the recipient is hidden so the App can count past spend, a cancelled one does not; nothing is stored for it. `totals.shipping_benefit` is read from `shipping_quote.benefit` while `shippingBenefitLabel()` holds ([r4.7](../integrations/R4_7_MEMBER_PHONE.md)).
- [ADR-041](decisions/ADR-041-order-api-v1-implementation.md), [runbook](../runbooks/ORDER_API_STAGING.md), [verification](../verification/ord-02e/README.md).

### Owner API v1 for the Owner's assistant (OWNER-API-01)

```text
App -> /integrations/qammaris-app/owner/v1/*?actor=<App Owner id> (routes/integrations.php + routes/order-actions.php)
       AuthenticateOrderApi (credentials of the Order API, own rate bucket; the admin pages' throttles are off here)
       -> ActAsWebsiteOwner (actor in app_owner_ids -> active Super Admin, OwnerApi::enter)
       -> IdempotentOwnerWrite (changes: one transaction per Idempotency-Key; off for Biteship and member points)
       -> [RawImageBody] image body -> ordinary upload
       -> OwnerOrderController | OwnerProductController | OwnerCatalogController | OwnerCustomerController
        | AdminOnlineOrderV2Controller (order actions, shared with the admin pages)
       -> same actions and form requests as the admin pages -> OrderData | ProductData | CustomerData
```

- `routes/order-actions.php` declares every change to an order once; `routes/web.php` loads it for the admin pages, `routes/integrations.php` for this door. A test compares both.
- `OwnerApi::handles($request)` is true only behind `ActAsWebsiteOwner`. It decides that `AdminOnlineOrderV2Controller` answers with data, that a refusal goes on to the API's error answer, that unnamed form fields are filled from what is stored (`OwnerApi::fillUnnamed`), and that an order event gets source `claude`. `OwnerApi::owns($request)` only says that a request came to this address.
- `CourierRequestUnanswered` and `MemberRedemptionUnanswered` mean that Biteship or the App did not answer. Admin pages show their message like a refusal; this door answers 503 `outcome_unknown`.
- `AnonymizeCustomer` also redacts the stored answers about that customer (`OrderApiIdempotency::redact`).
- The filters and searches of the admin lists live in `OnlineOrderList`, `ProductList` and `Customer::directory`.
- [ADR-074](decisions/ADR-074-owner-api-for-the-owners-assistant.md), [contract](../integrations/QAMMARIS_OWNER_API_V1.md).

### Admin PWA (ORD-02b, released PR55)

```text
routes/admin-pwa.php (no web group, no cookies): /admin/manifest.webmanifest, /admin/sw.js, /admin/offline
admin layout + /admin/login: admin._pwa-head + resources/js/admin-pwa.js (public pages never load them)
/admin/login, /admin/logout (web); /login -> /admin/login; guests on /admin/* -> /admin/login (bootstrap/app.php)
admin group + login: cache.headers no_store;private
```

- The worker's scope is `/admin`. It caches only `/build/assets/*`, `/images/pwa/*` and the offline page, in `qammaris-admin-static-<version>`. Navigations go to the network only.
- Product edits (`POST /admin/products/{id}` with files, the form with the photos) are not handled by the worker at all; other form posts, archive and Tambah manual included, keep the offline page. Kembali on the loading screen fires `qammaris:navigation-cancel`, which releases the submit guard of forms marked `data-release-on-cancel` (the product editor and its set-primary photo form) so they can be sent again (CAT-PUBLISH-HANG-01).
- Logout and forced logout land on `/admin/login` with a flag. That page then deletes `qammaris-admin-*` caches. `Clear-Site-Data` is not used.
- `ADMIN_PWA_ENABLED=false` ships an unregistering worker.
- Order creation dedupes by `online_orders.submission_token` per creator.
- [ADR-050](decisions/ADR-050-admin-pwa.md), [verification](../verification/ord-02b/README.md).

### Public website PWA (PWA-01, released PR55)

```text
routes/public-pwa.php (no web group, no cookies): /manifest.webmanifest (404 when off), /sw.js, /offline
layouts/app.blade.php only: pwa._head + resources/js/public-pwa.js; data-public-pwa/sw/scope on <html>
PublicPwaController: identity "Qammaris Perfumes", id/scope/start "/", icons /images/pwa/public-*
```

- The worker's scope is `/`. It caches only `/build/assets/*`, `/images/pwa/public-*` and `/offline`, in `qammaris-public-static-<version>`. Navigations go to the network only.
- It never intercepts `/admin*`, `/login`, `/logout`, `/tugas-pesanan*`, `/integrations*`, `/api*`, cross-origin or non-GET requests. On `/admin`, the more specific Admin worker wins once registered.
- `PUBLIC_PWA_ENABLED` (default false) ships a worker that removes only `qammaris-public-*` caches and the `/` registration. There is no `Clear-Site-Data`.
- The checkout form refuses to submit while offline.
- [ADR-047](decisions/ADR-047-public-website-pwa.md), [verification](../verification/pwa-01/README.md).

## Runtime, deployment, and verification boundaries

## Blog foundation — BLOG-01 installed

```text
Admin session + auth/admin + CSRF -> BlogPostStore/Update/RevisionRequest
  -> SaveBlogPost -> BlogHtmlSanitizer + verified BlogMediaStorage (file IO first)
                 -> transaction + fresh row lock + revision check
                 -> BlogPost + RecordBlogPostChange -> after-commit sitemap invalidation
  -> ChangeBlogPostArchive -> revision + archive/restore-as-draft + same-transaction history
Public /blog/category/detail/sitemap -> BlogPost published/isPubliclyVisible excludes archives
```

Entry: `AdminBlogPostController`, `app/Actions/Blog/`, `app/Services/BlogMediaStorage.php`, `BlogPost` and additive `2026_10_07_000002_add_blog_write_safety.php`. Requests/HTTP feedback remain in controller/request; explicit admin actor, allowlisted writes, stable slug and existing sanitizer retained. New image disk/path explicit, old legacy resolver unchanged when disk null. Old image is not deleted; failure cleans only this write's new upload. Cache error after commit cannot remove attached image. Views/no-op do not change editorial timestamp/revision. Historical editorial time is null until a real editorial change.

Archive leaves publish flag/date intact but public queries exclude it; restore becomes draft. `blog_post_changes` records action/admin/article/revision/time and changed safe metadata/hashes, no cascade/backfill/full request/body/file URLs. Human/machine attribution is implemented by BLOG-05; production machine identities remain unprovisioned. UI adds archive filter, restore, revision conflict/reload and a contained keyboard-scrollable table; no public redesign. [ADR-032](decisions/ADR-032-blog-write-foundation.md), [runbook](../runbooks/BLOG_FOUNDATION.md), [verification](../verification/blog-01/README.md), [approved later scope](../planning/QAMMARIS_JOURNAL.md).

## BLOG-02 — editorial CMS

Installed in production with BLOG-01 through the approved Journal release. Additive migration000003 adds nullable category_id, subtitle/alt/featured/SEO title and managed blog taxonomy/tag pivot without rewriting article rows or the historical category enum. Eager-loaded category relation is authoritative when assigned; null falls back to legacy name. Public category/filter queries support both paths and preserve the four old URLs. Taxonomy management adds immutable names/slugs and reversible active status; no deletion/backfill.

BlogPostStore/Update/PreviewRequest share BlogEditorialRules. SaveBlogPost locks current article/revision, category and selected tags, sanitizes content, validates new publication readiness, syncs tags and metadata with the same blog audit transaction; omitted tags preserve, explicit empty clears. Existing published metadata omissions remain review tasks. No-op/editor load/view does not advance editorial time. Dedicated blog-editor Vite entry imports Tiptap3.31.4 only for create/edit; one shared Blade form and field component provide persistent native sections, visual/HTML modes and HTML fallback.

POST/PUT preview routes remain behind admin/session/CSRF. They render transient data through the same blog.show/RenderBlogContent as public reads, without saving uploads/articles or incrementing views/history. noindex/no-store/no-referrer plus sandboxed desktop/mobile frames. Product markers retain only validated ID; child HTML is discarded and public current name/URL resolved at read time. Rich price/status cards, ordered relations and responsive media are implemented by BLOG-04; no catalog writes. [ADR-033](decisions/ADR-033-blog-editorial-cms.md), [editor guide](../runbooks/BLOG_EDITOR.md), [evidence](../verification/blog-02/README.md).

## BLOG-03 — public Journal and SEO

Installed in production with BLOG-02 through PR31. BlogController shares public/category/search listing and current visibility guard. JournalSearch applies bounded metadata matching to titles/excerpts/active tags/eligible marker-product and brand names; sanitized body is literal normalized phrase only. Candidate scan is linear, product resolution batched; no search infrastructure or new dependency.

RenderBlogContent returns safe HTML, unique H2/H3 anchors, optional TOC after three H2, table overflow wrappers and eligible current product links. Public/preview renderer stays shared; no persisted body rewrite. Dedicated journal.js/CSS load only on public Journal views. Native navigation/search/pagination keep shared destination skeleton; copy has selectable-URL retry and images have one-shot placeholder fallback.

Additive migration000004 adds canonical/OG overrides and index/follow defaults. BlogEditorialRules validates HTTPS URLs without credentials/fragments, SaveBlogPost writes existing revision/audit transaction; sensitive SEO text/URLs are hashes in history. JournalMetadata renders safe BlogPosting/BreadcrumbList based on visible facts. Layout defaults remain for other pages. Sitemap caches XML plus absolute expiry, caps TTL/HTTP max-age at next publication boundary, uses editorial/publication lastmod, excludes nonindexable/external-canonical articles and keeps existing cache invalidation key.

The BLOG-03 scope itself does not implement resize/full product cards/API; BLOG-04/05 supply those features. Existing content/media/IDs/slugs/authors retained; current catalog remains read-only. [ADR-034](decisions/ADR-034-public-journal-search-seo.md), [operator guide](../runbooks/JOURNAL_PUBLIC.md), [verification](../verification/blog-03/README.md).

## BLOG-04 — owned media and components

Installed in production with BLOG-03 through PR31. Additive000005 creates article-owned BlogMedia metadata/variant rows and nullable featured pointer/ordered JSON lists. BlogImageProcessor verifies originals, enforces5MB/6000px/12MP/estimated memory limits, generates immutable bounded WebP original+chosen crop generations and compensates only new derivatives. GD/WebP unavailable uses original with warning; no automatic backfill or purge. SaveBlogMedia scopes parent IDs, revision/row locks and existing transactional audit; featured alt stays synchronized, feature archive is blocked until replacement. Media form saves separately from writing and requires editor reload after revision changes.

BlogComponentRules validates owned active media/gallery and bounded existing catalog/article IDs, structured FAQ/references and no self-reference. Sanitizer retains canonical ID/plain-text markers; RenderBlogContent reconstructs trusted media/gallery/callout/CTA/fixed YouTube/related article HTML and current public catalog cards. Ordered hidden/draft/archive targets disappear on read. JSON IDs normalize to integers, explicit clear differs from omitted fields, and no catalog write occurs. Tiptap atomic nodes and native repeaters preserve visual/HTML content; public native gallery/FAQ remain usable without scripts. Existing preview sandbox limits persist. [ADR-035](decisions/ADR-035-journal-media-and-components.md), [runbook](../runbooks/JOURNAL_MEDIA.md), [evidence](../verification/blog-04/README.md).

## BLOG-05 — draft automation

BLOG-05 code/schema is installed with BLOG-04 through PR31; the production API gate was enabled after separate Owner approval2026-10-08 ([activation](../verification/journal-activation/README.md)). Additive `2026_10_08_000001` creates separate machine actors, Sanctum hashed token records and unique hashed idempotency reservations; nullable blog ownership does not rewrite existing articles. `routes/api.php` adds only versioned draft/media/taxonomy/public-product lookup routes. Feature gate false by default; Sanctum Bearer-only guard never consumes admin cookies. Ability/ownership/state and shared per-actor limits apply. Safe JSON errors/private responses remain scoped to this API prefix; Qammaris App integration routes are unchanged.

SaveBlogPost/SaveBlogMedia share explicit human/machine authorization after row locks and bounded DB deadlock retries; PATCH preserves omitted data. IdempotentBlogWrite reserves a unique key before IO and completes resource pointer/revision inside the shared write transaction via internal callback. Audit/attachment/completion roll back together; newly prepared media compensates on failure. Replay checks current ownership/state. Pending crash needs operator investigation, not automated expiry. RecordBlogPostChange attributes actor_type=machine without a new generic audit layer. AssignBlogDraft provides admin-only draft assignment/revocation with revision/audit, preserving editorial time. BlogAutomation CLI issues only scoped expiring machine tokens after explicit activation; one local machine actor/token was subsequently issued under the explicit activation approval.

[ADR-036](decisions/ADR-036-journal-draft-automation.md), [contract](../api/JOURNAL_AUTOMATION.md), [operator/agent guides](../runbooks/JOURNAL_AUTOMATION.md), [evidence](../verification/blog-05/README.md). Staging MySQL/GD and production migration/release passed in [BLOG-06](../verification/blog-06/README.md); Owner editorial walkthrough remains separate; local credential activation/read verification completed in the later approved operation.

## Runtime, deployment, and verification boundaries (current)

GitHub stores code/locks/docs, not .env/database/uploads. CI builds/tests; production workflow accepts successful same-repo main-push CI, enable flag and production environment; server activation marker/current revision/pending-migration guards apply. Feature-branch build cannot deploy. Even documentation merged to main can trigger this configured path; Owner release approval remains separate.

Last verified production uses per-commit releases/current link with protected shared env and persistent storage. Existing minute scheduler/watchdog maintain a single database worker for app/feed and image queues. The scheduler and worker logs are appended by shell redirection and never rotate on their own, so `qammaris:logs:trim` (daily 03:40 UTC) empties any `storage/logs/*.log` above 20 MB in place, keeping its last 2 MB in `<name>.1` (W8, bug sweep 2026-12-19). Deployment does not reseed/replace runtime data or implicitly migrate; code rollback retains shared DB/media/checkpoints/audits. File Manager is not required for routine code release. [Deployment runbook](../runbooks/HOSTINGER_GITHUB_DEPLOYMENT.md), `.github/workflows/production-release.yml`, `tools/hostinger/`.

The draft-only Journal machine API code/schema is installed in production and disabled by default; production was subsequently activated for one local agent; it is not a catalog/payment/order write API. Device/native upload/new upstream event timing and populated production checkout remain Not confirmed in [P9-01](../verification/p9-01/README.md). Tests, historic release counts and unknowns are evidence at their recorded dates, not fresh production verification.

Static delivery (PERF-01, 2026-10-23): Hostinger CDN is active for qammarisparfum.id. Pages and admin keep Laravel's `no-cache`/`no-store` private headers and pass through as `DYNAMIC`; only static files are edge-cached. `public/.htaccess` gives images/video/fonts 30 days and content-hashed Vite `js`/`css` one year `immutable`, so a changed static file must ship under a new name (Vite hashes and `store()` uploads already do). Homepage hero videos are poster-first: no `autoplay`/`src` in HTML; `resources/js/ui/hero-video.js` attaches the source after `load` only to columns the current layout shows and skips reduced motion/Data Saver. Inter is self-hosted (`public/fonts/inter/`, `@font-face` in `resources/css/app.css`, latin subset preloaded); public and admin layouts no longer load Google Fonts.

Database connections (OPS-DB-BURST-01, 2026-10-25): Hostinger shared MySQL refuses new connections above ~20/s with `[2002] Operation not permitted`. The `mysql` driver uses `App\Support\RetryingMySqlConnector`, which retries only that refusal with short jittered backoff; one request still opens at most one connection.

Search signals (SEO-01, 2026-10-25): `RedirectWwwToCanonicalHost` (global, first) moves `www.<APP_URL host>` permanently to the APP_URL host (301 for GET/HEAD, 308 otherwise). Catalog pages are `index,follow` and self-canonical including `?page=N`; any filter, sort or search makes them `noindex,follow` with a canonical of their normalized query. Product pages emit Product (Offer with `itemCondition` and `availability` only for available/sold-out) plus BreadcrumbList. `App\Support\StoreProfile` builds the one Store node (NAP from `config('store.profile')`) on `/store/location`; `/store/about` references the same `@id`. The sitemap omits the noindex quiz and gives lastmod only from real change dates.

Collection pages (SEO-03, 2026-10-25): `ProductController` serves `/products`, `/koleksi/{collection}` and `/brand/{brand:slug}` through one catalog path. `App\Support\CatalogCollection` (from `config/catalog_collections.php`) fixes gender or brand via `ProductCatalogState::lockedTo()`; locked filters stay out of `query()` (URLs, canonical, hidden inputs) and of the active-filter count, and the view hides their fields. The same robots rule applies (plain page indexable, any extra filter noindex). Product links from a collection carry `?koleksi=<key>` so "Kembali" returns there; the product's brand name links to its brand page when one exists. Footer (cached brand availability, cleared on `Brand` save), home brand row and sitemap link the pages.

## Store About — ABOUT-01

`GET /store/about` → `StoreController::about` → existing cached`StoreInfo` read, curated`config/store_about.php`/`store_about_media.php` → Blade About, semantic rating/review partials, page-onlyVite`about.css`/`about.js`. No schema/write/API/CMS abstraction. Story/review changes are reviewed code content; six complete attributed Google Maps reviews are curated from Owner-provided screenshots and escaped through the existing review partial; source/date limits are documented. Twenty-seven WebP480/768/1200-budget derivatives preserve original composition and do not upscale; native master width is the srcset descriptor.

Lightbox uses native`dialog`, click-only links, arrow controls/keyboard, Escape, focus restoration and image-failure text; no-JS image links still open. Native`details` FAQ and anchor navigation remain usable without JS. Instagram iframe is constructed only after explicit click, exact static source allowlisted, with status/timeouts and permanent direct fallback. About no longer loads its3D island; homepage3D is untouched.

Metadata reuses existing layout sections; encodedJSON-LD graph contains AboutPage/Store/BreadcrumbList with visible address/hours and no aggregateRating/review markup. Existing URLs, navbar, skeleton routing, catalog/media storage and order work retained. [Verification](../verification/about-experience/README.md).

ABOUT-01/store-hours/scoped security patches were released through approved PR34–37 and verified live onfb7ed28; [bounded release proof](../verification/about-release/README.md). Persistent env/storage/API identity retained; no migrations or order changes.

## UI-21ST-01 — shared public FAQ and static SVGs (released)

`resources/views/components/faq.blade.php` is the single About/Journal/preview FAQ renderer. Native exclusive `details name` provides disclosure/keyboard/no-JS fallback; shared`faq.css` in appCSS supplies chat-bubble styles. `x-icon` renders a fixed switch of ten trusted21stLucideSVGs, escaped attributes and decorative accessibility; labels remain on containing controls. About/Journal/editor/photo UI use it; stored HTML is not rewritten. Trusted inline Journal article/video components now use Blade partials to render the same icons after sanitization.

About reuses existing responsive images, native dialog/Reel code and page-only JS. Fluid grid supports explicit per-item expansion at larger widths, retaining all nine photos; phone links still open the full photo with one tap. Every gallery/timeline/hero/visit photo uses contain/native ratio. Alternating timeline preserves current story and adds Owner-confirmed2024/February2026 dates. No React/new dependency or persistence layer. [Source and bounded verification](../verification/faq-icons/README.md).

Owner-approved PR39 deployed3063d63, verified live390touch/1440 with persistent DB/media/env retained; [release proof](../verification/faq-icons/RELEASE.md). Physical-device and other program acceptance remain separate.

## UI-21ST-02 — shared FAQ motion correction (released)

`x-faq` wraps answers in a flow-root/overflow-contained panel; common `ui/faq.js` progressively enhances native details with400ms height/opacity matching the actual21st source. Enhanced group exclusivity allows outgoing close motion; unenhanced markup retains native name. Rapid retargeting preserves visible progress and settles to natural height, with inert/aria state, reduced-motion/resize/pagehide handling. Shared public/admin app bundle covers About, Journal and preview. About copy is direct and uses “outside Palu”/“Mengenal parfum saat merantau”; timeline dates/media/SEO boundaries unchanged. [Verification](../verification/faq-motion/README.md). No data layer or new dependency.

Owner-approved PR41 deployed8e1455b and actual motion/copy verified live390touch/1440; [release proof](../verification/faq-motion/RELEASE.md). Persistent data/media/env retained; physical Safari and other program acceptance remain separate.

## ABOUT-04 — source-faithful split hero

About remains server-rendered Blade/config/page-only CSS/JS. Current hero ports retrieved ravikatiyar162/hero-section-2 demo5260: split left content/right photo with source logo/title/divider/subtitle/CTA/contact hierarchy. about-hero.js uses native Web Animations for exact nested500ms/20px reveals,150ms stagger/200ms delay and1200ms circOut diagonal clip; no Framer/React/package migration. Static layout stays visible without JS, settles on reduced-motion/pagehide, and stacks on phones. Source contact SVGs extend the existing trusted x-icon switch. Single previously supplied storefront photo uses responsive derivatives and contain; deliberate diagonal clip is retained. [Sources/verification](../verification/about-split-hero/README.md).

Other ABOUT-02 ports remain: about-navigation.js shared rAF/progress/scroll-spy/native fragment/history; fluid/gallery category-aware native-photo navigation; portrait opt-in native Reel dialog with immediate cleanup; sharedFAQ400ms. No dependency/data/persistence/media/URL/order change. Prior [Hero10 evidence](../verification/about-hero10/README.md) and [cinematic release](../verification/about-cinematic/RELEASE.md) are superseded rendering history; physicalSafari/external playback remain unconfirmed.
## Store virtual tour (TOUR-01)

`<x-virtual-tour>` (Blade component, data from `App\Support\StoreVirtualTour` / `config/store_virtual_tour.php`) renders a cover with "Masuk", the tour data as an escaped JSON block and a native `<dialog>`. It is placed on `/store/location` (after the intro) and the homepage (`home/sections/virtual-tour`, above Qammaris Journal); there is no separate tour URL, the footer links `/store/location#virtual-tour`. Page-only Vite `virtual-tour.css` and a 2 KB `virtual-tour.js`; the viewer (`virtual-tour/viewer.js`, existing `three` dependency) and the panoramas in `public/images/virtual-tour/` load only after "Masuk". Panoramas must stay WebP: the Hostinger CDN shrinks JPEG/PNG to 1600 px (800 px on phones) and leaves WebP unchanged. The tour opens full screen at 0,5× (widest view) with 0,5×/1× buttons, floor arrows that walk between Pintu Masuk, Tengah and Depan Kasir, and area buttons; the phone back button and Escape close it, closing frees the WebGL context. No-JS/no-WebGL shows preview photos. No database, write path or admin editing. [ADR-054](decisions/ADR-054-store-virtual-tour.md), [verification](../verification/tour-01/README.md).

## Optional city analytics (ANALYTICS-02)

Public Blade includes a separate, production-only GA4 consent module on an explicit discovery-route allowlist. It loads Google's script only after an affirmative browser-local choice and emits one sanitized page view, with query/fragment and referrer paths removed. Cart, forms, private order/task routes and Admin do not include the module. Enhanced measurement and advertising are disabled; Cloudflare/GSC remain independent. Configuration uses `analytics.ga4_measurement_id`, empty by default; no database schema or new dependency. [Operational setup and disable procedure](../runbooks/ANALYTICS.md).
