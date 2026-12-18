# Google Merchant Center from the Website feed (CAT-GOOGLE-01)

Website products are listed free on Google (Shopping tab, Images, the store's Maps profile) from `https://qammarisparfum.id/feeds/google-merchant.txt`. It holds the same products as the WhatsApp catalog feed ([META_WHATSAPP_CATALOG](META_WHATSAPP_CATALOG.md)), written by the same `qammaris:catalog-feed` run. Nothing is edited in Merchant Center except account settings.

## One-time setup (Owner's Chrome, the store Google account that owns Search Console and the Business Profile)

1. After the release, open the feed once: a header row plus one row per product (until the first run after the deploy it answers 503).
2. merchants.google.com → create the account: business name Qammaris Perfumes, country Indonesia, website `https://qammarisparfum.id`; sell online and in store.
3. Business info → website → verify and claim with the HTML tag. The store account's code ships in `config/analytics.php` (`google_merchant_verification`, overridable by `GOOGLE_MERCHANT_SITE_VERIFICATION`) and is rendered on every public production page beside the Search Console code; keep it there (removing it unverifies the site).
4. Shipping: Indonesia, IDR. Palu: instant couriers (GoSend/Grab), same or next day; outside Palu: regular couriers. Costs as the checkout quotes them (Merchant Center needs an estimate; use carrier-calculated or a flat estimate the Owner approves).
5. Returns: 7 days, new item or refund, policy URL `https://qammarisparfum.id/store/retur`; free return (the store pays return and replacement shipping, Owner 2026-12-18).
6. Products → Add products → file → scheduled fetch from `https://qammarisparfum.id/feeds/google-merchant.txt`, daily, Indonesia / Indonesian, IDR. Leave quoted fields on (default).
7. Link the Business Profile (Qammaris Perfumes) to show products on Maps.
8. Wait for the review (usually a few days); check Products → Needs attention.

## Checks

- The file is tab-delimited, one line per product (description lines joined as sentences); only a value containing a double quote is quoted. Missing GTIN is expected (`identifier_exists` = no).
- Rows, testers and stale-file behavior are those of the Meta feed: when its build is refused, both files stay as they were.

## Rollback

Pause or delete the data source in Merchant Center. The route can stay; removing it needs a release.
