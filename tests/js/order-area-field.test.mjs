import assert from 'node:assert/strict';
import test from 'node:test';
import { AREA_TEXTS, areaMissing } from '../../resources/js/ui/order-area-field.js';
import { areaNotice } from '../../resources/js/ui/order-fulfillment-choice.js';

// ORD-33: "Daerah pengiriman" in the staff forms.
test('the form stops at the field only for luar kota without a kelurahan or an older destination', () => {
    assert.equal(areaMissing({ shown: true, kode: '', keepsOlder: false }), true);
    assert.equal(areaMissing({ shown: true, kode: '52.06.10.2005', keepsOlder: false }), false);
    assert.equal(areaMissing({ shown: true, kode: '', keepsOlder: true }), false, 'an older order keeps its postcode while its address stays');
    assert.equal(areaMissing({ shown: false, kode: '', keepsOlder: false }), false, 'Dalam Kota and Ambil di toko never ask');
    assert.equal(AREA_TEXTS.missing, 'Pilih daerah pengiriman.');
    assert.equal(AREA_TEXTS.empty, 'Ketik untuk cari daerah pengiriman');
});

test('luar kota with a place around Palu offers Dalam Kota, never by itself', () => {
    const labels = { local_delivery: 'Pengiriman Dalam Kota' };
    assert.deepEqual(areaNotice('intercity', true, labels), { to: 'local_delivery', text: 'Daerah ini di sekitar Palu. Ganti ke Pengiriman Dalam Kota?' });
    assert.equal(areaNotice('intercity', false, labels), null);
    assert.equal(areaNotice('local_delivery', true, labels), null);
    assert.equal(areaNotice('pickup', true, labels), null);
});
