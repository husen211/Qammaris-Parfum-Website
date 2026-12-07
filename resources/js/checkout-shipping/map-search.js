// ORD-30 (Owner 2026-12-07): "Cari alamat atau nama tempat" at the top of the customer's pin map (checkout and order
// link). Focus opens the list with "Gunakan lokasi saya sekarang" first; from three characters Google place
// suggestions follow (300 ms after typing stops). Picking one moves the map there; the customer still checks the pin
// and presses "Pakai titik ini". Only with the Google map: the OpenStreetMap fallback keeps locate and drag.
// Every failure leaves the map as it is and usable.
import { placeSearchState, placeTexts } from './logic.js';
import { suggestionList } from './suggestion-list.js';

const PAUSE = 300;

const locateIcon = () => {
    const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    icon.setAttribute('viewBox', '0 0 24 24');
    icon.setAttribute('aria-hidden', 'true');
    icon.setAttribute('class', 'h-5 w-5 shrink-0 text-[#8A6A2E]');
    icon.innerHTML = '<g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/><circle cx="12" cy="12" r="7"/></g>';

    return icon;
};

/**
 * `moveTo(point)` moves the dialog's map; `locate()` runs the page's own "find my location" flow; `say(text)` writes
 * the dialog's message line; `center()` is where the map is now (the search is biased around it).
 * Returns { enable(googleKey), clear() }: enable once the Google map is up; clear when the dialog opens again.
 */
export function mapSearch(dialog, { moveTo, locate, say, center }) {
    const box = dialog.querySelector('[data-map-search]');
    const input = dialog.querySelector('[data-map-search-input]');
    const status = dialog.querySelector('[data-map-search-status]');
    if (!box || !input) return { enable: async () => false, clear: () => {} };
    let places = null;
    const list = suggestionList({ input, list: dialog.querySelector('[data-map-search-list]'), idPrefix: 'map-search-option', area: box, onDismiss: () => places?.end() });
    let timer = null;
    let run = 0;
    const announce = (text) => { if (status) status.textContent = text; };
    const locateRow = { main: placeTexts.locate, icon: locateIcon(), pick: () => { list.close(); locate(); } };
    const show = (rows, note = '') => {
        list.show([locateRow, ...rows], note);
        if (note) announce(note);
    };
    const pick = async (row) => {
        const asked = ++run;
        list.close();
        input.value = row.main;
        say(placeTexts.moving);
        try {
            const point = await places.locate(row);
            if (asked !== run) return;
            if (!point) throw new Error('no-location');
            moveTo(point);
            say(placeTexts.moved);
        } catch {
            if (asked === run) say(placeTexts.lost);
        }
    };
    const search = async (query) => {
        const asked = ++run;
        show([], placeTexts.loading);
        try {
            const rows = await places.suggest(query, center());
            if (asked !== run || input.value.trim() !== query) return;
            show(rows.map((row) => ({ ...row, pick: () => pick(row) })), rows.length ? '' : placeTexts.none);
            if (rows.length) announce(`${rows.length} pilihan alamat.`);
        } catch {
            if (asked === run) show([], placeTexts.failed);
        }
    };
    const update = () => {
        clearTimeout(timer);
        const query = input.value.trim();
        if (placeSearchState(query) === 'idle') {
            run += 1;
            show([]);
            if (query === '') places?.end();

            return;
        }
        timer = setTimeout(() => search(query), PAUSE);
    };

    input.addEventListener('focus', update);
    input.addEventListener('input', update);
    // Owner 2026-12-07: leaving the field (closing the phone keyboard) keeps the list, so a suggestion can still be tapped.
    input.addEventListener('keydown', (event) => {
        if (list.key(event)) {
            event.preventDefault();
            // Escape closes the list only, never the map dialog around it.
            if (event.key === 'Escape') event.stopPropagation();

            return;
        }
        // Enter never sends a form; with nothing highlighted it searches now and closes the phone keyboard.
        if (event.key === 'Enter') {
            event.preventDefault();
            clearTimeout(timer);
            if (placeSearchState(input.value) === 'search') search(input.value.trim());
        }
    });
    // A dialog closes on Escape through its own "cancel"; while the list is open Escape belongs to the list.
    dialog.addEventListener('cancel', (event) => {
        if (document.activeElement === input && list.isOpen()) {
            event.preventDefault();
            list.close();
        }
    });

    return {
        enable: async (googleKey) => {
            try {
                places ??= await (await import('./places.js')).createPlaces(googleKey);
                box.hidden = false;

                return true;
            } catch {
                box.hidden = true;

                return false;
            }
        },
        clear: () => {
            run += 1;
            clearTimeout(timer);
            input.value = '';
            list.close();
            places?.end();
            announce('');
        },
    };
}
