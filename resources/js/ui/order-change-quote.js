/*
 * Ubah pesanan: the Ongkir box after the products change (ORD-35). Other products, other courier price
 * (J&T weighs the parcel), so the page drops the courier options and says to price again. The page's own
 * script sends `order:lines-changed` on the form; this module owns the status line.
 */
export const STALE_QUOTE = 'Produk berubah. Hitung ongkir lagi.';

/** The status line after the products change, or null to leave it as it is. */
export function staleQuoteNote({ hadQuote = false, pickup = false, fee = 0 } = {}) {
    if (pickup) return '';
    // A dropped courier choice always says so, also a free one (Rp 0): the price was for the old products.
    return hadQuote || fee > 0 ? STALE_QUOTE : null;
}

/** Staff typed an ongkir or picked a courier again: the reminder has done its job. */
export function afterNewOngkir(current) {
    return current === STALE_QUOTE ? '' : current;
}

export function bindStaleQuote(form) {
    const status = form.querySelector('[data-quote-status]');
    if (!status) return;
    form.addEventListener('order:lines-changed', (event) => {
        const note = staleQuoteNote(event.detail);
        if (note !== null) status.textContent = note;
    });
    const clear = () => { status.textContent = afterNewOngkir(status.textContent); };
    form.querySelector('[data-fee]')?.addEventListener('input', clear);
    form.querySelector('[data-quote-options]')?.addEventListener('change', clear);
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-change-form]').forEach((form) => bindStaleQuote(form));
}
