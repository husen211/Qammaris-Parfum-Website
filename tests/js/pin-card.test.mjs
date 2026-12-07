// Card #209 (Owner 2026-12-06): the admin's "Titik antar" card. One field and the map under it are the same point.
import assert from 'node:assert/strict';
import test from 'node:test';
import { MAP_MOVE_PIXELS, pasteTexts, pinCard, pinTextIntent, pixelsApart } from '../../resources/js/checkout-shipping/logic.js';

const origin = [-0.8981125, 119.8594844];
const petobo = [-0.9385, 119.9055];
const PETOBO_URL = 'https://www.google.com/maps?q=-0.938500,119.905500';
const SHARELOK = 'https://maps.app.goo.gl/AbCdEfGh1234567';
const config = {
    origin,
    storeRadius: 100,
    serviceArea: { south: -1.2, north: -0.55, west: 119.7, east: 120.1 },
    kecamatan: { 'Palu Selatan': [-0.925, 119.89], 'Palu Barat': [-0.895, 119.845], Mantikulore: [-0.87, 119.9] },
};
const texts = {
    needed: 'Belum ada titik antar. Tempel Sharelok dari customer, atau geser peta ke titik antar.',
    empty: 'Tempel Sharelok, link Google Maps, atau koordinat dari customer; atau geser peta ke titik antar.',
    emptyCustomer: 'Customer memesan kurir sendiri, jadi titik antar tidak wajib.',
    loading: 'Membaca link Sharelok…',
    unreadable: 'Link ini belum terbaca sebagai titik.',
    notPoint: 'Belum terbaca sebagai titik.',
    outside: 'Koordinat harus di Palu dan sekitarnya.',
    store: 'Titik antar jatuh di lokasi toko.',
    failed: 'Link belum bisa dibaca sekarang.',
    ok: 'Titik terbaca: ',
    movedGiven: 'Digeser dari titik yang ditempel; tekan Cari untuk kembali.',
    movedOpened: 'Digeser dari titik tersimpan; tekan Cari untuk kembali.',
    movedPicked: 'Digeser dari alamat yang dipilih; tekan Cari untuk kembali.',
    searchHint: 'Tekan Cari untuk mencari tempat ini di Google Maps.',
};
const tick = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));

/** A stand-in for the map: a centre, a zoom, and the "came to rest" event that every view change fires. */
function fakeMap({ center, zoom }) {
    const listeners = [];
    const map = {
        at: center, level: zoom, views: [],
        center: () => map.at,
        zoom: () => map.level,
        onSettle: (callback) => listeners.push(callback),
        settle: () => listeners.forEach((listener) => listener()),
        // The page sets a view: the map fires its event while the call is still running, as Leaflet does without animation.
        setView: (point, level) => {
            map.views.push([point, level]);
            map.at = point;
            map.level = level;
            map.settle();
        },
        // Staff move the map (a drag, the arrow keys, two fingers).
        dragTo: (point) => {
            map.at = point;
            map.settle();
        },
    };

    return map;
}

/** The card with stand-ins: the field, what `show` painted last, and the reads the server was asked for. */
function cardUi({ value = '', required = true, answers = {}, pause = 5, withMap = true, places = false } = {}) {
    const input = { value };
    const shown = [];
    const asked = [];
    const readLink = (text) => {
        asked.push(text);
        const answer = answers[text];

        return typeof answer === 'function' ? answer() : Promise.resolve(answer ?? null);
    };
    const card = pinCard({ input }, config, texts, { show: (state, text, point) => shown.push({ state, text, point: point ?? null }), readLink, needed: () => required, places, pause, timeout: 200 });
    let map = null;
    if (withMap) {
        map = fakeMap(card.start());
        card.attach(map);
    }

    return { card, input, map, asked, shown, last: () => shown.at(-1) };
}

test('pixels between two points follow the zoom, so "moved" means the same on screen at every zoom', () => {
    const metre = [petobo[0], petobo[1] + 0.00001];
    assert.ok(pixelsApart(petobo, petobo, 17) === 0);
    assert.ok(Math.abs(pixelsApart(petobo, metre, 17) - 0.93) < 0.01);
    assert.ok(Math.abs(pixelsApart(petobo, metre, 18) / pixelsApart(petobo, metre, 17) - 2) < 1e-6);
    assert.ok(pixelsApart(petobo, [petobo[0] + 0.00001, petobo[1]], 17) > 0.9);
});

test('an empty card opens the map on the store and is no pin; a saved pin opens on the pin and is left as it was saved', () => {
    const empty = cardUi();
    assert.deepEqual(empty.map.views, [[origin, 14]]);
    assert.equal(empty.input.value, '');
    assert.equal(empty.shown.length, 0, 'the server already rendered the state; nothing is repainted');

    const saved = cardUi({ value: 'https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z' });
    assert.deepEqual(saved.map.views, [[petobo, 17]]);
    assert.equal(saved.input.value, 'https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z', 'opening the page never rewrites the saved link');
    assert.equal(saved.shown.length, 0);
});

test('a paste moves the map to the point and shows what was read, without asking the server', () => {
    for (const text of ['-0.9385, 119.9055', PETOBO_URL, 'https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z']) {
        const ui = cardUi();
        ui.input.value = text;
        ui.card.refresh();
        assert.deepEqual(ui.map.at, petobo, text);
        assert.equal(ui.map.level, 17);
        assert.deepEqual(ui.last(), { state: 'ok', text: 'Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan', point: petobo });
        assert.equal(ui.input.value, text, 'the map moving because of the paste does not rewrite what was pasted');
        assert.deepEqual(ui.asked, []);
    }
});

test('moving the map writes the point into the field as the saved Google Maps link and updates the result line', () => {
    const ui = cardUi();
    ui.map.dragTo([-0.9251234, 119.8901234]);
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-0.925123,119.890123');
    assert.equal(ui.last().state, 'ok');
    assert.match(ui.last().text, /^Titik terbaca: ±\d,\d km dari toko · sekitar Palu Selatan$/);
    assert.deepEqual(ui.last().point, [-0.925123, 119.890123]);
    assert.equal(ui.map.views.length, 1, 'the map is not moved again by its own move');

    // A pasted link is replaced by where the map was moved to: what the map shows is what is saved.
    ui.input.value = PETOBO_URL;
    ui.card.refresh();
    ui.map.dragTo([-0.94, 119.9]);
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-0.940000,119.900000');
    // Text that was not a point is replaced as well.
    ui.input.value = 'rumah dekat masjid';
    ui.card.refresh();
    assert.equal(ui.last().state, 'error');
    ui.map.dragTo([-0.93, 119.88]);
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-0.930000,119.880000');
    assert.equal(ui.last().state, 'ok');
});

test('the map resting on the store counts as no pin: the field is empty and the card asks for the point', () => {
    const ui = cardUi();
    // Nudged, still on the store.
    ui.map.dragTo([origin[0] + 0.0003, origin[1]]);
    assert.equal(ui.input.value, '');
    assert.deepEqual(ui.last(), { state: 'needed', text: texts.needed, point: null });

    // Moved to the customer, then back onto the store: the pin is gone again, not saved as the store.
    ui.map.dragTo(petobo);
    assert.equal(ui.input.value, PETOBO_URL);
    ui.map.dragTo([origin[0], origin[1] + 0.0002]);
    assert.equal(ui.input.value, '');
    assert.equal(ui.last().state, 'needed');

    // Where the pin is optional the same empty card is not a warning.
    const optional = cardUi({ required: false });
    optional.map.dragTo([origin[0] + 0.0003, origin[1]]);
    assert.deepEqual(optional.last(), { state: 'empty', text: texts.empty, point: null });
});

test('the store pasted as the point, a point outside Palu and unreadable text are refused and leave the map where it is', () => {
    const ui = cardUi({ value: PETOBO_URL });
    for (const [text, message] of [[`${origin[0]}, ${origin[1]}`, texts.store], ['-5.1477, 119.4327', texts.outside], ['rumah dekat masjid', texts.notPoint],
        ['https://www.google.com/maps/place/Petobo', texts.unreadable]]) {
        ui.input.value = text;
        ui.card.refresh();
        assert.deepEqual(ui.last(), { state: 'error', text: message, point: null }, text);
        assert.deepEqual(ui.map.at, petobo, 'the map did not move');
        assert.equal(ui.input.value, text);
    }
    // The map moved outside Palu by hand: the field holds that point and says it cannot be used.
    ui.map.dragTo([-1.5, 119.9]);
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-1.500000,119.900000');
    assert.deepEqual(ui.last(), { state: 'error', text: texts.outside, point: null });
});

test('emptying the field puts the map back on the store, so an empty field never sits under a pin', () => {
    const ui = cardUi({ value: PETOBO_URL });
    ui.input.value = '';
    ui.card.refresh();
    assert.deepEqual(ui.map.at, origin);
    assert.equal(ui.map.level, 14);
    assert.deepEqual(ui.last(), { state: 'needed', text: texts.needed, point: null });
    assert.equal(ui.input.value, '');
});

test('a resize or a zoom around the pin is not a move: the field keeps what it holds', () => {
    const ui = cardUi({ value: '-0.9385, 119.9055' });
    // Half a pixel of rounding after the card changed size.
    ui.map.dragTo([petobo[0], petobo[1] + 0.000005]);
    assert.ok(pixelsApart(ui.map.at, petobo, 17) < MAP_MOVE_PIXELS);
    assert.equal(ui.input.value, '-0.9385, 119.9055');
    assert.equal(ui.shown.length, 0);
    // The page puts the map back exactly after a resize, at the zoom it has.
    ui.map.level = 19;
    ui.card.recentre();
    assert.deepEqual(ui.map.at, petobo);
    assert.equal(ui.map.level, 19);
    assert.equal(ui.input.value, '-0.9385, 119.9055');
    // Zooming in or out with the buttons keeps the centre.
    ui.map.level = 15;
    ui.map.settle();
    assert.equal(ui.input.value, '-0.9385, 119.9055');
    assert.equal(ui.shown.length, 0);
    // "Cari" keeps a closer zoom the staff chose.
    ui.map.level = 19;
    assert.equal(ui.card.search(), 'read');
    assert.equal(ui.map.level, 19);
});

test('a Sharelok is read once with the card busy; the answer becomes the saved link and the map moves there', async () => {
    let release = null;
    const ui = cardUi({ answers: { [SHARELOK]: () => new Promise((resolve) => { release = resolve; }) } });
    ui.input.value = SHARELOK;
    ui.card.refresh();
    assert.deepEqual(ui.last(), { state: 'loading', text: texts.loading, point: null });
    assert.equal(ui.card.state(), 'loading');
    await tick(20);
    assert.deepEqual(ui.asked, [SHARELOK]);
    // "Cari" and Enter while it is read fire nothing more; a map move meanwhile is not taken as the pin.
    assert.equal(ui.card.search(), 'busy');
    ui.map.dragTo([-0.91, 119.87]);
    assert.equal(ui.input.value, SHARELOK);
    assert.deepEqual(ui.asked, [SHARELOK]);

    release(petobo);
    await tick(5);
    assert.equal(ui.input.value, PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);
    assert.deepEqual(ui.last(), { state: 'ok', text: 'Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan', point: petobo });
    // The field now holds coordinates: "Cari" reads them without the server.
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.asked, [SHARELOK]);
});

test('a late Sharelok answer is ignored once the field holds something else', async () => {
    let release = null;
    const ui = cardUi({ answers: { [SHARELOK]: () => new Promise((resolve) => { release = resolve; }) } });
    ui.input.value = SHARELOK;
    ui.card.search();
    await tick(5);
    assert.deepEqual(ui.asked, [SHARELOK]);
    ui.input.value = '-0.925, 119.89';
    ui.card.refresh();
    assert.equal(ui.last().state, 'ok');
    const painted = ui.shown.length;
    release(petobo);
    await tick(10);
    assert.equal(ui.input.value, '-0.925, 119.89');
    assert.deepEqual(ui.map.at, [-0.925, 119.89]);
    assert.equal(ui.shown.length, painted, 'nothing was repainted by the late answer');
});

test('a Sharelok that cannot be read, fails or takes too long ends the busy state with its own line; the map stays', async () => {
    const cases = [[() => Promise.resolve(null), texts.unreadable], [() => Promise.reject(new Error('offline')), texts.failed], [() => new Promise(() => {}), texts.failed]];
    for (const [answer, message] of cases) {
        const ui = cardUi({ value: PETOBO_URL, answers: { [SHARELOK]: answer } });
        ui.input.value = SHARELOK;
        ui.card.search();
        assert.equal(ui.card.state(), 'loading');
        await tick(260);
        assert.deepEqual(ui.last(), { state: 'error', text: message, point: null });
        assert.equal(ui.input.value, SHARELOK);
        assert.deepEqual(ui.map.at, petobo);
        // A move of the map afterwards is the pin again.
        ui.map.dragTo([-0.93, 119.88]);
        assert.equal(ui.last().state, 'ok');
    }
});

test('"Cari" reads the field as it is: empty asks for a paste, a point moves the map back, a Sharelok is read at once', async () => {
    const ui = cardUi({ answers: { [SHARELOK]: petobo } });
    assert.equal(ui.card.search(), 'empty');
    assert.deepEqual(ui.last(), { state: 'error', text: pasteTexts.empty, point: null });
    assert.deepEqual(ui.asked, []);

    ui.input.value = SHARELOK;
    assert.equal(ui.card.search(), 'read');
    await tick(5);
    assert.deepEqual(ui.asked, [SHARELOK], 'no typing pause for "Cari"');
    assert.equal(ui.input.value, PETOBO_URL);
});

test('typing a Sharelok waits a moment before the server is asked; the newest text wins', async () => {
    const ui = cardUi({ pause: 30, answers: { [SHARELOK]: petobo, [SHARELOK + '9']: [-0.925, 119.89] } });
    ui.input.value = SHARELOK;
    ui.card.refresh();
    ui.input.value = SHARELOK + '9';
    ui.card.refresh();
    assert.deepEqual(ui.asked, []);
    await tick(60);
    assert.deepEqual(ui.asked, [SHARELOK + '9']);
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-0.925000,119.890000');
});

test('the card works before its map exists: the point is kept and the map opens on it', () => {
    const ui = cardUi({ withMap: false });
    assert.deepEqual(ui.card.start(), { center: origin, zoom: 14 });
    ui.input.value = '-0.9385, 119.9055';
    ui.card.refresh();
    assert.equal(ui.last().state, 'ok');
    assert.deepEqual(ui.card.start(), { center: petobo, zoom: 17 });
    const map = fakeMap(ui.card.start());
    ui.card.attach(map);
    assert.deepEqual(map.at, petobo);
    assert.equal(ui.input.value, '-0.9385, 119.9055');
});

test('"cara menerima" changing repaints only an empty card', () => {
    let required = false;
    const input = { value: '' };
    const shown = [];
    const card = pinCard({ input }, config, texts, { show: (state, text) => shown.push([state, text]), readLink: async () => null, needed: () => required });
    card.adopt('empty');
    required = true;
    card.markNeeded();
    assert.deepEqual(shown.at(-1), ['needed', texts.needed]);
    input.value = PETOBO_URL;
    card.refresh();
    required = false;
    card.markNeeded();
    assert.equal(shown.at(-1)[0], 'ok');
});

// Card #213 (Owner, after the release): "Cari" did nothing once the map had been moved, because the move rewrites the
// field and "Cari" then read the map's own point. The card now remembers the point staff gave and goes back to it.
const READ_PETOBO = 'Titik terbaca: ±6,8 km dari toko · sekitar Palu Selatan';
const dragged = [-0.94, 119.9];
const DRAGGED_URL = 'https://www.google.com/maps?q=-0.940000,119.900000';

test('pasted coordinates, the map moved, "Cari": the map and the field go back to the pasted point', () => {
    const ui = cardUi();
    ui.input.value = '-0.9385, 119.9055';
    ui.card.refresh();
    ui.map.level = 15;
    ui.map.dragTo(dragged);
    assert.equal(ui.input.value, DRAGGED_URL, 'the field still holds what the map shows: that is what would be saved');
    assert.equal(ui.last().state, 'ok');
    assert.match(ui.last().text, /^Titik terbaca: ±\d,\d km dari toko · sekitar Palu Selatan\. Digeser dari titik yang ditempel; tekan Cari untuk kembali\.$/);
    assert.deepEqual(ui.last().point, dragged);

    assert.equal(ui.card.search(), 'read');
    assert.equal(ui.input.value, PETOBO_URL, 'the pasted point as the link that is saved');
    assert.deepEqual(ui.map.at, petobo);
    assert.equal(ui.map.level, 17, 'close enough to check the pin');
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
    assert.deepEqual(ui.asked, []);

    // Moved a second time: the same point is still the one to go back to.
    ui.map.dragTo([-0.93, 119.88]);
    assert.match(ui.last().text, /Digeser dari titik yang ditempel/);
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.map.at, petobo);
    assert.equal(ui.input.value, PETOBO_URL);
});

test('a Sharelok that was read, the map moved, "Cari": back on the Sharelok\'s point without asking the server again', async () => {
    const ui = cardUi({ answers: { [SHARELOK]: petobo } });
    ui.input.value = SHARELOK;
    assert.equal(ui.card.search(), 'read');
    await tick(5);
    assert.deepEqual(ui.asked, [SHARELOK]);
    ui.map.dragTo(dragged);
    assert.equal(ui.input.value, DRAGGED_URL);
    assert.match(ui.last().text, /Digeser dari titik yang ditempel; tekan Cari untuk kembali\.$/);

    assert.equal(ui.card.search(), 'read');
    await tick(5);
    assert.deepEqual(ui.asked, [SHARELOK], 'no second read');
    assert.equal(ui.input.value, PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
});

test('a page opened on a saved pin, the map moved, "Cari": back on the saved pin, and the line says "tersimpan"', () => {
    const ui = cardUi({ value: PETOBO_URL });
    ui.map.dragTo(dragged);
    assert.equal(ui.input.value, DRAGGED_URL);
    assert.match(ui.last().text, /^Titik terbaca: .*\. Digeser dari titik tersimpan; tekan Cari untuk kembali\.$/);

    assert.equal(ui.card.search(), 'read');
    assert.equal(ui.input.value, PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
    // Still the saved pin after going back: a second move says so again.
    ui.map.dragTo(dragged);
    assert.match(ui.last().text, /Digeser dari titik tersimpan/);
});

test('the map only moved from the store, nothing given: no "digeser" line, and "Cari" leaves the point where it is', () => {
    const ui = cardUi();
    ui.map.dragTo(dragged);
    assert.match(ui.last().text, /^Titik terbaca: ±\d,\d km dari toko · sekitar Palu Selatan$/);
    assert.equal(ui.card.search(), 'read');
    assert.equal(ui.input.value, DRAGGED_URL);
    assert.deepEqual(ui.map.at, dragged);
    assert.match(ui.last().text, /^Titik terbaca: ±\d,\d km dari toko · sekitar Palu Selatan$/);
});

test('something new typed after the map was moved is what "Cari" reads, and it becomes the point to go back to', () => {
    const ui = cardUi();
    ui.input.value = PETOBO_URL;
    ui.card.refresh();
    ui.map.dragTo(dragged);
    ui.input.value = '-0.9251, 119.8901';
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.map.at, [-0.9251, 119.8901]);
    assert.equal(ui.input.value, '-0.9251, 119.8901', 'what staff typed is left as typed');
    assert.doesNotMatch(ui.last().text, /Digeser/);

    ui.map.dragTo(dragged);
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.map.at, [-0.9251, 119.8901], 'back on the new point, not on the first one');
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-0.925100,119.890100');
});

test('the map moved onto the store or outside Palu from a given point: the refusal stays, with the way back', () => {
    const ui = cardUi();
    ui.input.value = PETOBO_URL;
    ui.card.refresh();
    ui.map.dragTo(origin);
    assert.equal(ui.input.value, '', 'the store is no pin');
    assert.deepEqual(ui.last(), { state: 'needed', text: `${texts.needed} ${texts.movedGiven}`, point: null });
    assert.equal(ui.card.search(), 'read', 'the map emptied the field, not staff: "Cari" goes back');
    assert.equal(ui.input.value, PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);

    ui.map.dragTo([-1.5, 119.9]);
    assert.deepEqual(ui.last(), { state: 'error', text: `${texts.outside} ${texts.movedGiven}`, point: null });
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
});

test('what was given is forgotten when staff empty the field or give something that is not a usable point', () => {
    for (const text of ['', 'rumah dekat masjid', `${origin[0]}, ${origin[1]}`, '-1.5, 119.9']) {
        const ui = cardUi();
        ui.input.value = PETOBO_URL;
        ui.card.refresh();
        ui.input.value = text;
        ui.card.refresh();
        ui.map.dragTo(dragged);
        assert.doesNotMatch(ui.last().text, /Digeser/, text);
        ui.card.search();
        assert.deepEqual(ui.map.at, dragged, text);
        assert.equal(ui.input.value, DRAGGED_URL, text);
    }
});

test('the map put back on the given point by hand is not "digeser"; a resize or a zoom never is', () => {
    const ui = cardUi({ value: PETOBO_URL });
    ui.map.dragTo(dragged);
    ui.map.dragTo(petobo);
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
    ui.map.level = 19;
    ui.map.settle();
    ui.card.recentre();
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
});

test('a late Sharelok answer after the map went back to the given point changes nothing', async () => {
    let release = null;
    const ui = cardUi({ answers: { [SHARELOK]: () => new Promise((resolve) => { release = resolve; }) } });
    ui.input.value = PETOBO_URL;
    ui.card.refresh();
    ui.input.value = SHARELOK;
    ui.card.refresh();
    await tick(20);
    // Staff give up on the link and paste the coordinates again; the map is moved and brought back.
    ui.input.value = PETOBO_URL;
    ui.card.refresh();
    ui.map.dragTo(dragged);
    assert.equal(ui.card.search(), 'read');
    release([-0.91, 119.87]);
    await tick(5);
    assert.equal(ui.input.value, PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);
    assert.deepEqual(ui.last(), { state: 'ok', text: READ_PETOBO, point: petobo });
});

test('ORD-30: the admin field tells a paste from words to look up on Google', () => {
    for (const text of ['-0.9385, 119.9055', '-0.9385,119.9055', PETOBO_URL, SHARELOK, 'https://example.com/x', 'www.google.com/maps']) {
        assert.equal(pinTextIntent(text), 'paste', text);
    }
    assert.equal(pinTextIntent('Masjid Agung Palu'), 'search');
    assert.equal(pinTextIntent('Jl. Sis Aljufri 12'), 'search');
    assert.equal(pinTextIntent('  '), 'empty');
    assert.equal(pinTextIntent('jl'), 'short');
});

test('ORD-30: with Google places, words in the field ask for "Cari" instead of an error; without, they stay unreadable', () => {
    const plain = cardUi();
    plain.input.value = 'Masjid Agung Palu';
    plain.card.refresh();
    assert.equal(plain.last().state, 'error');
    assert.equal(plain.card.search(), 'read');

    const ui = cardUi({ places: true });
    ui.input.value = 'Masjid Agung Palu';
    ui.card.refresh();
    assert.deepEqual(ui.last(), { state: 'empty', text: texts.searchHint, point: null });
    assert.equal(ui.card.search(), 'places', 'the page then shows Google suggestions');
    assert.deepEqual(ui.map.views, [[origin, 14]], 'the map waits for a suggestion to be picked');
    assert.deepEqual(ui.asked, [], 'words are never sent to the Sharelok reader');

    // A paste still reads as before.
    ui.input.value = '-0.9385, 119.9055';
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.map.at, petobo);
});

test('ORD-30: a picked suggestion is taken like pasted coordinates, and "Cari" comes back to it after a drag', () => {
    const ui = cardUi({ places: true });
    ui.input.value = 'Petobo';
    ui.card.search();
    ui.card.choose(petobo);
    assert.equal(ui.input.value, PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);
    assert.equal(ui.map.level, 17);
    assert.equal(ui.last().state, 'ok');

    ui.map.dragTo([-0.93, 119.9]);
    assert.notEqual(ui.input.value, PETOBO_URL);
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.map.at, petobo);
});

test('Owner 2026-12-07: a picked suggestion keeps its name in the field; the saved value is its point', () => {
    const ui = cardUi({ places: true });
    ui.input.value = 'azko palu';
    ui.card.search();
    ui.card.choose(petobo, 'AZKO Living Plaza Palu');
    assert.equal(ui.input.value, 'AZKO Living Plaza Palu');
    assert.equal(ui.card.value(), PETOBO_URL);
    assert.deepEqual(ui.map.at, petobo);
    assert.equal(ui.last().state, 'ok');
    assert.doesNotMatch(ui.last().text, /Digeser/);

    // A drag moves the saved point under the same name, and the line names the way back.
    ui.map.dragTo([-0.93, 119.9]);
    assert.equal(ui.input.value, 'AZKO Living Plaza Palu');
    assert.equal(ui.card.value(), 'https://www.google.com/maps?q=-0.930000,119.900000');
    assert.match(ui.last().text, /Digeser dari alamat yang dipilih/);
    assert.equal(ui.card.search(), 'read');
    assert.deepEqual(ui.map.at, petobo);
    assert.equal(ui.input.value, 'AZKO Living Plaza Palu');
    assert.equal(ui.card.value(), PETOBO_URL);

    // Another way of receiving reads the same point again, not the name.
    ui.card.refresh();
    assert.equal(ui.last().state, 'ok');
    assert.equal(ui.card.value(), PETOBO_URL);

    // Typing replaces the name: the field is what is saved again.
    ui.input.value = '-0.9385, 119.9055';
    ui.card.refresh();
    assert.equal(ui.card.value(), '-0.9385, 119.9055');
});

test('Owner 2026-12-07: a pasted link or a drag without a picked place still writes the link into the field', () => {
    const ui = cardUi({ places: true });
    ui.input.value = PETOBO_URL;
    ui.card.refresh();
    ui.map.dragTo([-0.93, 119.9]);
    assert.equal(ui.input.value, 'https://www.google.com/maps?q=-0.930000,119.900000');
    assert.equal(ui.card.value(), ui.input.value);
    ui.card.choose(petobo);
    assert.equal(ui.input.value, PETOBO_URL);
});
