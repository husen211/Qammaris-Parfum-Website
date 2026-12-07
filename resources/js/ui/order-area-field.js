// ORD-33 (Owner 2026-12-08): "Daerah pengiriman" for Kirim ke luar kota in the staff forms (Buat pesanan, Data
// penerima, Ubah pesanan, a customer's saved address). The same search dialog as the checkout
// (checkout-shipping/area-search.js); a kelurahan is taken as picked and the server finds its Biteship area when J&T
// is priced. The hidden input says whether the place is where Pengiriman Dalam Kota applies (data-near-store), for
// the coverage notice in ui/order-fulfillment-choice.js.
import { createAreaSearch } from '../checkout-shipping/area-search.js';

export const AREA_TEXTS = {
    empty: 'Ketik untuk cari daerah pengiriman',
    missing: 'Pilih daerah pengiriman.',
};

/** Whether a form must stop at the field: shown (Kirim ke luar kota), nothing picked, and no older destination kept. */
export function areaMissing({ shown, kode, keepsOlder }) {
    return Boolean(shown) && !kode && !keepsOlder;
}

export function bindAreaFields(doc = document) {
    const dialog = doc.querySelector('[data-area-dialog]');
    const fields = [...doc.querySelectorAll('[data-area-field]')];
    if (!dialog || !fields.length) return;
    const openDialog = (target) => {
        if (!target.open) target.showModal();
        doc.documentElement.style.overflow = 'hidden';
    };
    const closeDialog = (target) => { if (target.open) target.close(); };
    dialog.addEventListener('close', () => { doc.documentElement.style.overflow = ''; });
    dialog.addEventListener('click', (event) => { if (event.target === dialog) closeDialog(dialog); });
    dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => closeDialog(dialog)));
    let taking = null;
    const search = createAreaSearch(dialog, { url: fields[0].dataset.areasUrl, resolve: false, openDialog, closeDialog, onTake: (choice) => taking?.(choice) });

    fields.forEach((field) => {
        const button = field.querySelector('[data-area-open]');
        const text = field.querySelector('[data-area-text]');
        const clear = field.querySelector('[data-area-clear]');
        const input = field.querySelector('[data-area-kode]');
        const error = field.querySelector('[data-area-error]');
        const older = field.querySelector('[data-area-older]');
        const form = field.closest('form');
        const address = form?.querySelector('textarea[name="address"]');
        const addressAtLoad = address?.value.trim() ?? '';
        const atLoad = input.value ? { kode: input.value, label: text.textContent.trim(), near_store: input.dataset.nearStore === 'true' } : null;

        const showError = (message) => {
            error.textContent = message ?? '';
            error.hidden = !message;
            if (message) {
                button.setAttribute('aria-invalid', 'true');
                button.setAttribute('aria-describedby', error.id);
            } else {
                button.removeAttribute('aria-invalid');
                button.removeAttribute('aria-describedby');
            }
        };
        const set = (choice) => {
            input.value = choice?.kode ?? '';
            input.dataset.nearStore = String(Boolean(choice?.near_store));
            text.textContent = choice?.label ?? AREA_TEXTS.empty;
            text.classList.toggle('text-gray-500', !choice);
            text.classList.toggle('text-gray-900', Boolean(choice));
            clear.hidden = !choice;
            if (older) older.hidden = Boolean(choice);
            showError(null);
            // The coverage notice and "Hitung ongkir" listen on the form.
            input.dispatchEvent(new Event('change', { bubbles: true }));
        };
        button.addEventListener('click', () => {
            taking = (choice) => {
                set(choice);
                button.focus({ preventScroll: true });
            };
            search.open();
        });
        // A saved address chosen in Buat pesanan brings its kelurahan.
        field.addEventListener('area:set', (event) => set(event.detail ?? null));
        // "Batal" resets the form: the field shows what it showed when the page opened.
        form?.addEventListener('reset', () => setTimeout(() => set(atLoad)));
        clear.addEventListener('click', () => {
            set(null);
            button.focus();
        });
        // Kirim ke luar kota stops at the field without a kelurahan. An older destination (only a postcode) is kept
        // while its address stays as it was; the server applies the same rule.
        form?.addEventListener('submit', (event) => {
            const keepsOlder = Boolean(older) && !older.hidden && (address?.value.trim() ?? '') === addressAtLoad;
            if (!areaMissing({ shown: field.getClientRects().length > 0, kode: input.value, keepsOlder })) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            showError(AREA_TEXTS.missing);
            field.scrollIntoView({ block: 'center', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            button.focus({ preventScroll: true });
        });
    });
}

if (typeof document !== 'undefined') {
    bindAreaFields();
}
