# ADR-069 — Staff Order completes and publishes products

Status: accepted within STAFF-CATALOG-01 (Owner 2026-12-15, project thread "Izinkan staf order kelola produk Website").

## Context

New products arrive from Qammaris App as Website drafts with name, brand and price. Description, notes, photos, gender, category and sometimes the size still have to be filled before a draft can be published, and until now only Super Admin (and the legacy admin role) could open the product editor (`catalog.manage`). The Owner often has no time, so drafts waited. He asked that Staff Order can fill in these fields and publish, with price following the POS/App link.

## Decision

- **New gate `products.edit`**: Super Admin and legacy admin always; Staff Order for any product that is not archived. It guards the product list, the editor (edit/update, which also publishes) and the photo actions (make primary, move, archive a photo). The editor's `ProductUpdateRequest::authorize()` and `AdminProductImageController` ask the gate with the product, so an archived product is refused before validation.
- **Everything else of the catalog stays `catalog.manage`**: manual product creation, archive and restore, App data/sync and the ORD-12 fill button, Shopee/CSV imports and maintenance, brands, categories and fragrance profiles.
- **Prices are pinned on the server for Staff Order.** `ProductUpdateRequest::prepareForValidation` points the offer at the product's own offer whatever id was posted, replaces the posted sale price with that offer's price (or `base_price` when there is no offer yet), the compare price with the stored one, and drops any SKU. For an App product the App's current valid price stands in (also for a draft made before the App had a price, the ORD-12 case), which is what `SyncSingleOffer` saves anyway. App-linked prices were already taken from the App snapshot by `SyncSingleOffer`; this adds the same protection to manual products. The editor shows both prices read-only to Staff Order. The snapshot stock of a manual product stays editable, like its availability.
- **A draft without a size or a price saves.** The editor always posts the read-only price next to the size; on a draft save (not publish, not a published product) where the size or the price is empty, both are dropped instead of failing `required_with`, so text and photos are kept, and the save message adds "Ukuran belum disimpan karena harga belum ada." when a typed size was not kept. Publishing still asks for both. This also fixes the same failure for the Owner on App drafts.
- The pin works on the first posted offer whatever its key (as `SaveProductEditor` does) and leaves extra offers in the request for `max:1` to refuse. The compare price is not validated for Staff Order; `editorData()` puts the stored value back, so an old fractional compare price does not block staff. An old fractional sale price does: staff see "Harga lama masih ada pecahan. Minta Owner merapikan harganya."
- **Re-checked under the lock**: `SaveProductEditor` and the three photo actions ask `products.edit` again after locking the product, so a product the Owner archives while a staff save is in flight is not changed or republished.
- **Audit**: unchanged `RecordProductAdminChange` rows (actor, fields, hashes). The editor now shows the last change ("Diedit <name>, <time>", admin edits only, not App syncs).

## Alternatives not taken

- **Owner review before a staff-published product goes live**: the Owner asked for staff to publish ("pokoknya bisa publish produk"); a review queue would bring back the wait.
- **Rejecting a staff request that carries a price** instead of ignoring it: the form always posts the read-only price, so a rejection would only add a failure path; pinning keeps the stored value authoritative.
- **Opening brands/categories to Staff Order**: App drafts create their brand automatically, and categories rarely change; not needed for the task.

## Consequences

- Staff Order sees **Produk** in the sidebar and in the phone bottom bar (five items), without Tambah manual, Diarsipkan, archive/restore buttons, sync tools or import links.
- A staff mistake on a published product is corrected by the Owner (archive stays with him); every save is in the product history.
- The legacy `admin` role keeps full catalog access as before.
