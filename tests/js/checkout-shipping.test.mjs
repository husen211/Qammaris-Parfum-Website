import test from 'node:test';
import assert from 'node:assert/strict';
import { areaKecamatan, areaListFull, areaParts, buyerNumber, chargedText, cheapest, completePhone, deliveryFor, discountText, distanceKm, exactArea, instantArea, instantRequest, keptCourier, kecamatanCenter, memberState, distanceText, locationStep, locationText, nearestKecamatan, onBuyerNumber, onTypedRecipient, placeSearchState, placeTexts, pinMismatch, pinSummary, pinWarning, pointFromText, reasonText, suggestionRows, typedRecipient } from '../../resources/js/checkout-shipping/logic.js';

test('ORD-17: an area label reads in two lines', () => {
    assert.deepEqual(areaParts('Palu Timur, Palu, Sulawesi Tengah. 94111'), { title: 'Palu Timur', detail: 'Palu, Sulawesi Tengah · 94111' });
    assert.deepEqual(areaParts('Makassar'), { title: 'Makassar', detail: '' });
});

test('ORD-17: the quick pick finds the exact Palu kecamatan, not a namesake elsewhere', () => {
    const areas = [{ id: 'x', label: 'Palu Barat, Ternate, Maluku Utara. 97711' }, { id: 'p', label: 'Palu Barat, Palu, Sulawesi Tengah. 94221' }];
    assert.equal(exactArea(areas, 'Palu Barat').id, 'p');
    assert.equal(exactArea(areas, 'Mantikulore'), null);
});

test('ORD-17: a pin warning needs OpenStreetMap and the nearest kecamatan centre to agree', () => {
    const kecamatan = { 'Palu Barat': [-0.895, 119.856], 'Palu Selatan': [-0.916, 119.886], Ulujadi: [-0.865, 119.83] };
    const chosen = 'Palu Barat, Palu, Sulawesi Tengah. 94221';
    assert.equal(pinMismatch(chosen, 'Palu Barat'), false);
    assert.equal(nearestKecamatan([-0.916, 119.886], kecamatan), 'Palu Selatan');
    // Balaroa, near the store: OpenStreetMap says Ulujadi, the centre says Palu Barat: no false warning.
    assert.equal(pinWarning(chosen, [-0.8981, 119.8595], 'Ulujadi', kecamatan), false);
    assert.equal(pinWarning(chosen, [-0.916, 119.886], 'Palu Selatan', kecamatan), true);
    assert.equal(pinWarning(chosen, [-0.916, 119.886], null, kecamatan), false);
});

test('ORD-16: instant couriers are offered for Palu and its neighbours only', () => {
    assert.equal(instantArea('Palu Barat, Palu, Sulawesi Tengah. 94221'), true);
    assert.equal(instantArea('Sigi Biromaru, Sigi, Sulawesi Tengah. 94364'), true);
    assert.equal(instantArea('Makassar, Makassar, Sulawesi Selatan. 90141'), false);
    assert.equal(instantArea(null), false);
    // ORD-30: kelurahan rows count too, but only in Sulawesi Tengah (a "Palu" elsewhere is not near the store).
    assert.equal(instantArea('Lere, Palu Barat, Palu, Sulawesi Tengah, 94221'), true);
    assert.equal(instantArea('Bora, Sigi Biromaru, Kab. Sigi, Sulawesi Tengah, 94367'), true);
    assert.equal(instantArea('Palu, Pemenang, Kab. Lombok Utara, Nusa Tenggara Barat, 83352'), false);
});

test('ORD-16: the order delivery type follows the chosen option', () => {
    assert.equal(deliveryFor('pickup', 'instant', 'Palu'), 'pickup');
    assert.equal(deliveryFor('delivery', 'instant', 'Palu'), 'local_delivery');
    assert.equal(deliveryFor('delivery', 'jnt', 'Palu Barat, Palu'), 'intercity');
    assert.equal(deliveryFor('delivery', 'manual', 'Palu Barat, Palu, Sulawesi Tengah. 94221'), 'local_delivery');
    assert.equal(deliveryFor('delivery', 'manual', 'Makassar, Makassar'), 'intercity');
    assert.equal(deliveryFor('delivery', undefined, 'Palu'), '');
    assert.equal(deliveryFor('', 'jnt', 'Palu'), '');
});

test('ORD-16: the map opens on the chosen Palu kecamatan', () => {
    const kecamatan = { 'Palu Barat': [-0.895, 119.856], 'Palu Timur': [-0.885, 119.876] };
    assert.deepEqual(kecamatanCenter('Palu Timur, Palu, Sulawesi Tengah. 94111', kecamatan), [-0.885, 119.876]);
    assert.equal(kecamatanCenter('Makassar, Makassar', kecamatan), null);
});

test('the cheapest charged ongkir is preselected, not the cheapest courier price', () => {
    const options = [
        { id: 'grab', price: 18000, charged: 18000 },
        { id: 'gojek', price: 20500, charged: 17000 },
    ];
    assert.equal(cheapest(options).id, 'gojek');
    assert.equal(cheapest([]), null);
});

test('the discount line names the store and only appears with a discount', () => {
    assert.equal(discountText({ discount: 3500, percent: 15 }), 'Potongan ongkir 15% dari Qammaris');
    assert.equal(discountText({ discount: 0, percent: 0 }), '');
});

test('MEMBER-01: free member ongkir reads "Gratis" with the benefit name, not a 100% discount', () => {
    const free = { price: 20500, charged: 0, discount: 20500, percent: 100, benefit: 'Benefit Gold' };
    assert.equal(discountText(free), 'Benefit Gold');
    assert.equal(chargedText(free), 'Gratis');
    assert.equal(chargedText({ charged: 17000, benefit: null }), 'Rp 17.000');
    assert.equal(chargedText({ charged: 0, benefit: null }), 'Rp 0');
});

test('MEMBER-01: an instant price request carries the number and kelurahan only with member benefits on', () => {
    const pin = [-0.8951, 119.8561];
    const plain = { mode: 'instant', latitude: -0.8951, longitude: 119.8561 };
    assert.deepEqual(instantRequest(pin), plain);
    assert.deepEqual(instantRequest(pin, { memberBenefits: false, phone: '0800 0000 0101', kode: '72.71.02.1009' }), plain);
    assert.deepEqual(instantRequest(pin, { memberBenefits: true, phone: ' 0800 0000 0101 ', kode: '72.71.02.1009' }), { ...plain, phone: '0800 0000 0101', area_kode: '72.71.02.1009' });
    // A number still being typed, or text that is no number, is not sent.
    assert.deepEqual(instantRequest(pin, { memberBenefits: true, phone: '0800', kode: null }), plain);
    assert.deepEqual(instantRequest(pin, { memberBenefits: true, phone: 'x'.repeat(30) + '12345678' }), plain);
});

test('MEMBER-01: the instant couriers are priced again only when the number or kelurahan really changed', () => {
    assert.equal(memberState('0800 0000 0101', '72.71.02.1009'), memberState('0800-0000-0101', '72.71.02.1009'));
    assert.notEqual(memberState('080000000101', '72.71.02.1009'), memberState('080000000202', '72.71.02.1009'));
    assert.notEqual(memberState('080000000101', '72.71.02.1009'), memberState('080000000101', undefined));
});

test('MEMBER-03: with "Kirim ke orang lain" member benefits follow the customer\'s own number', () => {
    const field = (extra) => ({ listeners: [], addEventListener(type, listener) { this.listeners.push([type, listener]); }, ...extra });
    const fields = { '#customer_phone': field({ value: '0800 0000 0202' }), '#buyer_phone': field({ value: '' }), '[data-other-buyer]': field({ checked: false }) };
    const form = { querySelector: (selector) => fields[selector] ?? null, querySelectorAll: () => Object.values(fields) };
    assert.equal(buyerNumber(form), '0800 0000 0202');
    fields['[data-other-buyer]'].checked = true;
    assert.equal(buyerNumber(form), '', 'the recipient\'s number is never asked in its place');
    fields['#buyer_phone'].value = '0800 0000 0101';
    assert.equal(buyerNumber(form), '0800 0000 0101');
    // The order link has only the recipient's number.
    assert.equal(buyerNumber({ querySelector: (selector) => (selector === '#customer_phone' ? { value: '0812' } : null) }), '0812');

    let calls = 0;
    onBuyerNumber(form, () => { calls += 1; });
    Object.values(fields).forEach((each) => each.listeners.forEach(([type, listener]) => { assert.equal(type, 'change'); listener(); }));
    assert.equal(calls, 3, 'both numbers and the tick');
});

test('MEMBER-03: the order link sends the recipient typed so far with a price request', () => {
    const fields = { '#customer_name': { value: ' UJI Siti ' }, '#customer_phone': { value: '0800 0000 0101' } };
    const form = { querySelector: (selector) => fields[selector] ?? null };
    assert.deepEqual(typedRecipient(form), { customer_name: 'UJI Siti', customer_phone: '0800 0000 0101' });
    // Not typed yet: sent empty, and the server keeps to what the order has.
    fields['#customer_phone'].value = '';
    assert.deepEqual(typedRecipient(form), { customer_name: 'UJI Siti', customer_phone: '' });
    assert.deepEqual(typedRecipient({ querySelector: () => null }), { customer_name: '', customer_phone: '' });

    // Either of the two can change whose order it is.
    const heard = [];
    onTypedRecipient({
        querySelectorAll: (selectors) => selectors.split(', ').map((selector) => ({ addEventListener: (type, listener) => { heard.push(`${selector} ${type}`); listener(); } })),
    }, () => heard.push('asked'));
    assert.deepEqual(heard, ['#customer_name change', 'asked', '#customer_phone change', 'asked']);
});

test('MEMBER-03: the courier picked last stays chosen at its new price, and never an earlier one', () => {
    const instant = [{ id: 'g2', kind: 'instant', provider: 'grab' }, { id: 's2', kind: 'instant', provider: 'gosend' }];
    const jnt = [{ id: 'j2', kind: 'jnt', provider: 'jnt' }];
    assert.equal(keptCourier({ kind: 'instant', provider: 'gosend' }, instant).id, 's2');
    assert.equal(keptCourier({ kind: 'instant', provider: 'gosend' }, jnt), null, 'another courier was picked after J&T');
    assert.equal(keptCourier({ kind: 'pickup', provider: undefined }, jnt), null);
    assert.equal(keptCourier({ kind: 'instant', provider: 'gosend' }, [instant[0]]), null, 'not offered any more');
    assert.equal(keptCourier(null, jnt), null, 'nothing is chosen for the customer');
});

test('the pin summary shows a rounded distance from the store', () => {
    const km = distanceKm([-0.8981125, 119.8594844], [-0.916, 119.886]);
    assert.ok(km > 3 && km < 4, `distance ${km}`);
    assert.match(pinSummary(km), /^Titik antar dipilih · ±3,\d km dari toko$/);
});

test('our pop-up shows only while the browser would still ask for location', () => {
    assert.equal(locationStep('prompt'), 'ask');
    assert.equal(locationStep('granted'), 'locate');
    assert.equal(locationStep('denied'), 'map-blocked');
    assert.equal(locationStep('unsupported'), 'map');
});

test('every failure keeps a way to order', () => {
    assert.match(reasonText('no_courier', 'instant'), /pilih J&T, atau lanjutkan dengan ongkir dikonfirmasi admin/);
    assert.match(reasonText('no_courier', 'jnt'), /lanjutkan dengan ongkir dikonfirmasi admin/);
    assert.match(reasonText('outside_area', 'instant'), /Palu dan sekitarnya/);
    assert.match(reasonText('anything-else', 'instant'), /Pesanan tetap bisa dikirim/);
});

test('every location outcome tells the customer how to still place the pin', () => {
    assert.match(locationText('denied'), /Geser peta ke titik antar\./);
    assert.match(locationText('denied'), /izinkan Lokasi/);
    assert.match(locationText('unavailable'), /GPS/);
    assert.match(locationText('found'), /Geser peta/);
    assert.equal(locationText(undefined), 'Geser peta sampai pin tepat di titik antar.');
    // ORD-30: customers no longer paste links; with the Google map they are sent to the search above it.
    ['denied', 'unavailable', 'unsupported', 'found', undefined].forEach((outcome) => {
        assert.doesNotMatch(locationText(outcome), /tempel|link|kecamatan/i);
        assert.doesNotMatch(locationText(outcome), /cari alamat/i, 'no search box without Google');
    });
    assert.match(locationText('denied', { search: true }), /Cari alamat di atas, atau geser peta ke titik antar\./);
    assert.equal(locationText(undefined, { search: true }), 'Cari alamat, atau geser peta sampai pin tepat di titik antar.');
});

test('ORD-24: a pasted location gives the pin; a short Sharelok waits for the server', () => {
    assert.deepEqual(pointFromText(' -0.8951234, 119.8561234 '), [-0.8951234, 119.8561234]);
    assert.deepEqual(pointFromText('https://maps.google.com/maps?q=-0.8951%2C119.8561&z=17&hl=en'), [-0.8951, 119.8561]);
    assert.deepEqual(pointFromText('https://www.google.com/maps/place/Toko/@-0.9000,119.8700,17z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d-0.8951!4d119.8561'), [-0.8951, 119.8561], 'the place, not the map centre');
    assert.deepEqual(pointFromText('https://www.google.com/maps/search/-0.8951,+119.8561'), [-0.8951, 119.8561]);
    assert.equal(pointFromText('https://maps.app.goo.gl/AbCdEf123'), null);
    assert.equal(pointFromText('https://evil.example/maps?q=-0.8951,119.8561'), null, 'coordinates only from Google links');
    assert.equal(pointFromText('Jl. Sis Aljufri 12'), null);
    assert.equal(pointFromText('%E0%A4%A'), null);
});

test('ORD-30: the kecamatan of a chosen destination, from a kelurahan row or a Biteship row', () => {
    assert.equal(areaKecamatan({ kode: '72.71.02.1009', label: 'Lere, Palu Barat, Palu, Sulawesi Tengah, 94221' }), 'Palu Barat');
    assert.equal(areaKecamatan({ kode: '72.71.02.1009', label: 'Lere, Palu Barat, Palu', kecamatan: 'Palu Barat' }), 'Palu Barat');
    assert.equal(areaKecamatan({ id: 'IDX', label: 'Palu Barat, Palu, Sulawesi Tengah. 94221' }), 'Palu Barat');
    assert.equal(areaKecamatan(null), '');
    // "Show more" waits until a page is full: 20 kelurahan rows or 10 Biteship rows.
    assert.equal(areaListFull(Array.from({ length: 20 }, () => ({ kode: 'k' }))), true);
    assert.equal(areaListFull(Array.from({ length: 19 }, () => ({ kode: 'k' }))), false);
    assert.equal(areaListFull(Array.from({ length: 10 }, () => ({ id: 'b' }))), true);
    assert.equal(areaListFull([]), false);
});

test('ORD-30: the distance line under the map is rounded to one decimal, and empty without a point', () => {
    assert.match(distanceText([-0.8981125, 119.8594844], [-0.916, 119.886]), /^±3,\d km dari toko$/);
    assert.equal(distanceText(null, [-0.916, 119.886]), '');
});

test('ORD-30: the map search asks Google from three characters and words its states', () => {
    assert.equal(placeSearchState(''), 'idle');
    assert.equal(placeSearchState('  jl '), 'idle');
    assert.equal(placeSearchState('jl.'), 'search');
    assert.equal(placeTexts.locate, 'Gunakan lokasi saya sekarang');
    assert.equal(placeTexts.none, 'Alamat belum ketemu, coba nama jalan terdekat.');
});

test('ORD-30: Google suggestions become rows with a bold main text and a secondary line', () => {
    const prediction = (main, secondary, text) => ({ placePrediction: { mainText: main === null ? null : { text: main }, secondaryText: secondary === null ? null : { text: secondary }, text: { text } } });
    const rows = suggestionRows([
        prediction('Jl. Sis Aljufri', 'Siranindi, Palu Barat, Kota Palu', 'Jl. Sis Aljufri, Siranindi'),
        prediction(null, null, 'Masjid Agung Palu'),
        prediction('Palu', 'Palu', 'Palu'),
        { placePrediction: null },
        prediction('', '', ''),
    ]);
    assert.deepEqual(rows.map(({ main, secondary }) => [main, secondary]), [
        ['Jl. Sis Aljufri', 'Siranindi, Palu Barat, Kota Palu'],
        ['Masjid Agung Palu', ''],
        ['Palu', ''],
    ]);
    assert.ok(rows[0].prediction.mainText, 'the prediction is kept to fetch its location');
    assert.equal(suggestionRows(Array.from({ length: 8 }, (_, n) => prediction(`Tempat ${n}`, 'Palu', ''))).length, 5);
    assert.deepEqual(suggestionRows(undefined), []);
});

test('PAPERBAG-01: a member benefit is asked only for a number that is complete', () => {
    assert.equal(completePhone(' 0800 0000 0101 '), '0800 0000 0101');
    assert.equal(completePhone('+62 800-0000-0101'), '+62 800-0000-0101');
    assert.equal(completePhone('0800 000'), '');
    assert.equal(completePhone('12345678'.repeat(4)), '');
    assert.equal(completePhone(null), '');
});
