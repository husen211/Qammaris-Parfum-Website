/*
 * Buat pesanan and Ubah pesanan: "Stok di sistem N" under a product whose quantity is above what Qammaris App counts
 * (Owner 2026-12-24). The shelf can hold more than the system says, so this only tells: nothing is refused or disabled.
 * The numbers are asked when a product joins the list, apart from the search, and the note follows the quantity.
 */

/** `entry` is the server's answer for one variant: the App's count, what other orders need, and what this order may take. */
export function stockNote(entry, quantity) {
    if (!entry || !(quantity > entry.free)) return '';

    return `Stok di sistem ${entry.stock}${entry.held > 0 ? `, ${entry.held} untuk pesanan lain` : ''}`;
}

export function bindStockNotes(list, win = window) {
    const known = new Map();
    const rows = () => [...list.children];
    const variantOf = (row) => row.dataset.variant ?? row.querySelector('[data-variant]')?.value ?? '';
    // One line under the row's name, price and quantity, so the quantity itself never moves while it is being changed.
    const noteOf = (row, quantity) => {
        const existing = row.querySelector('[data-stock-note]');
        if (existing) return existing;
        const note = win.document.createElement('p');
        note.id = `${quantity.id}-stock`;
        note.className = 'w-full text-xs font-medium text-amber-800 empty:hidden';
        note.dataset.stockNote = '';
        note.setAttribute('role', 'status');
        if (quantity.parentElement === row) row.append(note);
        else quantity.parentElement.after(note);
        quantity.setAttribute('aria-describedby', note.id);

        return note;
    };
    const show = () => rows().forEach((row) => {
        const quantity = row.querySelector('input[type="number"]');
        if (!quantity) return;
        const text = stockNote(known.get(variantOf(row)), Number(quantity.value) || 0);
        const note = noteOf(row, quantity);
        if (note.textContent !== text) note.textContent = text;
    });
    const ask = async () => {
        const wanted = rows().map(variantOf).filter((variant) => variant !== '' && !known.has(variant));
        if (wanted.length === 0) return;
        wanted.forEach((variant) => known.set(variant, null));
        try {
            const url = new URL(list.dataset.stockUrl, win.location.origin);
            wanted.forEach((variant) => url.searchParams.append('variants[]', variant));
            const response = await win.fetch(url, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('no answer');
            const { stock } = await response.json();
            Object.entries(stock ?? {}).forEach(([variant, entry]) => known.set(variant, entry));
            show();
        } catch {
            // No number, no note. The next change of the list asks again.
            wanted.forEach((variant) => known.delete(variant));
        }
    };
    const changed = () => {
        show();

        return ask();
    };
    list.addEventListener('input', show);
    if (win.MutationObserver) new win.MutationObserver(changed).observe(list, { childList: true });

    return changed();
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-stock-url]').forEach((list) => bindStockNotes(list));
}
