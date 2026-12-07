// Card #209 (Owner 2026-12-06): the admin's "Titik antar" card (Buat pesanan, Data penerima, Ubah pesanan). One field
// with "Cari" and the map right under it: a paste moves the map, moving the map fills the field, and the field is
// what is saved with the form. No dialog and no "Pakai titik ini" here; the customer's pages keep theirs (order-pin.js).
// Card #213: "Cari" and Enter read what staff typed; on a field the map wrote they bring the map back to the point
// staff gave (logic.js pinCard remembers it).
// ORD-30 (Owner 2026-12-07): with the Google map, words that are no link or coordinates are looked up as a place:
// "Cari"/Enter shows Google suggestions under the field and picking one moves the map like a paste, while the field
// keeps the place's name (Owner 2026-12-07).
import { pinCard, placeTexts, pointFromText } from './checkout-shipping/logic.js';
import { createPinMap } from './checkout-shipping/pin-map.js';
import { suggestionList } from './checkout-shipping/suggestion-list.js';
import { pinTextIntent } from './checkout-shipping/logic.js';

document.querySelectorAll('[data-pin-field][data-pin-texts]').forEach((field) => {
    const input = field.dataset.pinUrl ? document.getElementById(field.dataset.pinUrl) : null;
    const status = field.querySelector('[data-pin-status]');
    if (!input || !status) return;
    const config = JSON.parse(field.dataset.config);
    const texts = JSON.parse(field.dataset.pinTexts);
    const link = field.querySelector('[data-pin-maps]');
    const mark = field.querySelector('[data-pin-mark]');
    const search = field.querySelector('[data-pin-search]');
    const box = field.querySelector('[data-pin-card-map]');
    const cover = field.querySelector('[data-map-reading]');
    const controls = field.dataset.pinFulfillment ? [...(input.form ?? document).querySelectorAll(field.dataset.pinFulfillment)] : [];
    const choice = () => controls.find((control) => control.type !== 'radio' || control.checked)?.value ?? '';
    const local = () => choice() === 'local_delivery';
    // ORD-30 (Owner 2026-12-07): the map belongs to both deliveries; only Dalam Kota keeps the pin inside the service area.
    const delivery = () => local() || choice() === 'intercity';
    const needed = () => field.dataset.pinStrict === '1' && local();
    // Owner 2026-12-06: the customer books the courier, so the pin is optional for Dalam Kota and the card says why.
    const byCustomer = () => field.dataset.pinCustomerCourier === '1' && !needed() && local();
    // Owner 2026-12-07: a place picked from the suggestions stays in the field by its name, so what is saved (the
    // point, `card.value()`) goes in a hidden field that takes over the field's name. Without this script the field
    // itself is sent, as before.
    const saved = document.createElement('input');
    saved.type = 'hidden';
    saved.name = input.name;
    saved.value = input.value;
    saved.dataset.pinValue = '';
    input.removeAttribute('name');
    input.after(saved);
    let card = null;

    const show = (state, text, point) => {
        const loading = state === 'loading';
        saved.value = card ? card.value() : input.value;
        field.dataset.pinState = state;
        // While a Sharelok is read the card says only that: the map is covered, "Cari" waits, no old point or link.
        ['aria-busy'].forEach((name) => (loading ? field.setAttribute(name, 'true') : field.removeAttribute(name)));
        ['aria-disabled', 'aria-busy'].forEach((name) => (loading ? search?.setAttribute(name, 'true') : search?.removeAttribute(name)));
        if (cover) cover.hidden = !loading;
        if (status.textContent !== text) status.textContent = text;
        if (state === 'error') input.setAttribute('aria-invalid', 'true');
        else input.removeAttribute('aria-invalid');
        field.querySelectorAll('[data-pin-chosen]').forEach((element) => { element.hidden = !point; });
        if (point && link) link.href = `https://www.google.com/maps?q=${point[0].toFixed(6)},${point[1].toFixed(6)}`;
        // ui/order-fulfillment-choice.js compares the point with the chosen way of receiving.
        field.dispatchEvent(new CustomEvent('pin:shown'));
    };
    // A Sharelok short link carries no coordinates: the server opens it once (as it does on save) and answers the point.
    const readLink = async (value, signal) => {
        const response = await fetch(field.dataset.pinReadUrl, {
            method: 'POST', signal, credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': input.form?.querySelector('[name="_token"]')?.value ?? '' },
            body: JSON.stringify({ text: value }),
        });
        if (!response.ok) throw new Error('read');
        const answer = await response.json();

        return answer.readable ? answer.point : null;
    };
    // The map shows for a delivery; without it the empty card does not speak of moving a map.
    const mapShown = () => Boolean(box) && delivery();
    // The map under the field, once it is made (below).
    let map = null;
    const placesList = field.querySelector('[data-pin-places]');
    const cardConfig = { ...config, get serviceArea() { return local() ? config.serviceArea : null; } };
    card = pinCard({ input }, cardConfig, { ...texts, get empty() { return mapShown() ? texts.empty : texts.emptyPlain; } }, { show, readLink, needed, byCustomer, places: Boolean(placesList) });
    card.adopt(field.dataset.pinState);

    // ORD-30: Google place suggestions for typed words. Owner 2026-12-07: they open by themselves a short pause after
    // typing stops, as on Google Maps; "Cari" and Enter still ask at once. Links and coordinates are never looked up.
    let places = null;
    let typing = null;
    const list = placesList ? suggestionList({ input, list: placesList, idPrefix: `${input.id}-place`, onDismiss: () => {
        clearTimeout(typing);
        places?.end();
    } }) : null;
    let asked = 0;
    const TYPING_PAUSE = 300;
    const lookUp = async () => {
        const query = input.value.trim();
        const run = ++asked;
        list.show([], placeTexts.loading);
        try {
            places ??= await (await import('./checkout-shipping/places.js')).createPlaces(config.googleKey);
            const rows = await places.suggest(query, map?.center() ?? config.origin);
            if (run !== asked || input.value.trim() !== query) return;
            list.show(rows.map((row) => ({ ...row, pick: () => pickPlace(row) })), rows.length ? '' : placeTexts.none);
        } catch {
            if (run === asked) list.show([], placeTexts.failed);
        }
    };
    const pickPlace = async (row) => {
        const run = ++asked;
        list.close();
        status.textContent = placeTexts.moving;
        try {
            const point = await places.locate(row);
            if (run !== asked) return;
            if (!point) throw new Error('no-location');
            card.choose(point, row.main ?? '');
        } catch {
            if (run === asked) status.textContent = placeTexts.lost;
        }
    };
    if (list) {
        input.addEventListener('keydown', (event) => {
            if (!list.key(event)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
        });
        input.addEventListener('input', () => {
            asked += 1;
            clearTimeout(typing);
            list.close();
            if (input.value.trim() === '') places?.end();
            if (pinTextIntent(input.value) === 'search') typing = setTimeout(lookUp, TYPING_PAUSE);
        });
        // Owner 2026-12-07: leaving the field keeps the list (a press outside closes it and ends the Places session).
    }

    const markNeeded = () => {
        if (mark) mark.textContent = needed() ? texts.required : byCustomer() ? texts.optionalCustomer : texts.optional;
        if (needed()) input.setAttribute('aria-required', 'true');
        else input.removeAttribute('aria-required');
        if (box) box.hidden = !delivery();
        card.markNeeded();
    };
    // A point outside the service area is refused for Dalam Kota only, so it is read again when the choice changes.
    const choiceChanged = () => {
        markNeeded();
        const point = pointFromText(card.value());
        const area = config.serviceArea;
        if (point && area && (point[0] < area.south || point[0] > area.north || point[1] < area.west || point[1] > area.east)) card.refresh();
    };
    const find = () => {
        // An empty field takes the focus with the line that says what to paste; otherwise it stays on "Cari".
        const result = card.search();
        if (result === 'empty') input.focus();
        // ORD-30: words to look up: the suggestions open under the field, which takes the focus for the arrow keys.
        if (result === 'places' && list) {
            clearTimeout(typing);
            input.focus();
            lookUp();
        }
    };
    input.addEventListener('input', () => card.refresh());
    if (search) {
        search.addEventListener('click', find);
        // Enter is "Cari": it reads the field, or goes back to the given point, and never sends the form around it.
        input.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            find();
        });
    }
    // Saving while the link is still being read would save a point nobody has seen: wait for the line to say what it read.
    input.form?.addEventListener('submit', (event) => {
        if (card.state() !== 'loading' || field.getClientRects().length === 0) return;
        event.preventDefault();
        status.textContent = texts.wait;
        input.focus();
    });
    // A form reset ("Batal" on a saved address) restores the field but not the hidden point the script set: once the
    // reset is done the card reads the restored field, which puts the point, the map and the line back with it.
    input.form?.addEventListener('reset', () => setTimeout(() => {
        list?.close();
        card.refresh();
    }));
    controls.forEach((control) => control.addEventListener('change', choiceChanged));
    markNeeded();

    // The map is made when the card is first on screen (a delivery chosen, the step or the section opened) and put
    // right again whenever its box changes size, so a hidden step never leaves a grey or shifted map.
    if (!box) return;
    const element = box.querySelector('[data-map]');
    let making = false;
    const sized = async () => {
        if (element.clientWidth === 0 || element.clientHeight === 0) return;
        if (map) {
            map.refresh();
            card.recentre();

            return;
        }
        if (making) return;
        making = true;
        const { center, zoom } = card.start();
        const made = await createPinMap(element, { center, zoom, googleKey: config.googleKey, inline: true });
        box.querySelector('[data-map-loading]')?.remove();
        const hint = field.querySelector('[data-map-touch-hint]');
        if (hint) hint.hidden = !made.twoFingers;
        map = made;
        map.refresh();
        card.attach(map);
    };
    new ResizeObserver(sized).observe(element);
});
