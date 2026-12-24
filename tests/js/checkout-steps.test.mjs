import test from 'node:test';
import assert from 'node:assert/strict';
import { phoneText, recap } from '../../resources/js/checkout-steps/logic.js';

test('one phone number reads one way, however it was typed', () => {
    for (const typed of ['812 3456 7890', '0812 3456 7890', ' 0812-3456-7890 ', '6281234567890', '+62 (812) 34567890']) assert.equal(phoneText(typed), '+62 812 3456 7890', typed);
    assert.equal(phoneText('0812 345 678'), '+62 812 3456 78');
    assert.equal(phoneText('0812345678901'), '+62 812 3456 78901', 'no last digit alone');
    // Not (yet) a mobile number from here: as typed.
    for (const typed of ['+62812', '0451 421 234', '+81 90 1234 5678', '+14155550100']) assert.equal(phoneText(` ${typed} `), typed);
    assert.equal(phoneText(undefined), '');
});

test('the recap names the recipient, the address with its area, and the courier with its ongkir', () => {
    assert.deepEqual(recap({ name: 'Siti Rahma ', phone: '812 3456 7890', buyer: '', address: 'Jl. Sintetis 1', area: 'Petobo, Palu Selatan, Palu, Sulawesi Tengah, 94235', kind: 'instant', courier: 'GoSend', charged: 17000 }), {
        buyer: null,
        recipient: 'Siti Rahma · +62 812 3456 7890',
        address: 'Jl. Sintetis 1, Petobo, Palu Selatan, Palu, Sulawesi Tengah, 94235',
        shipping: `GoSend · ${'Rp ' + new Intl.NumberFormat('id-ID').format(17000)}`,
    });
});

test('Ambil di toko replaces the address and has no courier line; staff-priced ongkir says so', () => {
    assert.deepEqual(recap({ name: 'Siti', phone: '0812', address: 'Jl. Lama', kind: 'pickup', charged: 0 }), { buyer: null, recipient: 'Siti · 0812', address: 'Ambil di toko', shipping: null });
    // MEMBER-03: "Kirim ke orang lain" also shows the customer's own number.
    assert.equal(recap({ name: 'Siti', phone: '0812', buyer: '800 0000 0101' }).buyer, '+62 800 0000 0101');
    for (const same of ['0800 0000 0101', '800-0000-0101', '+6280000000101']) assert.equal(recap({ name: 'Siti', phone: '800 0000 0101', buyer: same }).buyer, null, 'one number is said once');
    assert.equal(recap({ kind: 'manual', courier: '' }).shipping, 'Ongkir dikonfirmasi admin');
    assert.equal(recap({ kind: 'jnt', courier: 'J&T', charged: null }).shipping, 'J&T');
    // MEMBER-01: an ongkir of 0 reads "Gratis", like the courier card.
    assert.equal(recap({ kind: 'instant', courier: 'GoSend', charged: 0 }).shipping, 'GoSend · Gratis');
});

test('history entries without a step are ignored; Forward to step 2 needs a complete step 1', async () => {
    const { stepForHistory, STEP_SETTLE_MS } = await import('../../resources/js/checkout-steps/logic.js');
    const ready = () => true;
    const notReady = () => false;
    assert.equal(stepForHistory(null, ready), null, 'the skip link to #main-content');
    assert.equal(stepForHistory({}, ready), null);
    assert.equal(stepForHistory({ checkoutStep: 1 }, notReady), 1);
    assert.equal(stepForHistory({ checkoutStep: 2 }, ready), 2);
    assert.equal(stepForHistory({ checkoutStep: 2 }, notReady), 1);
    assert.ok(STEP_SETTLE_MS >= 300 && STEP_SETTLE_MS <= 600);
});
