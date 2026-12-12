/*
 * Ubah pesanan: the Ongkir box after the products change (ORD-35). Other products, other courier price
 * (J&T weighs the parcel), so the page drops the courier options and says to price again. The page's own
 * script sends `order:lines-changed` on the form; this module owns the status line and the ongkir field.
 */
export const STALE_QUOTE = 'Produk berubah. Hitung ongkir lagi.';

/**
 * What the Ongkir box does after the products change.
 * - chosen: a courier picked on this page filled the ongkir field; the field is emptied so staff set it again.
 * - savedQuote: the order holds a courier price (also a free Rp 0 one) priced for the old products.
 * Returns the status line (null leaves it as it is) and whether to empty the ongkir field.
 */
export function afterLinesChange({ hadQuote = false, chosen = false, savedQuote = false, pickup = false, fee = 0 } = {}) {
    if (pickup) return { note: '', clearFee: false };
    return { note: hadQuote || chosen || savedQuote || fee > 0 ? STALE_QUOTE : null, clearFee: chosen };
}

/** Staff typed an ongkir or picked a courier again: the reminder has done its job. */
export function afterNewOngkir(current) {
    return current === STALE_QUOTE ? '' : current;
}

export function bindStaleQuote(form) {
    const status = form.querySelector('[data-quote-status]');
    if (!status) return;
    const fee = form.querySelector('[data-fee]');
    form.addEventListener('order:lines-changed', (event) => {
        const { note, clearFee } = afterLinesChange(event.detail);
        if (clearFee && fee) fee.value = '';
        if (note !== null) status.textContent = note;
    });
    const clear = () => { status.textContent = afterNewOngkir(status.textContent); };
    fee?.addEventListener('input', clear);
    form.querySelector('[data-quote-options]')?.addEventListener('change', clear);
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-change-form]').forEach((form) => bindStaleQuote(form));
}
