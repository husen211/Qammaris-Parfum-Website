// ORD-13: pure helpers of the checkout courier picker (tested in tests/js/checkout-shipping.test.mjs).

export const formatRupiah = (value) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);

/** Straight-line distance in km between two [lat, lng] points. */
export function distanceKm([lat1, lng1], [lat2, lng2]) {
    const rad = Math.PI / 180;
    const a = Math.sin(((lat2 - lat1) * rad) / 2) ** 2
        + Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.sin(((lng2 - lng1) * rad) / 2) ** 2;

    return 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

export function pinSummary(km) {
    return `Titik antar dipilih · ±${km.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} km dari toko`;
}

/** The option a customer most likely wants first: the lowest charged ongkir. */
export function cheapest(options) {
    return options.reduce((best, option) => (!best || option.charged < best.charged ? option : best), null);
}

/** MEMBER-01: a member's free ongkir shows its name ("Benefit Gold") in place of the store's discount. */
export function discountText(option) {
    if (option.benefit) return option.benefit;

    return option.discount > 0 ? `Potongan ongkir ${option.percent}% dari Qammaris` : '';
}

export function chargedText(option) {
    return option.benefit && option.charged === 0 ? 'Gratis' : formatRupiah(option.charged);
}

/**
 * MEMBER-01: an instant price request. With member benefits on it also carries the number typed so far (8 digits or
 * more) and the chosen kelurahan, which decide a member's free ongkir on the server.
 */
export function instantRequest(pin, { memberBenefits = false, phone = '', kode = null } = {}) {
    const body = { mode: 'instant', latitude: pin[0], longitude: pin[1] };
    if (!memberBenefits) return body;
    const typed = completePhone(phone);
    if (typed) body.phone = typed;
    if (kode) body.area_kode = kode;

    return body;
}

/** The typed number once it is long enough to ask a member benefit for (the server's limits), or ''. */
export function completePhone(phone) {
    const typed = String(phone ?? '').trim();

    return typed.replace(/\D/g, '').length >= 8 && typed.length <= 25 ? typed : '';
}

/**
 * MEMBER-03: the number member benefits are asked for. With "Kirim ke orang lain" ticked that is the customer's own, which
 * may still be empty; the order link has no such tick.
 */
export function buyerNumber(form) {
    const own = form.querySelector('[data-other-buyer]')?.checked;

    return form.querySelector(own ? '#buyer_phone' : '#customer_phone')?.value ?? '';
}

/** Runs the listener when that number may have changed. */
export function onBuyerNumber(form, listener) {
    form.querySelectorAll('#customer_phone, #buyer_phone, [data-other-buyer]').forEach((field) => field.addEventListener('change', listener));
}

/**
 * MEMBER-03: the recipient typed so far on the order link. The server decides from both whose order it is, and with that
 * whether a member's free ongkir still counts.
 */
export function typedRecipient(form) {
    return Object.fromEntries(['customer_name', 'customer_phone'].map((id) => [id, (form.querySelector(`#${id}`)?.value ?? '').trim()]));
}

/** Runs the listener when that recipient may have changed. */
export function onTypedRecipient(form, listener) {
    form.querySelectorAll('#customer_name, #customer_phone').forEach((field) => field.addEventListener('change', listener));
}

/** The courier the customer picked last, at its new price; null when they picked something else or it is not offered any more. */
export function keptCourier(picked, options) {
    return options.find((option) => option.kind === picked?.kind && option.provider === picked?.provider) ?? null;
}

/** MEMBER-01: what a member's free ongkir was priced for; a change means the instant couriers are priced again. */
export function memberState(phone, kode) {
    return `${String(phone ?? '').replace(/\D/g, '')}|${kode ?? ''}`;
}

/** What to tell the customer when no courier price came back; every case still lets them order. */
export function reasonText(reason, mode) {
    switch (reason) {
        case 'no_courier':
            return mode === 'instant'
                ? 'Kurir instan belum menjangkau titik ini. Geser titiknya, pilih J&T, atau lanjutkan dengan ongkir dikonfirmasi admin.'
                : 'J&T belum menjangkau tujuan ini. Coba tujuan lain, atau lanjutkan dengan ongkir dikonfirmasi admin.';
        case 'outside_area':
            return 'Titik ini di luar area kurir instan (Palu dan sekitarnya). Pilih J&T, atau lanjutkan dengan ongkir dikonfirmasi admin.';
        case 'store_pin':
            return 'Titik antar jatuh di lokasi toko. Geser peta ke lokasi tujuan, lalu hitung ongkir lagi.';
        case 'cart':
            return 'Isi keranjang berubah. Muat ulang halaman ini untuk melihat ringkasan terbaru.';
        case 'busy':
            return 'Terlalu sering menghitung ongkir. Tunggu sebentar, lalu coba lagi.';
        case 'session':
            return 'Sesi checkout habis. Muat ulang halaman ini, lalu pilih kurir lagi.';
        default:
            return 'Ongkir otomatis sedang tidak bisa dihitung. Pesanan tetap bisa dikirim; admin mengonfirmasi ongkir di WhatsApp.';
    }
}

/**
 * First step after "Tentukan titik antar": our own pop-up only when the browser would still ask. Already allowed
 * goes straight to the located map; blocked or unsupported opens the map without asking again.
 */
export function locationStep(permission) {
    return { granted: 'locate', prompt: 'ask', denied: 'map-blocked' }[permission] ?? 'map';
}

/**
 * What the map tells the customer after each location outcome; the map stays usable in every case. ORD-30: customers
 * no longer paste links; with the Google map they can search an address above (`search`).
 */
export function locationText(outcome, { search = false } = {}) {
    const instead = search ? 'Cari alamat di atas, atau geser peta ke titik antar.' : 'Geser peta ke titik antar.';

    return {
        found: 'Lokasi Anda ditemukan. Geser peta bila pin belum tepat di titik antar.',
        denied: `Izin lokasi untuk situs ini sedang ditolak browser. ${instead} Untuk mengizinkan lagi: ketuk ikon di samping alamat situs, lalu izinkan Lokasi.`,
        unavailable: `Lokasi HP belum terbaca. Pastikan lokasi/GPS HP menyala. ${instead}`,
        unsupported: `Browser ini tidak bisa membaca lokasi. ${instead}`,
    }[outcome] ?? (search ? 'Cari alamat, atau geser peta sampai pin tepat di titik antar.' : 'Geser peta sampai pin tepat di titik antar.');
}

/** ORD-30: "±3,2 km dari toko" under the dialog's map, for the map's centre. */
export function distanceText(origin, center) {
    return Array.isArray(origin) && Array.isArray(center)
        ? `±${distanceKm(origin, center).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} km dari toko` : '';
}

/**
 * ORD-16: destinations GoSend/GrabExpress reach from the store (Palu and the neighbouring regencies). ORD-30: the
 * label names the province too (kelurahan rows and Biteship rows alike), so a namesake elsewhere does not count.
 */
export function instantArea(label) {
    return /\b(palu|sigi|donggala)\b/i.test(label ?? '') && /sulawesi tengah/i.test(label ?? '');
}

/** Whether a point lies in the instant couriers' service area (config `orders.shipping_quotes.service_area`), edges included. */
export function inServiceArea(point, area) {
    return Boolean(point && area)
        && point[0] >= area.south && point[0] <= area.north && point[1] >= area.west && point[1] <= area.east;
}

/**
 * ORD-30 (Owner 2026-12-07): whether a chosen destination shows the Pin alamat card: when the server says it needs
 * a pin (`pinRequired`, config `pin_required_areas`), or when instant couriers are offered there. The two are
 * separate checks, so taking an area off the required list never hides GoSend and GrabExpress.
 */
export function pinCardFor(area) {
    if (!area) return false;

    return Boolean(area.pinRequired) || instantOffered(area);
}

/** ORD-30 review: GoSend and GrabExpress are asked for a destination around Palu, Sigi and Donggala. */
export function instantOffered(area) {
    return Boolean(area) && instantArea(area.label);
}

/**
 * ORD-30: a delivery the server marked as needing a pin cannot be sent without one (kelurahan rows and Biteship
 * rows alike); Ambil di toko never needs one.
 */
export function pinMissing(receive, area, pin) {
    return receive === 'delivery' && Boolean(area?.pinRequired) && !pin;
}

/**
 * ORD-30: the kecamatan of a chosen destination. A kelurahan row ("Lere, Palu Barat, Palu, …", with `kode`) names it
 * second; a Biteship row ("Palu Barat, Palu, Sulawesi Tengah. 94221") first.
 */
export function areaKecamatan(area) {
    if (!area) return '';
    if (area.kecamatan) return String(area.kecamatan);
    const parts = String(area.label ?? '').split(',').map((part) => part.trim());

    return (area.kode ? parts[1] : parts[0]) ?? '';
}

/** ORD-30: the destination search answered kelurahan rows (with `kode`) or Biteship rows (with `id`); 20 or 10 at most. */
export function areaListFull(found) {
    return found.length >= (found[0]?.kode ? 20 : 10);
}

/** ORD-30: place search waits for three typed characters. */
export const PLACE_MIN_CHARS = 3;

/** ORD-30: what the map's place search does with the typed text: nothing yet (`idle`) or ask Google (`search`). */
export function placeSearchState(text) {
    return String(text ?? '').trim().length >= PLACE_MIN_CHARS ? 'search' : 'idle';
}

/** ORD-30: the words of the map's place search. */
export const placeTexts = {
    locate: 'Gunakan lokasi saya sekarang',
    loading: 'Mencari alamat…',
    // Owner 2026-12-07: error and empty states are one short sentence.
    none: 'Alamat belum ketemu, coba nama jalan terdekat.',
    failed: 'Pencarian alamat gagal, geser peta ke titik antar.',
    moving: 'Mencari titiknya…',
    moved: 'Peta pindah ke alamat itu, geser bila belum tepat.',
    lost: 'Titik alamat itu gagal dibuka, coba pilihan lain.',
};

/**
 * ORD-30: Google Places (New) autocomplete suggestions as rows: a bold main text and a secondary line. Rows without
 * a place prediction or text are left out; at most `limit`.
 */
export function suggestionRows(suggestions, limit = 5) {
    return (suggestions ?? []).map((suggestion) => {
        const prediction = suggestion?.placePrediction;
        const main = String(prediction?.mainText?.text ?? prediction?.text?.text ?? '').trim();
        const secondary = String(prediction?.secondaryText?.text ?? '').trim();

        return main ? { main, secondary: secondary === main ? '' : secondary, prediction } : null;
    }).filter(Boolean).slice(0, limit);
}

/**
 * ORD-30: the admin's "Titik antar" field holds either something to read as a point (`paste`: coordinates, a link,
 * a Sharelok) or words to look up as a place (`search`, three characters or more); `empty` or `short` otherwise.
 */
export function pinTextIntent(text) {
    const value = String(text ?? '').trim();
    if (value === '') return 'empty';
    if (pointFromText(value) || isShortMapsLink(value) || /^(https?:\/\/|www\.)/i.test(value) || /^-?\d{1,3}\.\d+\s*,/.test(value)) return 'paste';

    return value.length >= PLACE_MIN_CHARS ? 'search' : 'short';
}

/**
 * ORD-16: the order's delivery type follows the chosen option; "manual" follows the destination. ORD-30 review: a
 * pin outside the instant service box (`pinOutside`) makes "manual" Kirim ke luar kota (only J&T reaches it there).
 */
export function deliveryFor(receive, kind, areaLabel, pinOutside = false) {
    if (receive === 'pickup') return 'pickup';
    if (receive !== 'delivery') return '';

    return { instant: 'local_delivery', jnt: 'intercity', manual: instantArea(areaLabel) && !pinOutside ? 'local_delivery' : 'intercity' }[kind] ?? '';
}

/** ORD-16: the Palu kecamatan whose name starts the area label, to open the map there. */
export function kecamatanCenter(label, kecamatan) {
    const name = Object.keys(kecamatan ?? {}).find((entry) => (label ?? '').toLowerCase().startsWith(entry.toLowerCase()));

    return name ? kecamatan[name] : null;
}

/** ORD-17: a Biteship area label in two lines: "Palu Timur" over "Palu, Sulawesi Tengah · 94111". */
export function areaParts(label) {
    const text = String(label ?? '').trim();
    const [first, ...rest] = text.split(',').map((part) => part.trim()).filter(Boolean);
    const tail = rest.join(', ');
    const postcode = tail.match(/\.\s*(\d{5})$/);

    return { title: first ?? '', detail: postcode ? `${tail.slice(0, postcode.index).trim()} · ${postcode[1]}` : tail };
}

/** ORD-17: the pin's kecamatan differs from the chosen one (both known, compared without case). */
export function pinMismatch(areaLabel, pinKecamatan) {
    const chosen = areaParts(areaLabel).title.toLowerCase();

    return Boolean(chosen && pinKecamatan) && chosen !== String(pinKecamatan).trim().toLowerCase();
}

/** ORD-17: the search result that is exactly this kecamatan in Palu (for the quick picks and the mismatch fix). */
export function exactArea(areas, name, city = 'palu') {
    const wanted = String(name ?? '').trim().toLowerCase();

    return (areas ?? []).find((area) => {
        const parts = String(area.label ?? '').toLowerCase().split(',').map((part) => part.trim());

        return parts[0] === wanted && parts.slice(1).some((part) => part.startsWith(city));
    }) ?? null;
}

/** ORD-17: the Palu kecamatan whose centre is closest to the pin (a second, independent signal). */
export function nearestKecamatan(point, kecamatan) {
    if (!point) return null;
    let best = null;
    let bestKm = Infinity;
    Object.entries(kecamatan ?? {}).forEach(([name, centre]) => {
        const km = distanceKm(point, centre);
        if (km < bestKm) {
            best = name;
            bestKm = km;
        }
    });

    return best;
}

/**
 * ORD-17: warn only when OpenStreetMap and the nearest kecamatan centre agree that the pin lies in another kecamatan
 * than the chosen one. OpenStreetMap alone is wrong in places (Balaroa reads as Ulujadi, Biteship says Palu Barat).
 */
export function pinWarning(areaLabel, pin, osmKecamatan, kecamatan) {
    if (!pinMismatch(areaLabel, osmKecamatan)) return false;

    return (nearestKecamatan(pin, kecamatan) ?? '').toLowerCase() === String(osmKecamatan).trim().toLowerCase();
}

/**
 * ORD-24: a point from what staff paste: plain coordinates ("-0.8951, 119.8561") or a Google Maps link that carries
 * them. A Sharelok short link has none; the server reads it when the form is saved (App\Support\MapsLink).
 */
export function pointFromText(text) {
    let value = String(text ?? '').replace(/\+/g, ' ').trim();
    try { value = decodeURIComponent(value); } catch { /* a stray % stays as typed */ }
    const number = /(-?\d{1,3}\.\d{1,10})/.source;
    const comma = /\s*,\s*/.source;
    const read = (match) => (match && Math.abs(Number(match[1])) <= 90 && Math.abs(Number(match[2])) <= 180 ? [Number(match[1]), Number(match[2])] : null);
    const plain = read(value.match(new RegExp('^' + number + comma + number + '$')));
    if (plain) return plain;
    let host = '';
    try { host = new URL(value).hostname.toLowerCase(); } catch { return null; }
    if (!value.startsWith('https://') || !/(^|\.)(google\.[a-z.]{2,8}|goo\.gl)$/.test(host)) return null;
    const patterns = [
        '!3d' + number + '!4d' + number,
        /[?&](?:q|query|ll|destination|center)=(?:loc:)?/.source + number + comma + number,
        /\/(?:search|place|dir\/[^/]*)\//.source + number + comma + number,
        '@' + number + ',' + number,
    ];
    for (const pattern of patterns) {
        const point = read(value.match(new RegExp(pattern)));
        if (point) return point;
    }

    return null;
}

/** Card #209: the point lies on the store (inside the configured radius, metres): the map's opening view, never an address. */
export function atStore(point, origin, radiusMetres) {
    return Array.isArray(point) && Array.isArray(origin) && radiusMetres > 0 && distanceKm(point, origin) * 1000 <= radiusMetres;
}

/**
 * Card #209: "Pakai titik ini" for the map's centre. While the centre is on the store the button is unavailable and
 * says why; `guard` is { origin, storeRadius, storeHint } from the page's map config.
 */
export function usePinState(center, guard) {
    const blocked = atStore(center, guard?.origin, guard?.storeRadius ?? 0);

    return { blocked, hint: blocked ? (guard.storeHint ?? '') : '' };
}

/**
 * Card #209: keeps the dialog's button in step with the map. The button stays focusable (aria-disabled, not
 * disabled), so keyboard focus never jumps and a screen reader hears "tidak tersedia" with the hint as its
 * description. `allows()` is asked on click: it refuses a centre on the store with the page's message.
 */
export function storePinGuard({ button, hint, message }, guard) {
    let map = null;
    let reading = false;
    const update = () => {
        // While a pasted link is still being read the map shows the old pin: it cannot be picked either.
        const state = reading ? { blocked: true, hint: pasteTexts.wait } : usePinState(map?.center(), guard);
        if (state.blocked) button.setAttribute('aria-disabled', 'true');
        else button.removeAttribute('aria-disabled');
        if (hint && hint.textContent !== state.hint) hint.textContent = state.hint;

        return state;
    };

    return {
        watch: (next) => {
            map = next;
            map.onMove?.(update);
            update();
        },
        update,
        reading: (on) => {
            reading = Boolean(on);
            update();
        },
        allows: () => {
            if (!update().blocked) return true;
            // While a link is read the reason already stands above the button; saying it twice helps nobody.
            if (!reading) message.textContent = guard.storeMessage ?? guard.storeHint ?? '';

            return false;
        },
    };
}

/** Within this distance of the store (km) a pin is described by its nearest Palu kecamatan (DeliveryPin::NEAR_STORE_KM). */
export const NEAR_STORE_KM = 30;

/** Card #209: what was read from a paste or a map pick, for staff to compare with the written address. */
export function pinReadText(point, origin, kecamatan) {
    const distance = distanceKm(origin, point);
    const km = distance.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    // ORD-30: a luar kota pin may be far away; the Palu kecamatan are named only near the store.
    const area = distance <= NEAR_STORE_KM ? nearestKecamatan(point, kecamatan) : null;

    return `±${km} km dari toko` + (area ? ` · sekitar ${area}` : '');
}

/** Card #209: a Sharelok short link carries no coordinates; the server opens it once to read the point. */
export function isShortMapsLink(text) {
    return /^https:\/\/(maps\.app\.goo\.gl|goo\.gl\/maps)\/[A-Za-z0-9_-]{4,64}(\?\S*)?$/.test(String(text ?? '').trim());
}

/**
 * Card #209: the state of the admin's "Titik antar" field for what is typed or pasted, before anything is saved.
 * kind: empty | short-link | unreadable | outside | store | ok (with the point).
 */
export function pinFieldState(text, config) {
    const value = String(text ?? '').trim();
    if (value === '') return { kind: 'empty' };
    const point = pointFromText(value);
    if (!point) return { kind: isShortMapsLink(value) ? 'short-link' : 'unreadable' };
    const area = config.serviceArea;
    if (area && (point[0] < area.south || point[0] > area.north || point[1] < area.west || point[1] > area.east)) return { kind: 'outside' };
    if (atStore(point, config.origin, config.storeRadius ?? 0)) return { kind: 'store', point };

    return { kind: 'ok', point };
}

/** Card #209: what the pin map's paste field says. The store refusal comes from the page (staff or customer wording). */
export const pasteTexts = {
    loading: 'Membaca link…',
    empty: 'Tempel link Google Maps atau koordinat dulu.',
    wait: 'Titik dari link masih dicari. Tunggu sampai peta pindah.',
    ok: 'Peta pindah ke titik yang ditempel. Periksa pin, geser sedikit bila belum tepat.',
    unreadable: 'Link ini belum bisa dibaca. Buka link-nya di Google Maps lalu salin koordinatnya ke sini, atau geser peta ke titik antar.',
    notPoint: 'Belum terbaca sebagai titik. Tempel link Google Maps atau koordinat seperti -0.8951, 119.8561, atau geser peta.',
    outside: 'Titik antar harus di Palu dan sekitarnya.',
    failed: 'Link belum bisa dibaca sekarang. Coba tempel lagi sebentar lagi, atau geser peta ke titik antar.',
};

/** A little above the server, which gives a Sharelok ten seconds in all (`MapsLink::READ_SECONDS`). */
export const LINK_READ_TIMEOUT = 12000;

/**
 * Card #209 (Owner 2026-12-06): one Sharelok read at a time. `read(text)` answers { kind: 'point', point },
 * { kind: 'unreadable' } or { kind: 'failed' } (network error, refusal, or no answer within `timeout`), and null when
 * a newer read or `cancel()` came first, so a late answer never moves anything. `onBusy(true|false)` brackets the
 * wait and always ends: it is what covers the map and holds "Pakai titik ini".
 */
export function latestRead(readLink, { timeout = LINK_READ_TIMEOUT, onBusy = () => {} } = {}) {
    let current = null;
    const finish = (job) => {
        if (current !== job) return false;
        clearTimeout(job.timer);
        current = null;
        onBusy(false);

        return true;
    };
    const cancel = () => {
        const job = current;
        if (!job) return;
        finish(job);
        job.controller.abort();
    };

    return {
        busy: () => current !== null,
        cancel,
        read: async (text) => {
            cancel();
            const job = { controller: new AbortController(), timer: null };
            current = job;
            onBusy(true);
            const answer = await new Promise((resolve) => {
                job.timer = setTimeout(() => {
                    resolve({ kind: 'failed' });
                    job.controller.abort();
                }, timeout);
                Promise.resolve().then(() => readLink(text, job.controller.signal))
                    .then((point) => resolve(point ? { kind: 'point', point } : { kind: 'unreadable' }), () => resolve({ kind: 'failed' }));
            });

            return finish(job) ? answer : null;
        },
    };
}

/** Screen pixels between two points at a map zoom (Web Mercator, 256 px tiles: Leaflet and Google Maps alike). */
export function pixelsApart(a, b, zoom) {
    const world = 256 * 2 ** zoom;
    const project = ([lat, lng]) => {
        const sin = Math.min(Math.max(Math.sin(lat * Math.PI / 180), -0.9999), 0.9999);

        return [(lng + 180) / 360 * world, (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * world];
    };
    const [ax, ay] = project(a);
    const [bx, by] = project(b);

    return Math.hypot(ax - bx, ay - by);
}

const MAPS_URL = (point) => `https://www.google.com/maps?q=${Number(point[0]).toFixed(6)},${Number(point[1]).toFixed(6)}`;

export const MAP_MOVE_PIXELS = 1.5;

/**
 * Card #209 (Owner 2026-12-06): the admin's "Titik antar" card is one field with the map under it, and both are the
 * same point. A paste, typing, Enter or "Cari" moves the map; moving the map writes the point into the field as the
 * Google Maps link that is saved with the form. There is no "Pakai titik ini": what the map shows is what is saved.
 *
 * - The map resting on the store is no pin: the field is empty ("Belum ada titik antar"), and an emptied field puts
 *   the map back on the store.
 * - Only a real move of the map counts: a settle within MAP_MOVE_PIXELS of where the map was put (a resize, a zoom
 *   around the pin) leaves the field as it is, so a saved link is never rewritten by opening the page.
 * - A Sharelok is read by the server once, with the map covered (`show('loading')`); a late answer changes nothing.
 * - Card #213: the card remembers the point staff gave (the pin the page opened with, or the last paste, typing,
 *   Enter or "Cari" that was read; for a Sharelok the point the server answered). Moving the map does not change it.
 *   While the field holds what the map wrote and the map is off that point, the line says so, and "Cari" or Enter
 *   put the field and the map back on it without asking the server. Anything staff type is read as before and
 *   becomes the remembered point; an emptied field or text that is no usable point forgets it.
 *
 * - ORD-30 (`places`: the page can search Google places): words that are no link or coordinates are a place to look
 *   up, not an error: the line says to press "Cari" (`texts.searchHint`), "Cari"/Enter answer 'places' so the page
 *   shows suggestions, and `choose(point)` takes the picked place like a paste.
 * - Owner 2026-12-07: `choose(point, name)` keeps the place's name in the field instead of turning it into a link; the
 *   point is what `value()` answers (the page saves that), a drag moves the point under the same name, and typing
 *   replaces the name. A link or coordinates staff typed still show as typed.
 *
 * `show(state, text, point)` paints the card (state: empty | needed | loading | error | ok). `map` (attached once
 * it exists) is { center(), zoom(), setView(point, zoom), onSettle(callback) }.
 */
export function pinCard({ input }, config, texts, { show, readLink, needed = () => false, byCustomer = () => false, places = false, pause = 250, timeout = LINK_READ_TIMEOUT }) {
    let map = null;
    let timer = null;
    let silent = false;
    let state = 'empty';
    const first = pinFieldState(input.value, config);
    // `held` is the pin the field holds; `anchor` is where the map was last put or left.
    let held = first.kind === 'ok' ? first.point : null;
    let anchor = held ?? config.origin;
    // `given` is the point staff gave, the one "Cari" goes back to; `written` is what the map last wrote into the
    // field ('' on the store), null while the field holds staff's own text.
    let given = held ? { point: held, opened: true } : null;
    let written = null;
    // A place picked from the suggestions: the field shows `name`, and `link` is the point that is saved.
    let label = null;
    const reader = latestRead(readLink, { timeout });
    const paint = (next, text, point = null) => {
        state = next;
        show(next, text, point);
    };
    const place = (point, zoom) => {
        anchor = point;
        if (!map) return;
        silent = true;
        try { map.setView(point, zoom); } finally { silent = false; }
    };
    const mapWrote = () => written !== null && input.value.trim() === written;
    // The map was moved off the point staff gave: the line says so and names the way back.
    const away = () => (given && map && mapWrote() && pixelsApart(map.center(), given.point, map.zoom()) > MAP_MOVE_PIXELS
        ? (given.opened ? texts.movedOpened : given.picked ? (texts.movedPicked ?? texts.movedGiven) : texts.movedGiven) : '');
    const withWayBack = (text, joint = ' ') => (away() ? `${text}${joint}${away()}` : text);
    const none = () => paint(needed() ? 'needed' : 'empty', withWayBack(needed() ? texts.needed : byCustomer() ? texts.emptyCustomer : texts.empty));
    const settle = (found, { fromLink = false, fromMap = false, picked = false } = {}) => {
        held = found.kind === 'ok' ? found.point : null;
        // What staff gave replaces the remembered point; what the map wrote does not.
        if (!fromMap) given = held ? { point: held, opened: false, picked } : null;
        switch (found.kind) {
            case 'ok':
                paint('ok', withWayBack(texts.ok + pinReadText(found.point, config.origin, config.kecamatan), '. '), found.point);
                if (!fromMap) place(found.point, Math.max(map?.zoom() ?? 0, 17));
                break;
            case 'store': paint('error', texts.store); break;
            case 'outside': paint('error', withWayBack(texts.outside)); break;
            case 'unreadable': paint('error', fromLink ? texts.unreadable : texts.notPoint); break;
            default:
                none();
                if (!fromMap) place(config.origin, 14);
        }
    };
    // "Cari" or Enter on a field the map wrote: back to the point staff gave, which stays the remembered one.
    const goBack = () => {
        stop();
        held = given.point;
        if (label) {
            label.link = MAPS_URL(held);
            written = label.name;
        } else {
            written = null;
            input.value = MAPS_URL(held);
        }
        paint('ok', texts.ok + pinReadText(held, config.origin, config.kecamatan), held);
        place(held, Math.max(map?.zoom() ?? 0, 17));
    };
    const readShort = async (value) => {
        const answer = await reader.read(value);
        if (!answer || input.value.trim() !== value) return;
        if (answer.kind !== 'point') {
            held = null;
            given = null;
            paint('error', answer.kind === 'failed' ? texts.failed : texts.unreadable);

            return;
        }
        // Kept as coordinates, so saving does not depend on reading the link a second time.
        input.value = MAPS_URL(answer.point);
        settle(pinFieldState(input.value, config), { fromLink: true });
    };
    const stop = () => {
        clearTimeout(timer);
        timer = null;
        reader.cancel();
    };
    const evaluate = (wait) => {
        stop();
        // The field still shows the picked place (another way of receiving was chosen): its point is read again.
        if (label && input.value.trim() === label.name) return settle(pinFieldState(label.link, config), { fromMap: true });
        label = null;
        written = null;
        const value = input.value.trim();
        const found = pinFieldState(value, config);
        if (found.kind === 'unreadable' && places && pinTextIntent(value) === 'search') {
            held = null;
            given = null;

            return paint('empty', texts.searchHint ?? '');
        }
        if (found.kind !== 'short-link') return settle(found, { fromLink: /^https:\/\//.test(value) });
        held = null;
        given = null;
        paint('loading', texts.loading);
        if (!wait) return readShort(value);
        timer = setTimeout(() => {
            timer = null;
            readShort(value);
        }, wait);
    };
    // The map came to rest. A move away from where it was put is the staff's own: that centre is the pin now.
    const moved = () => {
        if (silent || !map || state === 'loading') return;
        const center = map.center();
        if (pixelsApart(center, anchor, map.zoom()) <= MAP_MOVE_PIXELS) return;
        anchor = center;
        const found = pinFieldState(`${center[0].toFixed(6)}, ${center[1].toFixed(6)}`, config);
        // On the store again: no pin, the field is empty rather than a point nobody may save.
        if (found.kind === 'store') {
            label = null;
            input.value = '';
            written = '';

            return settle({ kind: 'empty' }, { fromMap: true });
        }
        if (label) {
            label.link = MAPS_URL(center);
            written = label.name;
        } else {
            input.value = MAPS_URL(center);
            written = input.value;
        }
        settle(found, { fromMap: true });
    };

    return {
        /** Where a map made now should open. */
        start: () => ({ center: anchor, zoom: held ? 17 : 14 }),
        attach: (next) => {
            map = next;
            map.onSettle(moved);
            place(anchor, held ? 17 : 14);
        },
        /** After the card changed size: the map is put back exactly, so a resize never becomes a new pin. */
        recentre: () => { if (map && state !== 'loading') place(anchor, map.zoom()); },
        /** The field changed (typing or a paste). */
        refresh: () => { evaluate(pause); },
        /**
         * "Cari" or Enter: read the field now, or, when the field only holds what the map wrote, go back to the point
         * staff gave. Answers 'empty', 'busy' or 'read'.
         */
        search: () => {
            if (state === 'loading') return 'busy';
            if (given && mapWrote()) {
                goBack();

                return 'read';
            }
            if (input.value.trim() === '') {
                held = null;
                given = null;
                paint('error', pasteTexts.empty);

                return 'empty';
            }
            evaluate(0);

            return places && pinTextIntent(input.value) === 'search' ? 'places' : 'read';
        },
        /**
         * ORD-30: a place picked from the suggestions is taken like pasted coordinates. With its name (Owner
         * 2026-12-07) the field keeps showing the name and `value()` is the point.
         */
        choose: (point, name = '') => {
            const link = MAPS_URL(point);
            if (!name.trim()) {
                input.value = link;
                evaluate(0);

                return;
            }
            stop();
            label = { name: name.trim(), link };
            input.value = label.name;
            settle(pinFieldState(link, config), { picked: true });
            // Set after the line is painted: the map is only now on the point, so it is not "digeser".
            written = label.name;
        },
        /** What the form saves: the picked place's point, otherwise the field as it is. */
        value: () => (label ? label.link : input.value),
        /** "Cara menerima" changed: the same empty card says whether the pin is required. */
        markNeeded: () => { if (['empty', 'needed'].includes(state)) none(); },
        state: () => state,
        /** The page was rendered with this state (a server error keeps its own line). */
        adopt: (next) => { state = next; },
    };
}
