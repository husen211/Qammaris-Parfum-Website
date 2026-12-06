// Card #209: the map dialog never hands back a pin on the store, and the admin's "Titik antar" field says what it read.
import assert from 'node:assert/strict';
import test from 'node:test';
import { atStore, isShortMapsLink, latestRead, LINK_READ_TIMEOUT, pasteTexts, pinFieldState, pinPaste, pinReadText, reasonText, storePinGuard, usePinState } from '../../resources/js/checkout-shipping/logic.js';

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
function pasteUi(answers = {}) {
    const attributes = new Map();
    const ui = {
        input: { value: '', setAttribute: (name, value) => attributes.set(name, value), removeAttribute: (name) => attributes.delete(name) },
        status: { textContent: '', dataset: {} },
        moved: [],
        asked: [],
        invalid: () => attributes.get('aria-invalid') === 'true',
    };
    ui.paste = pinPaste(ui, config, {
        pause: 5,
        moveTo: (point) => ui.moved.push(point),
        readLink: async (text) => {
            ui.asked.push(text);
            const answer = answers[text];
            if (answer instanceof Error) throw answer;

            return answer ?? null;
        },
    });
    ui.put = (text, now = true) => {
        ui.input.value = text;

        return ui.paste.handle({ now });
    };

    return ui;
}

test('pasted coordinates or a full Google Maps link move the map at once, without asking the server', async () => {
    const ui = pasteUi();
    assert.equal(await ui.put('-0.9385, 119.9055'), true);
    assert.deepEqual(ui.moved, [petobo]);
    assert.equal(ui.status.textContent, pasteTexts.ok);
    assert.equal(ui.status.dataset.state, 'ok');
    assert.equal(ui.invalid(), false);

    assert.equal(await ui.put('https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z'), true);
    assert.equal(ui.moved.length, 2);
    assert.deepEqual(ui.asked, []);
});

test('a Sharelok short link says it is being read, then moves the map to the point the server answers', async () => {
    const link = 'https://maps.app.goo.gl/AbCdEf123';
    const ui = pasteUi({ [link]: [-0.9385, 119.9055] });
    const done = ui.put(link);
    assert.equal(ui.status.textContent, 'Membaca link…');
    assert.equal(ui.status.dataset.state, 'loading');
    assert.deepEqual(ui.moved, []);
    assert.equal(await done, true);
    assert.deepEqual(ui.asked, [link]);
    assert.deepEqual(ui.moved, [petobo]);
    assert.equal(ui.status.textContent, pasteTexts.ok);
});

test('a link that cannot be read says so and what to do instead; the map stays where it is', async () => {
    const link = 'https://maps.app.goo.gl/TidakAda99';
    const ui = pasteUi({ 'https://maps.app.goo.gl/Gangguan1': new Error('read') });
    assert.equal(await ui.put(link), false);
    assert.equal(ui.status.textContent, pasteTexts.unreadable);
    assert.match(ui.status.textContent, /salin koordinatnya ke sini, atau geser peta/);
    assert.equal(ui.status.dataset.state, 'error');
    assert.equal(ui.invalid(), true);

    // The server could not be reached or refused for now (too many tries): try again, or use the map.
    assert.equal(await ui.put('https://maps.app.goo.gl/Gangguan1'), false);
    assert.equal(ui.status.textContent, pasteTexts.failed);

    // A Google link without coordinates is never sent; plain words are not a point.
    assert.equal(await ui.put('https://www.google.com/maps/place/Petobo'), false);
    assert.equal(ui.status.textContent, pasteTexts.unreadable);
    assert.equal(await ui.put('rumah dekat masjid'), false);
    assert.equal(ui.status.textContent, pasteTexts.notPoint);
    assert.equal(await ui.put('https://evil.example/maps?q=-0.9385,119.9055'), false);
    assert.deepEqual(ui.asked, [link, 'https://maps.app.goo.gl/Gangguan1']);
    assert.deepEqual(ui.moved, []);
});

test('a pasted point on the store or outside Palu is refused with the same words as the server', async () => {
    const ui = pasteUi({ 'https://maps.app.goo.gl/DiToko1234': origin });
    assert.equal(await ui.put('https://www.google.com/maps?q=-0.898113,119.859484'), false);
    assert.equal(ui.status.textContent, config.storeMessage);
    assert.equal(ui.invalid(), true);
    assert.equal(await ui.put('-5.1400, 119.4200'), false);
    assert.equal(ui.status.textContent, 'Titik antar harus di Palu dan sekitarnya.');
    // A Sharelok that leads to the store is refused the same way.
    assert.equal(await ui.put('https://maps.app.goo.gl/DiToko1234'), false);
    assert.equal(ui.status.textContent, config.storeMessage);
    assert.deepEqual(ui.moved, []);

    // Corrected: the error goes away with the next readable paste.
    assert.equal(await ui.put('-0.9385, 119.9055'), true);
    assert.equal(ui.invalid(), false);
});

test('typing waits for a pause before anything is said; emptying the field clears the status at once', async () => {
    const ui = pasteUi();
    const first = ui.put('-0.9', false);
    assert.equal(ui.status.textContent, '', 'no error while still typing');
    const second = ui.put('-0.9385, 119.9055', false);
    assert.equal(await second, true);
    assert.deepEqual(ui.moved, [petobo], 'the unfinished text was never judged');
    assert.equal(await Promise.race([first, new Promise((resolve) => setTimeout(() => resolve('dropped'), 30))]), 'dropped');

    assert.equal(await ui.put('', false), false);
    assert.equal(ui.status.textContent, '');
    assert.equal(ui.status.dataset.state, '');
});

test('an answer for a link that was replaced meanwhile is ignored; opening the dialog again starts clean', async () => {
    const link = 'https://maps.app.goo.gl/Lambat1234';
    let release;
    const ui = pasteUi();
    ui.paste = pinPaste(ui, config, { pause: 5, moveTo: (point) => ui.moved.push(point), readLink: () => new Promise((resolve) => { release = resolve; }) });
    ui.input.value = link;
    const slow = ui.paste.handle({ now: true });
    ui.input.value = '-0.9385, 119.9055';
    assert.equal(await ui.paste.handle({ now: true }), true);
    release([-0.87, 119.9]);
    assert.equal(await slow, false);
    assert.deepEqual(ui.moved, [petobo]);

    ui.paste.clear();
    assert.equal(ui.input.value, '');
    assert.equal(ui.status.textContent, '');
    assert.equal(ui.invalid(), false);
});

// Owner 2026-12-06: while a pasted Sharelok is being read the map still shows the old pin. It is covered and
// "Pakai titik ini" waits; the cover always comes off, and a late answer never moves the map.
const tick = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));
const slowLink = () => {
    const calls = [];
    const readLink = (text, signal) => new Promise((resolve, reject) => {
        calls.push({ text, signal, resolve, reject });
        signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
    });

    return { calls, readLink };
};

test('a Sharelok read covers the map until the answer: cover off, then the map moves, then the message', async () => {
    const link = 'https://maps.app.goo.gl/AbCdEf123';
    const { calls, readLink } = slowLink();
    const events = [];
    const ui = pasteUi();
    ui.status = new Proxy({ dataset: {}, text: '' }, { get: (target, key) => (key === 'textContent' ? target.text : target[key]),
        set: (target, key, value) => { if (key === 'textContent') { target.text = value; events.push(`say:${value}`); } else target[key] = value; return true; } });
    ui.paste = pinPaste(ui, config, { readLink, moveTo: (point) => events.push(`move:${point.join()}`), reading: (on) => events.push(`cover:${on}`) });
    ui.input.value = link;
    const done = ui.paste.handle({ now: true });
    await tick();
    assert.deepEqual(events, ['say:Membaca link…', 'cover:true'], 'nothing moves while the link is read');
    calls[0].resolve(petobo);
    assert.equal(await done, true);
    assert.deepEqual(events.slice(2), ['cover:false', `move:${petobo.join()}`, `say:${pasteTexts.ok}`]);
});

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

test('an unreadable link, a failed request and a link that takes too long all take the cover off and leave the map', async () => {
    const covers = [];
    const moved = [];
    const make = (readLink, timeout) => {
        const ui = pasteUi();
        ui.paste = pinPaste(ui, config, { readLink, timeout, moveTo: (point) => moved.push(point), reading: (on) => covers.push(on) });
        ui.input.value = 'https://maps.app.goo.gl/Lambat1234';

        return ui;
    };
    let ui = make(async () => null);
    assert.equal(await ui.paste.handle({ now: true }), false);
    assert.equal(ui.status.textContent, pasteTexts.unreadable);

    ui = make(async () => { throw new TypeError('Failed to fetch'); });
    assert.equal(await ui.paste.handle({ now: true }), false);
    assert.equal(ui.status.textContent, pasteTexts.failed);

    // No answer at all: the browser gives up a little after the server would have, and aborts the request.
    const slow = slowLink();
    ui = make(slow.readLink, 20);
    assert.equal(await ui.paste.handle({ now: true }), false);
    assert.equal(ui.status.textContent, pasteTexts.failed);
    assert.equal(ui.status.dataset.state, 'error');
    assert.equal(slow.calls[0].signal.aborted, true);
    // A reader that ignores the abort is not waited for either, and its late point is dropped.
    let release;
    ui = make(() => new Promise((resolve) => { release = resolve; }), 20);
    assert.equal(await ui.paste.handle({ now: true }), false);
    release(petobo);
    await tick(5);
    assert.equal(ui.status.textContent, pasteTexts.failed);

    assert.deepEqual(covers, [true, false, true, false, true, false, true, false], 'never left covered');
    assert.deepEqual(moved, []);
    assert.ok(LINK_READ_TIMEOUT > 10000 && LINK_READ_TIMEOUT <= 15000, 'a little above the server\'s ten seconds');
});

test('a second paste while the first link is still being read wins; the late answer moves nothing', async () => {
    const first = 'https://maps.app.goo.gl/Pertama111';
    const second = 'https://maps.app.goo.gl/Kedua22222';
    const { calls, readLink } = slowLink();
    const covers = [];
    const ui = pasteUi();
    ui.paste = pinPaste(ui, config, { readLink, moveTo: (point) => ui.moved.push(point), reading: (on) => covers.push(on) });
    ui.input.value = first;
    const one = ui.paste.handle({ now: true });
    await tick();
    ui.input.value = second;
    const two = ui.paste.handle({ now: true });
    await tick();
    assert.equal(calls[0].signal.aborted, true, 'the first request is cancelled');
    assert.deepEqual(covers, [true, false, true], 'still covered for the second link');
    // The first answer arrives late anyway.
    calls[0].resolve([-0.87, 119.9]);
    assert.equal(await one, false);
    assert.deepEqual(ui.moved, []);
    assert.equal(ui.status.textContent, 'Membaca link…');
    calls[1].resolve(petobo);
    assert.equal(await two, true);
    assert.deepEqual(ui.moved, [petobo]);
    assert.deepEqual(covers, [true, false, true, false]);

    // Emptying the field or opening the dialog again while reading drops the read and uncovers the map.
    ui.input.value = first;
    const three = ui.paste.handle({ now: true });
    await tick();
    ui.paste.clear();
    assert.deepEqual(covers.slice(4), [true, false]);
    calls[2].resolve(petobo);
    assert.equal(await three, false);
    assert.deepEqual(ui.moved, [petobo]);
    assert.equal(ui.status.textContent, '');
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
test('"Cari" gives the same result as Enter for coordinates, a full Google link, a Sharelok and what cannot be used', async () => {
    const link = 'https://maps.app.goo.gl/AbCdEf123';
    const cases = ['-0.9385, 119.9055', 'https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z', link, 'https://maps.app.goo.gl/TidakAda99',
        'rumah dekat masjid', '-0.89808, 119.85953', '-5.1477, 119.4327'];
    for (const text of cases) {
        const byEnter = pasteUi({ [link]: [-0.9385, 119.9055] });
        const byButton = pasteUi({ [link]: [-0.9385, 119.9055] });
        const entered = await byEnter.put(text);
        byButton.input.value = text;
        assert.equal(await byButton.paste.search(), entered, text);
        assert.deepEqual(byButton.moved, byEnter.moved, text);
        assert.deepEqual(byButton.asked, byEnter.asked, text);
        assert.equal(byButton.status.textContent, byEnter.status.textContent, text);
        assert.equal(byButton.status.dataset.state, byEnter.status.dataset.state, text);
        assert.equal(byButton.invalid(), byEnter.invalid(), text);
    }
});

test('"Cari" on an empty field asks nothing, moves nothing and says what to paste', async () => {
    const ui = pasteUi();
    for (const text of ['', '   ']) {
        ui.input.value = text;
        assert.equal(await ui.paste.search(), false);
    }
    assert.equal(ui.status.textContent, 'Tempel link Google Maps atau koordinat dulu.');
    assert.equal(ui.status.textContent, pasteTexts.empty);
    assert.equal(ui.status.dataset.state, 'error');
    assert.deepEqual(ui.asked, []);
    assert.deepEqual(ui.moved, []);
    // Something pasted afterwards takes the line away again.
    assert.equal(await ui.put('-0.9385, 119.9055'), true);
    assert.equal(ui.status.textContent, pasteTexts.ok);
    assert.equal(ui.invalid(), false);
});

test('"Cari" while a link is being read is left alone: one request, and the button knows it is busy', async () => {
    const link = 'https://maps.app.goo.gl/AbCdEf123';
    const ui = pasteUi();
    const asked = [];
    const covers = [];
    let release = null;
    ui.paste = pinPaste(ui, config, {
        moveTo: (point) => ui.moved.push(point), reading: (on) => covers.push(on),
        readLink: (text) => { asked.push(text); return new Promise((resolve) => { release = resolve; }); },
    });
    ui.input.value = link;
    assert.equal(ui.paste.busy(), false);
    const first = ui.paste.search();
    assert.equal(ui.paste.busy(), true);
    assert.equal(await ui.paste.search(), false, 'a second press does nothing');
    assert.equal(await ui.paste.search(), false);
    assert.equal(ui.paste.busy(), true, 'the first read was not cancelled');
    assert.equal(ui.status.textContent, pasteTexts.loading);
    release([-0.9385, 119.9055]);
    assert.equal(await first, true);
    assert.deepEqual(asked, [link]);
    assert.deepEqual(covers, [true, false]);
    assert.deepEqual(ui.moved, [petobo]);
    assert.equal(ui.paste.busy(), false);
});

test('"Cari" brings the map back to the pasted point after it was moved, and a Sharelok already read is not asked for again', async () => {
    const link = 'https://maps.app.goo.gl/AbCdEf123';
    const other = 'https://maps.app.goo.gl/ZyXwVu987';
    const ui = pasteUi({ [link]: [-0.9385, 119.9055], [other]: [-0.925, 119.89] });
    assert.equal(await ui.put(link), true);
    // Staff drag the map away; the field still holds the link.
    ui.moved.push([-0.87, 119.9]);
    assert.equal(await ui.paste.search(), true);
    assert.deepEqual(ui.moved.at(-1), petobo, 'back on the pasted point');
    assert.equal(ui.status.textContent, pasteTexts.ok);
    // Enter does the same, and neither asked the server a second time.
    assert.equal(await ui.put(link), true);
    assert.deepEqual(ui.asked, [link]);
    assert.equal(ui.moved.length, 4);

    // Coordinates come back the same way, with no request at all.
    ui.input.value = '-0.9385, 119.9055';
    assert.equal(await ui.paste.search(), true);
    assert.deepEqual(ui.asked, [link]);

    // Another link is read; the first one is then read again when it returns to the field.
    assert.equal(await ui.put(other), true);
    assert.equal(await ui.put(link), true);
    assert.deepEqual(ui.asked, [link, other, link]);
});

test('a link that could not be read is asked for again by "Cari": only a point that was read is kept', async () => {
    const link = 'https://maps.app.goo.gl/Gangguan1';
    const answers = { [link]: new Error('read') };
    const ui = pasteUi(answers);
    assert.equal(await ui.put(link), false);
    assert.equal(ui.status.textContent, pasteTexts.failed);
    answers[link] = [-0.9385, 119.9055];
    assert.equal(await ui.paste.search(), true);
    assert.deepEqual(ui.asked, [link, link]);
    assert.deepEqual(ui.moved, [petobo]);
});
