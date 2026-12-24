// ORD-32: pure helpers of the two-step checkout (1 Pengiriman, 2 Pembayaran), tested in tests/js.

/** 812…, 0812…, 62812… and +62812… are one number. */
export const numberKey = (value) => String(value ?? '').replace(/\D/g, '').replace(/^(?:62|0)/, '');

/** One number is read one way, however it was typed: +62 812 3456 7890. What is no mobile number from here stays as typed. */
export function phoneText(value) {
    const typed = String(value ?? '').trim();
    const key = numberKey(typed);
    if (!/^8\d{7,}$/.test(key) || /^\+(?!62)/.test(typed)) return typed;

    return `+62 ${key.slice(0, 3)} ${key.slice(3).replace(/\d{4}(?=\d{2})/g, '$& ')}`;
}

const rupiah = (value) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);

/**
 * The recap on step 2: who receives it, where (or "Ambil di toko") and which courier at which ongkir; with "Kirim ke
 * orang lain" also the customer's own number, unless it is the recipient's number.
 * @param {{name?: string, phone?: string, buyer?: string, address?: string, area?: string, kind?: string, courier?: string, charged?: number|null}} form
 */
export function recap({ name = '', phone = '', buyer = '', address = '', area = '', kind = '', courier = '', charged = null }) {
    const pickup = kind === 'pickup';
    return {
        buyer: numberKey(buyer) === numberKey(phone) ? null : phoneText(buyer) || null,
        recipient: [name.trim(), phoneText(phone)].filter(Boolean).join(' · '),
        address: pickup ? 'Ambil di toko' : [address.trim(), area.trim()].filter(Boolean).join(', '),
        shipping: pickup ? null
            : kind === 'manual' ? 'Ongkir dikonfirmasi admin'
            : [courier.trim(), charged === null || charged === undefined || Number.isNaN(charged) ? '' : charged === 0 ? 'Gratis' : rupiah(charged)].filter(Boolean).join(' · '),
    };
}

/** ORD-32 review: a tap this soon after the page changed under the finger (another step, total or card) was meant for what stood there. */
export const STEP_SETTLE_MS = 400;

/**
 * ORD-32 review: the step a history entry opens. Entries without a step (the skip link's #main-content) are not the
 * steps' own: null, nothing changes. Step 2 needs step 1 to be complete, else step 1 opens.
 */
export function stepForHistory(state, stepOneReady) {
    const step = state?.checkoutStep;
    if (step !== 1 && step !== 2) return null;

    return step === 2 && !stepOneReady() ? 1 : step;
}
