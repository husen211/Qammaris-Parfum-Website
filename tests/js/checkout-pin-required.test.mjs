import test from 'node:test';
import assert from 'node:assert/strict';
import { inServiceArea, pinCardFor, pinMissing } from '../../resources/js/checkout-shipping/logic.js';

// ORD-30 (Owner 2026-12-07): the pin is required for a delivery to a covered kelurahan (the server says which,
// from config pin_required_areas); a pin outside the instant box is kept, only J&T then.
const area = { south: -1.2, north: -0.6, west: 119.6, east: 120.1 };
const lere = { id: 'IDPALUBARAT94221', kode: '72.71.02.1009', label: 'Lere, Palu Barat, Palu, Sulawesi Tengah, 94221', pinRequired: true };
const bima = { id: 'IDPARADO84170', kode: '52.06.10.2005', label: 'Lere, Parado, Kab. Bima, Nusa Tenggara Barat, 84170', pinRequired: false };
const biteshipPalu = { id: 'IDPALUTIMUR94111', label: 'Palu Timur, Palu, Sulawesi Tengah. 94111' };

test('a covered kelurahan shows the card and needs the pin for a delivery, never for pickup', () => {
    assert.equal(pinCardFor(lere), true);
    assert.equal(pinMissing('delivery', lere, null), true);
    assert.equal(pinMissing('delivery', lere, [-0.8951, 119.8561]), false);
    assert.equal(pinMissing('pickup', lere, null), false);
});

test('a kelurahan outside the areas has no card and needs no pin', () => {
    assert.equal(pinCardFor(bima), false);
    assert.equal(pinMissing('delivery', bima, null), false);
    assert.equal(pinCardFor(null), false);
    assert.equal(pinMissing('delivery', null, null), false);
});

test('a Biteship row without a kelurahan keeps the optional card around Palu', () => {
    assert.equal(pinCardFor(biteshipPalu), true);
    assert.equal(pinMissing('delivery', biteshipPalu, null), false);
    assert.equal(pinCardFor({ id: 'X', label: 'Menteng, Jakarta Pusat, DKI Jakarta. 10310' }), false);
});

test('only a pin inside the service box is priced for instant couriers', () => {
    assert.equal(inServiceArea([-0.8951, 119.8561], area), true);
    assert.equal(inServiceArea([-0.45, 119.8], area), false, 'north of the box, in Kab. Donggala');
    assert.equal(inServiceArea(null, area), false);
});
