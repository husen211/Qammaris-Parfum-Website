# "Buat pesanan" in two steps, with "Minta data ke customer" and "Tempel balasan customer" (card #211, ORD-29)

Owner request 2026-12-06. Branch `titik-antar-aman`, PR [#210](https://github.com/husen211/Qammaris-Parfum-Website/pull/210). Not released. No migration, no data change; field names, `OnlineOrderStoreRequest`, the controller's `store()` and `CreateOnlineOrder` are unchanged.

## What changed

- **Two steps, one form, one POST.** Step 1 "Produk dan pelanggan" holds "1. Produk" and "2. Pelanggan" with "Selanjutnya"; step 2 "Data penerima" holds "Isi sekarang" / "Customer isi via link", the recipient fields, "Opsi lanjutan", "Buat pesanan" and "Kembali". A plain line says where staff are: "Langkah 1 dari 2 · Produk dan pelanggan", "Langkah 2 dari 2 · Data penerima", and step 2 starts with what step 1 holds ("2 produk (3 barang) · Pelanggan: Siti · 0812…").
- **Progressive enhancement.** The form's `data-step` is set only by `resources/js/ui/order-create-steps.js`; the panels are hidden by CSS from that attribute. Without JavaScript every section stays visible and the form posts as before ("Selanjutnya" and "Kembali" are not shown then).
- **"Selanjutnya" needs a product.** Without one it stays on step 1, says "Pilih minimal satu produk dulu, baru lanjut ke data penerima." next to the button and puts the cursor in the product search. A quantity the browser refuses (0, 100) is reported there too. The customer is optional.
- **Nothing typed is lost** going back and forth; a chosen saved customer still fills step 2 and switches it to "Isi sekarang".
- **After a refused save** the page opens on the step that holds the first error: step 1 for `items.*`, `customer_id`, `customer_address_id`, otherwise step 2, with `old()` values intact.
- **Accessibility:** focus moves to the step's heading (a focusable `h2`, so the step is announced), the hidden step is `display: none` (nothing in it can be focused), Enter in a step-1 field does not send the form, no animation is used.
- **"Minta data ke customer"** (step 2, under "Isi sekarang", above the fields): the ready WhatsApp message with one labelled line per item. It follows "cara menerima": Ambil di toko asks for name and number; Pengiriman Dalam Kota (and nothing chosen yet) for name, number, address and Sharelok with one line on how to send it; Luar Kota for name, number, address and kode pos. "Salin pesan" copies it and says "Pesan disalin."; when the browser refuses, the text is selected and the line says so. "Buka WhatsApp" appears once the number field (typed, or filled by a chosen customer) is a plausible number: the link is answered by `POST admin/orders/recipient-request`, built by `InquiryWhatsApp::textUrl()` with `PhoneNumber::normalize()`. The message lives in one PHP place, `App\Support\RecipientRequest`. Copying or opening WhatsApp records nothing on the order.
- **"Tempel balasan customer"** (next to it): staff paste the customer's reply and the fields are filled in the browser (`resources/js/ui/recipient-reply.js`); the box has no `name`, so the reply never travels with the form. It reads labelled lines ("Nama penerima:", "No HP :", "Alamat =", "Kode pos:", a label with its answer on the next line, numbered or bulleted lines, quote marks, WhatsApp stamps like `[10.15, 6/12/2026] Siti:`), any Google Maps link, Sharelok or coordinate pair anywhere, and one lone phone number when the number field is empty. The labels and the message's own sentences come from `RecipientRequest::reader()`, so message and reader cannot drift (`tests/fixtures/recipient-request-fields.json` is checked against it by a PHP test and read by the JS tests).
  - A location goes into "Titik antar" as a paste there does (a Sharelok is read by the server through the field's own request).
  - Empty fields are filled at once. A field that already holds something else is listed ("Nama penerima: "Budi" diganti "Siti"") and replaced only after "Ganti dengan balasan"; "Biarkan isi lama" keeps it.
  - Afterwards one line says what happened, for example "Terisi: nama, nomor HP, alamat. Belum ada: Sharelok.", and the cursor moves to the first field still missing for the chosen cara menerima.
  - Nothing read: "Balasan belum terbaca. Isi manual, atau minta customer mengisi format pesan." Two phone numbers or two different links: none is taken and the line says so.
  - Cara menerima is never changed by the reader. A location found while the order is not Dalam Kota is kept, with "Titik antar diisi, tetapi hanya dipakai untuk Pengiriman Dalam Kota."
  - The pasted text is untrusted: control and invisible direction characters are dropped, only the first 2,000 characters are read, values are cut to the fields' lengths, and they only ever become a field's `value` or a text node.

## UX rationale

The old page asked for everything at once and, on a phone, hid "Buat pesanan" below two screens of fields. The order has two separate questions (what is sold and to whom; where it goes), and staff usually know the first while they are still asking the customer for the second. Step 1 is therefore short and ends in one button; step 2 shows only what the chosen way of filling needs, with the two things staff do in WhatsApp at that moment (ask for the data, read the answer back) right above the fields they fill. The primary button is always the first in its row, the secondary ones are plain. No cards inside cards, no pills, no new colours: the helpers are two disclosure rows inside the existing card.

## Decisions

- **"Opsi lanjutan" stays in step 2.** It is optional, rarely opened, and belongs to the last look before "Buat pesanan"; putting it in step 1 would lengthen the step staff pass through fastest. A `source` error therefore opens step 2.
- **The step logic is its own module** with JS tests (one import line in `admin-pwa.js`, as `product-publish-check.js`), not inline script.
- **An address answer may run over the next lines** (up to three, until an empty line, the next label or a lone number). This is the one place the reader takes unlabelled lines: a cut-off address is worse for a delivery than one extra phrase staff can see and remove. Names, numbers and postcodes take their own line only, and nothing is taken from prose without a label.
- **The phone number is written as the customer wrote it**; the server stays the authority (`PhoneNumber`). The reader only recognises Indonesian mobile numbers (08…, 628…, +62 8…) to decide whether a line is "a number".
- **Requests after a paste:** the reply itself is never sent. What the filled fields do themselves still happens: "Titik antar" asks the server to read a Sharelok, and "Buka WhatsApp" asks for a new link when "Minta data ke customer" is open.
- **Phone "Back" button** is not wired to the steps (it leaves the page as before).

## Reuse on the order page (not done)

The helpers are one partial (`admin/orders/_recipient-tools.blade.php`) that finds the fields by name in the surrounding form, and "Data penerima" on the order page uses the same `_customer-fields` partial and "Titik antar" field. Including the partial there would be a small change (one `@include` and a look at the layout); it was left out as instructed.

## Checks

- `php artisan test` (sequential): 930 passed, 10 skipped, 3 failed. The three failures are the known local-only ones that pass in CI (`OrderApiWriteTest` J&T and `OrderOperationalUxTest` J&T, both needing the GD extension, and `ReleaseCheckTest` "everything ready"). New: `RecipientRequestTest` (6: message per cara menerima, WhatsApp link with and without a plausible number, the endpoint with its permission, throttle and "nothing recorded", the helpers in the create form, message and link after a refused save, the shared labels), `AdminOrderV2PagesTest` (two steps in the markup, the step that reopens after an error).
- `node --test tests/js/*.mjs`: 162 passed, 0 failed; `npm run build` built. New: `order-create-steps.test.mjs` (9), `recipient-reply.test.mjs` (19: filled template, empty template, odd spacing and case, numbered/bulleted/quoted/stamped lines, answer on the next line, address over several lines, locations anywhere, two locations, one and two phone numbers, no labels, very long text, control characters and HTML, fill plan, summary, the reader's steps including "Ganti" and "Biarkan", a location outside Dalam Kota, copy and its fallback).
- Real browser (headless Edge driven over DevTools against the running local server, one temporary staff account, synthetic data) at 390×844 and 1440×900:
  - two steps: 48 scripted checks passed (empty step 1, no product, Enter in the search and in a quantity, products chosen, customer chosen with a saved address, link mode, "Isi sekarang", Dalam Kota with the pin required, an error on each step with the values kept, busy on submit, one POST creating the order, no JavaScript, no horizontal overflow, layout shift on load 0);
  - the two helpers: 55 scripted checks passed (collapsed above the fields, touch targets ≥ 44 px, the message for each cara menerima, the link from the real endpoint for a typed number and gone for a short one, "Salin pesan" and its fallback, neither box in the form's data, a pasted reply filling everything with the Sharelok read by "Titik antar", reading again without a question, partly filled with the cursor in Alamat, the overwrite question with markup shown as text, "Biarkan" and "Ganti", nothing read, two numbers, a location with Luar Kota, Kembali / Selanjutnya keeping the reply, very long text, link mode hiding the helpers, no JavaScript). Console clean.
- Not checked: a screen reader itself (only focus, roles and live regions); the real WhatsApp app opening from "Buka WhatsApp" (the link's address and text were checked); a Sharelok that Google really resolves (the read request was answered by the test); a real paste from the system clipboard (simulated with a `paste` event; "Salin pesan" was checked against a stand-in clipboard, see below); a phone's on-screen keyboard and Back button; production.
- During the first two browser runs "Salin pesan" wrote the template message to this laptop's real clipboard (headless Edge shares it). Later runs use a stand-in clipboard inside the page.

## Screenshots

| Screen | Before | After |
| --- | --- | --- |
| Empty form | [390](before-kosong-390.png) · [1440](before-kosong-1440.png) | step 1: [390](after-langkah-1-kosong-390.png) · [1440](after-langkah-1-kosong-1440.png) |
| Filled, one page | [390](before-terisi-satu-halaman-390.png) · [1440](before-terisi-satu-halaman-1440.png) | step 1: [390](after-langkah-1-terisi-390.png) · [1440](after-langkah-1-terisi-1440.png); step 2: [390](after-langkah-2-isi-sekarang-penuh-390.png) · [1440](after-langkah-2-isi-sekarang-penuh-1440.png) |

After only:

- Step 1 without a product: [390](after-langkah-1-tanpa-produk-390.png) · [1440](after-langkah-1-tanpa-produk-1440.png)
- Step 2, "Customer isi via link": [390](after-langkah-2-via-link-390.png) · [1440](after-langkah-2-via-link-1440.png)
- Step 2, "Isi sekarang" with a chosen customer: [390](after-langkah-2-isi-sekarang-390.png) · [1440](after-langkah-2-isi-sekarang-1440.png)
- Step 2, Dalam Kota with the pin required: [390](after-langkah-2-titik-wajib-390.png) · [1440](after-langkah-2-titik-wajib-1440.png)
- Error on step 2: [390](after-galat-langkah-2-390.png) · [1440](after-galat-langkah-2-1440.png); error on step 1: [390](after-galat-langkah-1-390.png) · [1440](after-galat-langkah-1-1440.png)
- Busy on submit: [390](after-sedang-membuat-390.png) · [1440](after-sedang-membuat-1440.png)
- Without JavaScript: [390](after-tanpa-javascript-390.png) · [1440](after-tanpa-javascript-1440.png)
- Helpers collapsed: [390](after-bantuan-tertutup-390.png) · [1440](after-bantuan-tertutup-1440.png)
- "Minta data ke customer" with a number, copied: [390](after-minta-data-390.png) · [1440](after-minta-data-1440.png); copy refused, text selected: [390](after-minta-data-salin-manual-390.png) · [1440](after-minta-data-salin-manual-1440.png)
- "Tempel balasan customer": filled ([390](after-balasan-terisi-390.png) · [1440](after-balasan-terisi-1440.png)), partly filled ([390](after-balasan-sebagian-390.png) · [1440](after-balasan-sebagian-1440.png)), nothing read ([390](after-balasan-tidak-terbaca-390.png) · [1440](after-balasan-tidak-terbaca-1440.png)), overwrite question ([390](after-balasan-konfirmasi-ganti-390.png) · [1440](after-balasan-konfirmasi-ganti-1440.png))
