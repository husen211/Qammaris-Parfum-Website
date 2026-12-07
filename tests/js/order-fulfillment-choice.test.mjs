import test from 'node:test';
import assert from 'node:assert/strict';
import { coverageNotice, fieldsFor, inServiceArea, showsFor } from '../../resources/js/ui/order-fulfillment-choice.js';
import { pinReadText } from '../../resources/js/checkout-shipping/logic.js';

// config('orders.shipping_quotes.service_area') and origin
const area = { south: -1.2, north: -0.6, west: 119.6, east: 120.1 };
const origin = [-0.8981125, 119.8594844];
const labels = { pickup: 'Ambil di toko', local_delivery: 'Pengiriman Dalam Kota', intercity: 'Kirim ke luar kota' };
const petobo = [-0.9161, 119.8862];
const sigiBiromaru = [-1.0, 119.92];
const makassar = [-5.1477, 119.4327];

test('nothing chosen shows no address, kode pos or pin; pickup shows none; kode pos only for luar kota', () => {
    assert.deepEqual(fieldsFor(''), { chosen: false, address: false, postcode: false, pin: false });
    assert.deepEqual(fieldsFor('pickup'), { chosen: true, address: false, postcode: false, pin: false });
    assert.deepEqual(fieldsFor('local_delivery'), { chosen: true, address: true, postcode: false, pin: true });
    assert.deepEqual(fieldsFor('intercity'), { chosen: true, address: true, postcode: true, pin: true });
});

test('data-show-for lists the choices an element belongs to; nothing chosen hides every one', () => {
    assert.equal(showsFor('local_delivery intercity', 'local_delivery'), true);
    assert.equal(showsFor('local_delivery intercity', 'intercity'), true);
    assert.equal(showsFor('local_delivery intercity', 'pickup'), false);
    assert.equal(showsFor('intercity', 'local_delivery'), false);
    assert.equal(showsFor('local_delivery intercity', ''), false);
    assert.equal(showsFor(undefined, 'intercity'), false);
});

test('the service area is the configured box, edges included', () => {
    assert.equal(inServiceArea(petobo, area), true);
    assert.equal(inServiceArea(sigiBiromaru, area), true);
    assert.equal(inServiceArea([-0.6, 120.1], area), true);
    assert.equal(inServiceArea(makassar, area), false);
    assert.equal(inServiceArea([-0.59, 119.9], area), false);
    assert.equal(inServiceArea(null, area), false);
    assert.equal(inServiceArea(petobo, null), false);
});

test('luar kota with a pin inside the instant area offers Dalam Kota; Dalam Kota with a pin outside offers luar kota', () => {
    assert.deepEqual(coverageNotice('intercity', petobo, area, labels), {
        to: 'local_delivery', text: 'Titik ini masih di area kurir instan. Ganti ke Pengiriman Dalam Kota?',
    });
    assert.deepEqual(coverageNotice('local_delivery', makassar, area, labels), {
        to: 'intercity', text: 'Titik ini di luar jangkauan kurir instan. Ganti ke Kirim ke luar kota?',
    });
});

test('no notice when the point and the choice agree, without a point, for pickup, or with nothing chosen', () => {
    assert.equal(coverageNotice('local_delivery', petobo, area, labels), null);
    assert.equal(coverageNotice('intercity', makassar, area, labels), null);
    assert.equal(coverageNotice('local_delivery', null, area, labels), null);
    assert.equal(coverageNotice('pickup', petobo, area, labels), null);
    assert.equal(coverageNotice('pickup', makassar, area, labels), null);
    assert.equal(coverageNotice('', makassar, area, labels), null);
    assert.equal(coverageNotice('intercity', petobo, null, labels), null);
});

test('a pin far from Palu is not described by a Palu kecamatan', () => {
    const kecamatan = { 'Palu Selatan': [-0.916, 119.886], Tatanga: [-0.923, 119.85] };
    assert.equal(pinReadText(petobo, origin, kecamatan), '±3,6 km dari toko · sekitar Palu Selatan');
    assert.match(pinReadText(makassar, origin, kecamatan), /^±\d{3},\d km dari toko$/);
});
