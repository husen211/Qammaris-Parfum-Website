// ORD-17/18/30, shared since ORD-33: the "Daerah pengiriman" search dialog (kelurahan, kecamatan, kota, provinsi, kode
// pos) used by the checkout and by the staff forms. The page owns the field and the dialog markup
// (partials/area-dialog); this module searches, lists and hands the chosen row to `onTake`.
// `resolve`: the checkout asks the server for the Biteship area of a kelurahan before taking it (and offers Biteship's
// own rows when there is none); staff forms take the kelurahan as it is and the server resolves it when pricing.
import { areaListFull, areaParts, reasonText } from './logic.js';

export function createAreaSearch(dialog, { url, onTake, openDialog, closeDialog, resolve = true }) {
    const areaSearch = dialog.querySelector('#area-search');
    const areaResults = dialog.querySelector('#area-results');
    const areaState = dialog.querySelector('[data-area-state]');
    // ORD-17/18: kecamatan/kota search screen. Typing searches after a short pause ("Mencari…" at once); the keyboard's
    // Search key searches straight away and closes the keyboard so the results can be read and scrolled; the customer
    // always taps the result. Results are kept per query in the page and cached on the server.
    const areaCache = new Map();
    const areaMore = dialog.querySelector('[data-area-more]');
    let areaItems = [];
    let areaActive = -1;
    let areaTimer;
    let areaController;
    const fetchAreas = async (query) => {
        const key = query.toLowerCase();
        if (areaCache.has(key)) return areaCache.get(key);
        areaController?.abort();
        areaController = new AbortController();
        const response = await fetch(`${url}?q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' }, signal: areaController.signal });
        const data = await response.json().catch(() => ({}));
        if (response.status === 429) throw Object.assign(new Error('busy'), { reason: 'busy' });
        if (!response.ok || data.reason) throw new Error('areas');
        areaCache.set(key, data.areas ?? []);

        return data.areas ?? [];
    };
    const areaRows = () => [...areaResults.querySelectorAll('[role="option"]')];
    const highlightArea = (index) => {
        areaActive = index;
        areaRows().forEach((row, position) => row.setAttribute('aria-selected', String(position === index)));
        const row = areaRows()[index];
        if (row) {
            areaSearch.setAttribute('aria-activedescendant', row.id);
            row.scrollIntoView({ block: 'nearest' });
        } else {
            areaSearch.removeAttribute('aria-activedescendant');
        }
    };
    const takeArea = (choice) => {
        closeDialog(dialog);
        onTake(choice);
    };
    // ORD-30: a kelurahan row is resolved by the server to the Biteship area J&T is priced to; the dialog stays open
    // meanwhile. When Biteship has no area for its kecamatan, its own rows are offered instead.
    let resolving = 0;
    const chooseArea = async (choice) => {
        if (!choice) return;
        if (!resolve || !choice.kode || choice.id) {
            takeArea(choice);

            return;
        }
        const asked = ++resolving;
        areaState.textContent = `Menyiapkan ${areaParts(choice.label).title}…`;
        areaResults.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(`${url}?kode=${encodeURIComponent(choice.kode)}`, { headers: { Accept: 'application/json' } });
            const data = await response.json().catch(() => ({}));
            if (asked !== resolving) return;
            if (response.status === 429) throw Object.assign(new Error('busy'), { reason: 'busy' });
            if (response.ok && data.area?.id) {
                takeArea(data.area);
            } else if (response.ok && data.areas?.length) {
                showAreas(data.areas, '', `Pilih kecamatan untuk ${areaParts(choice.label).title}:`);
            } else {
                throw new Error('resolve');
            }
        } catch (error) {
            if (asked === resolving) failedAreas(error);
        } finally {
            if (asked === resolving) areaResults.removeAttribute('aria-busy');
        }
    };
    const optionRow = (id, title, detail, onPick) => {
        const row = document.createElement('li');
        row.id = id;
        row.setAttribute('role', 'option');
        row.setAttribute('aria-selected', 'false');
        row.className = 'flex min-h-14 cursor-pointer flex-col justify-center gap-0.5 border-b border-gray-100 px-3 py-2 [touch-action:manipulation] last:border-b-0 aria-selected:bg-[#FAF8F3] active:bg-[#FAF8F3]';
        row.append(Object.assign(document.createElement('span'), { className: 'text-base font-medium leading-6 text-brand-black', textContent: title }));
        if (detail) row.append(Object.assign(document.createElement('span'), { className: 'text-sm leading-5 text-gray-600', textContent: detail }));
        row.addEventListener('click', onPick);

        return row;
    };
    const showIntro = () => {
        resolving += 1;
        areaItems = [];
        areaResults.replaceChildren();
        areaMore.hidden = true;
        areaState.textContent = 'Ketik kelurahan, kecamatan, kota, atau kode pos tujuan.';
        highlightArea(-1);
    };
    const showAreas = (found, query, intro = null) => {
        resolving += 1;
        areaItems = found;
        areaState.textContent = intro ?? (found.length ? `${found.length} hasil untuk "${query}". Ketuk yang sesuai.` : `Belum ada hasil untuk "${query}". Coba kelurahan, kecamatan, kota, atau kode pos lain.`);
        areaResults.replaceChildren(...found.map((entry, index) => {
            const { title, detail } = areaParts(entry.label);

            return optionRow(`area-${index}`, title, detail, () => chooseArea(entry));
        }));
        areaResults.scrollTop = 0;
        // A full list (20 kelurahan, or Biteship's 10) means a more precise search may find the right one.
        areaMore.hidden = intro !== null || !areaListFull(found);
        highlightArea(-1);
    };
    const failedAreas = (error) => {
        areaItems = [];
        areaResults.replaceChildren();
        areaMore.hidden = true;
        areaState.textContent = error?.reason === 'busy' ? reasonText('busy') : 'Pencarian gagal, coba lagi sebentar.';
    };
    const runAreaSearch = async (query) => {
        try {
            const found = await fetchAreas(query);
            if (areaSearch.value.trim() === query) showAreas(found, query);
        } catch (error) {
            if (error.name !== 'AbortError') failedAreas(error);
        }
    };
    const searchAreas = (query, now = false) => {
        clearTimeout(areaTimer);
        if (!query) {
            showIntro();

            return;
        }
        if (query.length < 3) {
            areaItems = [];
            areaResults.replaceChildren();
            areaMore.hidden = true;
            areaState.textContent = 'Ketik minimal 3 huruf.';

            return;
        }
        const cached = areaCache.get(query.toLowerCase());
        if (cached) {
            showAreas(cached, query);

            return;
        }
        areaState.textContent = 'Mencari…';
        if (now) runAreaSearch(query);
        else areaTimer = setTimeout(() => runAreaSearch(query), 250);
    };
    // On phones the full-screen search is exactly as tall as the space above the keyboard and follows the visible
    // area when the browser shifts it, so the results scroll inside it and nothing jumps.
    const fitAreaCard = () => {
        const viewport = window.visualViewport;
        if (!viewport) return;
        dialog.style.setProperty('--area-h', `${Math.floor(viewport.height)}px`);
        dialog.style.marginTop = window.matchMedia('(min-width: 640px)').matches ? '' : `${Math.max(0, Math.floor(viewport.offsetTop))}px`;
    };
    const openAreaSearch = (query = '') => {
        openDialog(dialog);
        fitAreaCard();
        window.visualViewport?.addEventListener('resize', fitAreaCard);
        window.visualViewport?.addEventListener('scroll', fitAreaCard);
        areaSearch.value = query;
        if (query) searchAreas(query, true); else showIntro();
        areaSearch.focus({ preventScroll: true });
    };
    dialog.addEventListener('close', () => {
        window.visualViewport?.removeEventListener('resize', fitAreaCard);
        window.visualViewport?.removeEventListener('scroll', fitAreaCard);
    });
    areaSearch.addEventListener('input', () => searchAreas(areaSearch.value.trim()));
    areaSearch.addEventListener('keydown', (event) => {
        const rows = areaRows();
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (!rows.length) return;
            event.preventDefault();
            highlightArea((areaActive + (event.key === 'ArrowDown' ? 1 : rows.length - 1) + (areaActive < 0 && event.key === 'ArrowUp' ? 1 : 0)) % rows.length);
        } else if (event.key === 'Enter') {
            // Never the form behind. A result highlighted with the arrow keys is taken; otherwise Enter / the
            // keyboard's Search key searches now and closes the keyboard so the customer can read and tap a result.
            event.preventDefault();
            if (areaActive >= 0 && rows[areaActive]) {
                rows[areaActive].click();

                return;
            }
            searchAreas(areaSearch.value.trim(), true);
            if (window.matchMedia('(pointer: coarse)').matches) areaSearch.blur();
        }
    });

    return { open: openAreaSearch };
}
