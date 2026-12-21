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

## Store stock on Maps: free local listings (CAT-GOOGLE-02)

State 2026-12-18: done in Merchant Center (account 5937255460, store Google account):

- Add-ons → Listingan lokal gratis → Indonesia.
- The Business Profile "Qammaris Perfumes" sits in the Business Manager group **Qammaris** (business.google.com/manager); Merchant Center was created under a second group "Qammaris Perfumes", so linking from Merchant Center said the profile belongs to another group. Fix used: in the group **Qammaris** → Aplikasi dan layanan → Tambahkan layanan → Google Merchant Center → account 5937255460. Merchant Center → Info bisnis → Toko then lists the store as verified (store sync can take up to 24 hours).
- Product page type: "Halaman produk tanpa ketersediaan di toko" (Google shows in-store price and availability itself). **2026-12-21:** with this type every product stayed "Terbatas: Inventaris belum diverifikasi" and Google wanted a store check of 100 products. The Owner chose the other type instead (CAT-GOOGLE-03): the product page now shows "Tersedia/Habis juga di toko Qammaris Palu" with a link to `/store/location`. After that release: Add-ons → Listingan lokal gratis → Indonesia → Tinjau status penyiapan → product page type → "Halaman produk dengan ketersediaan di toko" → give an example URL of an App-linked product that is in stock. Google approves by itself or reviews the URL (up to a week); the type cannot be changed again while a review is pending. `robots.txt` must keep product pages and `/store/location` open (Google reads them with Storebot).
- Store code (Business Profile Manager → Bisnis → Kode toko): `07106405677633959709`, shipped as the production default of `GOOGLE_MERCHANT_STORE_CODE` in `config/services.php` (other environments: unset = no local file).

Still to do after the release:

1. Open `https://qammarisparfum.id/feeds/google-local-inventory.txt`: header `store_code	id	availability`, one row per App-linked product of the product file (manual Website products stay out).
2. Settings → Data sources → add local inventory (supplemental, Indonesia) → file → scheduled fetch from that URL, daily.
3. Free local listings → Indonesia → "Tambahkan inventaris" turns done after the first fetch; Google may ask for an in-store inventory check (photos or a call).

### Step 2: changes within minutes through the Merchant API

Done 2026-12-18: Cloud project **Qammaris App** (`qammaris-app`, store Google account) → Merchant API enabled; service account `website-merchant@qammaris-app.iam.gserviceaccount.com` (no Cloud role); added in Merchant Center → Akses dan layanan as Admin (Owner's card).

The key is made on the server, so the private key never leaves it:

1. After the release the scheduler (`qammaris:google-local-push`, every minute) sees `services.google_merchant.client_email` (production default `website-merchant@qammaris-app.iam.gserviceaccount.com`) and no key file, and writes `storage/app/google-merchant/service-account.json` (mode 600, shared storage, not in Git, not public) plus `public-certificate.pem` beside it.
2. Open `https://qammarisparfum.id/feeds/google-merchant-certificate.pem` (public half only; 404 before step 1), copy it.
3. Cloud console → IAM → Service accounts → website-merchant → Keys → Add key → Upload existing key → paste → Upload.
4. Registration (`registerGcp`; "already registered" counts) is tried every ten minutes until Google accepts the key (failures before that are reported at most once a day), then sending starts. Merchant Center → Akses dan layanan → Qammaris (store account) → Kelola → tick **Developer API** (Google needs one human user with that role), then lower website-merchant to Standard.
5. Check: Merchant Center product → in-store availability, or the scheduler output "Google local inventory: N sent".

`php artisan qammaris:google-merchant-register --email=<store account>` does the registration by hand if ever needed.

Rotate: delete the key file and its certificate on the server (a new pair is made the next minute), upload the new certificate, delete the old key in the Cloud console. A key file missing while its certificate stays is reported, never replaced. If both the key and its certificate are lost (storage restored without `google-merchant/`), a new pair is made and must be uploaded again. Stop: delete the key in the Cloud console (pushes then fail and are reported hourly) or set `GOOGLE_MERCHANT_CLIENT_EMAIL=` and delete the file; the daily file fetch keeps working.

## Checks

- The file is tab-delimited, one line per product (description lines joined as sentences); only a value containing a double quote is quoted. Missing GTIN is expected (`identifier_exists` = no).
- Rows, testers and stale-file behavior are those of the Meta feed: when its build is refused, both files stay as they were.

## Rollback

Pause or delete the data source in Merchant Center. The route can stay; removing it needs a release.
