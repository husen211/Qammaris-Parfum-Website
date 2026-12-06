// Card #209: the map dialog never hands back a pin on the store, and the admin's "Titik antar" field says what it read.
import assert from 'node:assert/strict';
import test from 'node:test';
import { atStore, isShortMapsLink, latestRead, LINK_READ_TIMEOUT, pasteTexts, pinFieldState, pinReadText, reasonText, storePinGuard, usePinState } from '../../resources/js/checkout-shipping/logic.js';

const origin = [-0.8981125, 119.8594844];
const petobo = [-0.9385, 119.9055];
const config = {
    origin,
    storeRadius: 100,
    storeHint: 'Peta masih di lokasi toko. Geser ke lokasi customer dulu.',
    storeMessage: 'Titik antar jatuh di lokasi toko. Tempel Sharelok dari customer atau geser peta ke lokasi customer.',
    serviceArea: { south: -1.2, north: -0.55, west: 119.7, east: 120.1 },
    kecamatan: { 'Palu Selatan': [-0.925, 119.89], 'Palu Barat': [-0.895, 119.845], Mantikulore: [-0.87, 119.9] },
};

/** A stand-in for the dialog's elements and the map: just what the guard touches. */
function dialog(center) {
    const attributes = new Map();
    const listeners = [];
    const parts = {
        button: { setAttribute: (name, value) => attributes.set(name, value), removeAttribute: (name) => attributes.delete(name) },
        hint: { textContent: '' },
        message: { textContent: 'Tempel link Google Maps, atau geser peta.' },
    };
    const map = {
        at: center,
        center: () => map.at,
        onMove: (callback) => listeners.push(callback),
        moveTo: (point) => { map.at = point; listeners.forEach((listener) => listener()); },
    };

    return { ...parts, map, disabled: () => attributes.get('aria-disabled') === 'true' };
}

test('a point counts as on the store only inside the configured radius', () => {
    assert.equal(atStore(origin, origin, 100), true);
    assert.equal(atStore([-0.8973, 119.8594844], origin, 100), true, 'about 90 m north');
    assert.equal(atStore([-0.8969, 119.8594844], origin, 100), false, 'about 135 m north');
    assert.equal(atStore([-0.8969, 119.8594844], origin, 300), true, 'the radius comes from the page config');
    assert.equal(atStore(petobo, origin, 100), false);
    assert.equal(atStore(null, origin, 100), false);
    assert.equal(atStore(origin, origin, 0), false, 'no radius configured: nothing is refused');
});

test('"Pakai titik ini" is unavailable with a hint only while the centre is on the store', () => {
    assert.deepEqual(usePinState(origin, config), { blocked: true, hint: config.storeHint });
    assert.deepEqual(usePinState(petobo, config), { blocked: false, hint: '' });
    assert.deepEqual(usePinState(undefined, config), { blocked: false, hint: '' });
    assert.deepEqual(usePinState(origin, {}), { blocked: false, hint: '' }, 'a page without the guard config behaves as before');
});

test('opened without a pin the map starts on the store: the button waits until the map has left it', () => {
    const ui = dialog(origin);
    const guard = storePinGuard(ui, config);
    guard.watch(ui.map);
    assert.equal(ui.disabled(), true);
    assert.equal(ui.hint.textContent, config.storeHint);

    // Picking it anyway (the button stays focusable and clickable) is refused with the same message as the server.
    assert.equal(guard.allows(), false);
    assert.equal(ui.message.textContent, config.storeMessage);

    // A few metres are not enough; leaving the radius frees the button and clears the hint.
    ui.map.moveTo([-0.8976, 119.8594844]);
    assert.equal(ui.disabled(), true);
    ui.map.moveTo(petobo);
    assert.equal(ui.disabled(), false);
    assert.equal(ui.hint.textContent, '');
    assert.equal(guard.allows(), true);

    // Moving back onto the store blocks it again.
    ui.map.moveTo(origin);
    assert.equal(ui.disabled(), true);
    assert.equal(guard.allows(), false);
});

test('opened on an existing pin the button is available at once', () => {
    const ui = dialog(petobo);
    const guard = storePinGuard(ui, config);
    guard.watch(ui.map);
    assert.equal(ui.disabled(), false);
    assert.equal(ui.hint.textContent, '');
    assert.equal(guard.allows(), true);
    assert.equal(ui.message.textContent, 'Tempel link Google Maps, atau geser peta.', 'the dialog message is left alone');
});

test('before the map has loaded nothing is blocked or announced', () => {
    const ui = dialog(origin);
    const guard = storePinGuard(ui, config);
    assert.equal(guard.update().blocked, false);
    assert.equal(ui.disabled(), false);
});

test('what was read is shown as distance from the store and the nearest kecamatan', () => {
    assert.equal(pinReadText(petobo, origin, config.kecamatan), '±6,8 km dari toko · sekitar Palu Selatan');
    assert.equal(pinReadText([-0.9, 119.87], origin, {}), '±1,2 km dari toko');
});

test('the admin field knows each state of a paste before anything is saved', () => {
    assert.deepEqual(pinFieldState('', config), { kind: 'empty' });
    assert.deepEqual(pinFieldState('   ', config), { kind: 'empty' });
    assert.deepEqual(pinFieldState('-0.9385, 119.9055', config), { kind: 'ok', point: petobo });
    assert.deepEqual(pinFieldState('https://www.google.com/maps?q=-0.938500,119.905500', config), { kind: 'ok', point: petobo });
    // The incident: a pin 2-3 m from the store's own point.
    assert.equal(pinFieldState('https://www.google.com/maps?q=-0.898113,119.859484', config).kind, 'store');
    assert.equal(pinFieldState('-5.1400, 119.4200', config).kind, 'outside');
    // A Sharelok short link carries no coordinates: the server reads it.
    assert.equal(pinFieldState('https://maps.app.goo.gl/AbCdEf123', config).kind, 'short-link');
    assert.equal(pinFieldState('https://maps.app.goo.gl/AbCdEf123?g_st=aw', config).kind, 'short-link');
    assert.equal(pinFieldState('https://www.google.com/maps/place/Petobo', config).kind, 'unreadable');
    assert.equal(pinFieldState('rumah dekat masjid', config).kind, 'unreadable');
    assert.equal(pinFieldState('https://evil.example/maps?q=-0.9385,119.9055', config).kind, 'unreadable');
});

test('only Google short links are sent to the server to be read', () => {
    assert.equal(isShortMapsLink('https://maps.app.goo.gl/AbCdEf123'), true);
    assert.equal(isShortMapsLink(' https://goo.gl/maps/AbCdEf123 '), true);
    assert.equal(isShortMapsLink('http://maps.app.goo.gl/AbCdEf123'), false);
    assert.equal(isShortMapsLink('https://maps.app.goo.gl.evil.example/AbCdEf123'), false);
    assert.equal(isShortMapsLink('https://maps.app.goo.gl/AbCdEf123 lalu teks lain'), false);
});

test('a quote refused for a pin on the store says how to continue', () => {
    assert.match(reasonText('store_pin', 'instant'), /Titik antar jatuh di lokasi toko/);
    assert.match(reasonText('store_pin', 'instant'), /Geser peta/);
});

/** The dialog's paste field and status line, and a record of where the map was sent and which links went to the server. */
const tick = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));
const slowLink = () => {
    const calls = [];
    const readLink = (text, signal) => new Promise((resolve, reject) => {
        calls.push({ text, signal, resolve, reject });
        signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
    });

    return { calls, readLink };
};

test('"Pakai titik ini" waits while a link is read and says why; afterwards the store rule decides again', () => {
    const ui = dialog(petobo);
    const guard = storePinGuard(ui, config);
    guard.watch(ui.map);
    assert.equal(guard.allows(), true);

    guard.reading(true);
    assert.equal(ui.disabled(), true);
    assert.equal(ui.hint.textContent, pasteTexts.wait);
    const before = ui.message.textContent;
    assert.equal(guard.allows(), false, 'the old pin cannot be picked');
    assert.equal(ui.message.textContent, before, 'the reason is said once, above the button');
    // The map moving underneath does not free the button early.
    ui.map.moveTo([-0.87, 119.9]);
    assert.equal(ui.disabled(), true);

    guard.reading(false);
    assert.equal(ui.disabled(), false);
    assert.equal(ui.hint.textContent, '');
    assert.equal(guard.allows(), true);

    // Read onto the store: the wait ends and the store hint takes over.
    guard.reading(true);
    ui.map.moveTo(origin);
    guard.reading(false);
    assert.equal(ui.disabled(), true);
    assert.equal(ui.hint.textContent, config.storeHint);
});

test('the admin field reads one link at a time: busy while it waits, the newest answer only, failure when it ends badly', async () => {
    const { calls, readLink } = slowLink();
    const busy = [];
    const reader = latestRead(readLink, { timeout: 30, onBusy: (on) => busy.push(on) });
    assert.equal(reader.busy(), false);
    const one = reader.read('https://maps.app.goo.gl/Pertama111');
    await tick();
    assert.equal(reader.busy(), true);
    const two = reader.read('https://maps.app.goo.gl/Kedua22222');
    await tick();
    calls[0].resolve(origin);
    assert.equal(await one, null, 'superseded: nothing to show');
    calls[1].resolve(petobo);
    assert.deepEqual(await two, { kind: 'point', point: petobo });
    assert.equal(reader.busy(), false);

    const three = reader.read('https://maps.app.goo.gl/Ketiga3333');
    await tick();
    calls[2].resolve(null);
    assert.deepEqual(await three, { kind: 'unreadable' });
    const four = reader.read('https://maps.app.goo.gl/Keempat444');
    await tick();
    calls[3].reject(new Error('read'));
    assert.deepEqual(await four, { kind: 'failed' });
    assert.deepEqual(await reader.read('https://maps.app.goo.gl/Kelima5555'), { kind: 'failed' }, 'no answer within the time');
    assert.equal(calls[4].signal.aborted, true);

    const six = reader.read('https://maps.app.goo.gl/Keenam6666');
    await tick();
    reader.cancel();
    assert.equal(await six, null);
    assert.equal(reader.busy(), false);
    assert.deepEqual(busy, [true, false, true, false, true, false, true, false, true, false, true, false]);
});

// "Cari" beside the paste field (Owner 2026-12-06): what Enter does, as one obvious button.
