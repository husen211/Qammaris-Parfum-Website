import test from 'node:test';
import assert from 'node:assert/strict';
import { phoneText, recap } from '../../resources/js/checkout-steps/logic.js';

test('the phone reads with +62 when typed without it', () => {
    assert.equal(phoneText('812 3456 7890'), '+62 812 3456 7890');
    assert.equal(phoneText('0812 3456 7890'), '0812 3456 7890');
    assert.equal(phoneText(' +62812 '), '+62812');
    assert.equal(phoneText(undefined), '');
});

test('the recap names the recipient, the address with its area, and the courier with its ongkir', () => {
    assert.deepEqual(recap({ name: 'Siti Rahma ', phone: '812 3456 7890', address: 'Jl. Sintetis 1', area: 'Petobo, Palu Selatan, Palu, Sulawesi Tengah, 94235', kind: 'instant', courier: 'GoSend', charged: 17000 }), {
        recipient: 'Siti Rahma · +62 812 3456 7890',
        address: 'Jl. Sintetis 1, Petobo, Palu Selatan, Palu, Sulawesi Tengah, 94235',
        shipping: `GoSend · ${'Rp ' + new Intl.NumberFormat('id-ID').format(17000)}`,
    });
});

test('Ambil di toko replaces the address and has no courier line; staff-priced ongkir says so', () => {
    assert.deepEqual(recap({ name: 'Siti', phone: '0812', address: 'Jl. Lama', kind: 'pickup', charged: 0 }), { recipient: 'Siti · 0812', address: 'Ambil di toko', shipping: null });
    assert.equal(recap({ kind: 'manual', courier: '' }).shipping, 'Ongkir dikonfirmasi admin');
    assert.equal(recap({ kind: 'jnt', courier: 'J&T', charged: null }).shipping, 'J&T');
});
