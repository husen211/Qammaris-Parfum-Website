// ORD-32: pure helpers of the two-step checkout (1 Pengiriman, 2 Pembayaran), tested in tests/js.

/** The phone as the customer reads it: the field shows "+62" in front of a number typed as 812…. */
export function phoneText(value) {
    const typed = String(value ?? '').trim();
    return /^8[0-9]/.test(typed.replace(/[\s().-]/g, '')) ? `+62 ${typed}` : typed;
}

const rupiah = (value) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);

/**
 * The recap on step 2: who receives it, where (or "Ambil di toko") and which courier at which ongkir.
 * @param {{name?: string, phone?: string, address?: string, area?: string, kind?: string, courier?: string, charged?: number|null}} form
 */
export function recap({ name = '', phone = '', address = '', area = '', kind = '', courier = '', charged = null }) {
    const pickup = kind === 'pickup';
    return {
        recipient: [name.trim(), phoneText(phone)].filter(Boolean).join(' · '),
        address: pickup ? 'Ambil di toko' : [address.trim(), area.trim()].filter(Boolean).join(', '),
        shipping: pickup ? null
            : kind === 'manual' ? 'Ongkir dikonfirmasi admin'
            : [courier.trim(), charged === null || charged === undefined || Number.isNaN(charged) ? '' : rupiah(charged)].filter(Boolean).join(' · '),
    };
}
