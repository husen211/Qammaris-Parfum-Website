import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { REPLY_TEXTS, cleanReply, labelKey, locationsIn, missingFields, phonesIn, planFill, readReply, replySummary } from '../../resources/js/ui/recipient-reply.js';
import { ASK_TEXTS, copyMessage, replyFlow } from '../../resources/js/ui/order-recipient-tools.js';

// The labels as the server sends them (RecipientRequestTest keeps this file equal to RecipientRequest::reader()).
const reader = JSON.parse(readFileSync(new URL('../fixtures/recipient-request-fields.json', import.meta.url), 'utf8'));
const read = (text) => readReply(text, reader);
const sharelok = 'https://maps.app.goo.gl/AbCd1234';
const template = (answers = {}) => [
    'Halo Kak, untuk pengiriman pesanannya, mohon lengkapi data berikut ya:', '',
    `Nama penerima:${answers.name ?? ''}`, `No. HP/WA:${answers.phone ?? ''}`, `Alamat lengkap:${answers.address ?? ''}`, `Sharelok:${answers.pin ?? ''}`, '',
    'Untuk Sharelok, buka Google Maps, tekan lama di lokasi antar, pilih Bagikan, lalu tempel link-nya di baris Sharelok.', '', 'Terima kasih, Kak.',
].join('\n');

test('the filled template is read line by line; the message\'s own sentences are never an answer', () => {
    const { values, notes } = read(template({ name: ' Siti Aminah', phone: ' 0812-3456-7890', address: ' Jl. Dewi Sartika No. 5, Birobuli Selatan', pin: ` ${sharelok}` }));
    assert.deepEqual(values, { customer_name: 'Siti Aminah', customer_phone: '0812-3456-7890', address: 'Jl. Dewi Sartika No. 5, Birobuli Selatan', location_url: sharelok });
    assert.deepEqual(notes, []);
});

test('the template sent back empty fills nothing', () => {
    assert.deepEqual(read(template()).values, {});
    // The closing line under an empty "Kode pos:" (blank lines removed by the customer) is not a postcode.
    assert.deepEqual(read('Nama penerima:\nNo. HP/WA:\nAlamat lengkap:\nKode pos:\nTerima kasih, Kak.').values, {});
});

test('odd spacing, case and other spellings of the labels are read', () => {
    const { values } = read('NAMA : budi santoso\nno hp: 081234567890\nAlamat = Jl. Kartini 7\nKodepos : 94111');
    assert.deepEqual(values, { customer_name: 'budi santoso', customer_phone: '081234567890', address: 'Jl. Kartini 7', postcode: '94111' });
    assert.equal(read('Nomor WA: +62 812-3456-7890').values.customer_phone, '+62 812-3456-7890');
    assert.equal(read('*Nama penerima*: *Siti*').values.customer_name, 'Siti');
    assert.equal(labelKey('No. HP/WA'), labelKey('  no hp wa '));
    assert.equal(labelKey('Nomor HP / WA'), 'nomor hp wa');
});

test('numbered and bulleted lines, quote marks and WhatsApp stamps are not part of the answer', () => {
    assert.deepEqual(read('1. Nama penerima: Siti\n2) No HP: 081234567890\n- Alamat: Jl. Kartini 7').values, { customer_name: 'Siti', customer_phone: '081234567890', address: 'Jl. Kartini 7' });
    assert.deepEqual(read('> Nama penerima: Siti\n> Alamat lengkap: Jl. Kartini 7').values, { customer_name: 'Siti', address: 'Jl. Kartini 7' });
    assert.deepEqual(read(`[10.15, 6/12/2026] Siti: Nama penerima: Siti\n[10.16, 6/12/2026] Siti: ${sharelok}`).values, { customer_name: 'Siti', location_url: sharelok });
});

test('an answer on the line below its label is read', () => {
    const { values } = read('Nama penerima:\nSiti Aminah\nNo. HP/WA:\n081234567890\nAlamat lengkap:\nJl. Kartini 7\nSharelok:\nhttps://www.google.com/maps?q=-0.9385,119.9055');
    assert.deepEqual(values, { customer_name: 'Siti Aminah', customer_phone: '081234567890', address: 'Jl. Kartini 7', location_url: 'https://www.google.com/maps?q=-0.9385,119.9055' });
    // A lone number under "Nama penerima:" is the number, not the name.
    assert.deepEqual(read('Nama penerima:\n081234567890').values, { customer_phone: '081234567890' });
});

test('an address that runs over the next lines is kept whole, and ends at a label, an empty line or a lone number', () => {
    assert.equal(read('Alamat lengkap: Jl. Dewi Sartika No. 5\nLorong 2, Birobuli Selatan\ndepan masjid\nKode pos: 94111').values.address, 'Jl. Dewi Sartika No. 5, Lorong 2, Birobuli Selatan, depan masjid');
    assert.equal(read('Alamat: Jl. Kartini 7\n\nmakasih kak').values.address, 'Jl. Kartini 7');
    assert.deepEqual(read('Alamat: Jl. Kartini 7\n081234567890').values, { address: 'Jl. Kartini 7', customer_phone: '081234567890' });
    // Other fields take their own line only.
    assert.equal(read('Nama penerima: Siti\nyang rumah hijau').values.customer_name, 'Siti');
});

test('a location is taken from anywhere: Sharelok, a full Google Maps link, or a coordinate pair', () => {
    assert.deepEqual(read(sharelok).values, { location_url: sharelok });
    assert.deepEqual(read(`ini lokasinya kak ${sharelok}. makasih`).values, { location_url: sharelok });
    assert.deepEqual(read('titiknya -0.9385, 119.9055 ya').values, { location_url: '-0.9385, 119.9055' });
    assert.deepEqual(read('https://maps.google.com/?q=loc:-0.9385,119.9055').values, { location_url: 'https://maps.google.com/?q=loc:-0.9385,119.9055' });
    assert.deepEqual(locationsIn('https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z'), ['https://www.google.com/maps/place/Petobo/@-0.9385,119.9055,17z']);
    // Not Google, not a point: nothing.
    assert.deepEqual(read('https://evil.example/maps?q=-0.9385,119.9055').values, {});
    assert.deepEqual(read('http://maps.app.goo.gl/AbCd1234').values, {});
    assert.deepEqual(read('Sharelok: nanti saya kirim ya kak').values, {});
});

test('two different locations: only the one on the "Sharelok:" line is taken, otherwise none', () => {
    const other = 'https://maps.app.goo.gl/ZzZz9999';
    assert.deepEqual(read(`toko saya ${other}\nSharelok: ${sharelok}`).values, { location_url: sharelok });
    const unsure = read(`${other}\n${sharelok}`);
    assert.deepEqual(unsure.values, {});
    assert.deepEqual(unsure.notes, ['manyLocations']);
    // The same link twice is one location.
    assert.deepEqual(read(`${sharelok}\n${sharelok}`).values, { location_url: sharelok });
});

test('one lone phone number may be the number; two are nobody\'s', () => {
    assert.deepEqual(read('Siti\n081234567890').values, { customer_phone: '081234567890' });
    assert.deepEqual(read('hubungi saya di 0812 3456 7890 ya').values, { customer_phone: '0812 3456 7890' });
    const two = read('081234567890\n085298765432');
    assert.deepEqual(two.values, {});
    assert.deepEqual(two.notes, ['manyPhones']);
    // A second number inside the address is still a second number.
    assert.deepEqual(read('Alamat: Jl. Kartini 7, hubungi 085298765432\n081234567890').notes, ['manyPhones']);
    // A labelled number wins and the others are left alone.
    assert.deepEqual(read('No HP: 081234567890\n085298765432').values, { customer_phone: '081234567890' });
    assert.deepEqual(phonesIn('kode pos 94111, total 1.250.000, koordinat -0.9385, 119.9055'), []);
});

test('without labels nothing is guessed: no name or address from prose', () => {
    const { values, notes } = read('Halo kak, saya Siti, rumah saya di Jl. Kartini 7 dekat masjid, kirim sore ya');
    assert.deepEqual(values, {});
    assert.deepEqual(notes, []);
    assert.equal(replySummary({}, reader), REPLY_TEXTS.unread);
    assert.equal(REPLY_TEXTS.unread, 'Balasan belum terbaca. Isi manual, atau minta customer mengisi format pesan.');
});

test('the pasted text is untrusted: capped, control characters dropped, markup stays plain text', () => {
    const long = `Nama penerima: Siti\n${'x'.repeat(3000)}\nAlamat lengkap: Jl. Di Luar Batas`;
    const cut = read(long);
    assert.deepEqual(cut.values, { customer_name: 'Siti' });
    assert.equal(cut.truncated, true);
    assert.deepEqual(cut.notes, ['truncated']);
    assert.equal(cleanReply('a'.repeat(5000), reader.limit).text.length, 2000);
    assert.equal(reader.limit, 2000);

    assert.equal(read('Nama penerima: Si\u0000ti‮​\u0007').values.customer_name, 'Siti');
    assert.equal(read('Nama penerima: Siti\r\nAlamat lengkap: Jl. Kartini 7\r\n').values.address, 'Jl. Kartini 7');
    const markup = read('Nama penerima: <img src=x onerror=alert(1)>\nAlamat lengkap: <script>alert(1)</script> Jl. Kartini');
    assert.equal(markup.values.customer_name, '<img src=x onerror=alert(1)>');
    assert.equal(markup.values.address, '<script>alert(1)</script> Jl. Kartini');
    // Field lengths of the form hold here too.
    assert.equal(read(`Nama penerima: ${'n'.repeat(300)}`).values.customer_name.length, 100);
    assert.equal(read('Kode pos: 9411').values.postcode, undefined);
    assert.equal(read('Kode pos: 94111 Palu').values.postcode, '94111');
});

test('empty fields are filled, equal ones left, different ones asked about', () => {
    const plan = planFill({ customer_name: 'Siti', customer_phone: '0812-3456-7890', address: 'Jl. Kartini 7', location_url: '-0.9385, 119.9055', postcode: '94111' },
        { customer_name: '', customer_phone: '6281234567890', address: 'Jl. Lama 1', location_url: 'https://www.google.com/maps?q=-0.938500,119.905500' });
    assert.deepEqual(plan.fill, [{ field: 'customer_name', value: 'Siti' }]);
    assert.deepEqual(plan.same.map((entry) => entry.field), ['customer_phone', 'location_url']);
    assert.deepEqual(plan.conflicts, [{ field: 'address', value: 'Jl. Kartini 7', old: 'Jl. Lama 1' }]);
    // A field the form does not have (no postcode here) is left out.
    assert.equal([...plan.fill, ...plan.same, ...plan.conflicts].some((entry) => entry.field === 'postcode'), false);
});

test('the summary says what was filled and what is still missing for the chosen cara menerima', () => {
    assert.equal(replySummary({ filled: ['customer_name', 'customer_phone', 'address'], missing: ['location_url'] }, reader), 'Terisi: nama, nomor HP, alamat. Belum ada: Sharelok.');
    assert.equal(replySummary({ filled: ['customer_name'], kept: ['address'], notes: ['manyPhones'] }, reader), `Terisi: nama. Tidak diganti: alamat. ${REPLY_TEXTS.manyPhones}`);
    const empty = { customer_name: '', customer_phone: '', address: '', postcode: '', location_url: '' };
    assert.deepEqual(missingFields(empty, reader, 'pickup'), ['customer_name', 'customer_phone']);
    assert.deepEqual(missingFields(empty, reader, 'intercity'), ['customer_name', 'customer_phone', 'address', 'postcode']);
    assert.deepEqual(missingFields({ ...empty, customer_name: 'Siti' }, reader, ''), ['customer_phone', 'address', 'location_url']);
    // No "Titik antar" in the form (ongkir otomatis off): it is not asked for.
    assert.deepEqual(missingFields({ customer_name: 'Siti', customer_phone: '08', address: 'x' }, reader, 'local_delivery'), []);
});

// The page as the reader sees it.
function page({ text = '', values = {}, fulfillment = '' } = {}) {
    const state = { text, fulfillment, values: { customer_name: '', customer_phone: '', address: '', postcode: '', location_url: '', ...values } };
    const log = [];
    const view = {
        text: () => state.text,
        values: () => ({ ...state.values }),
        fulfillment: () => state.fulfillment,
        write: (field, value) => {
            // "Titik antar" turns a read link into coordinates, as the real field does.
            state.values[field] = field === 'location_url' && value === sharelok ? 'https://www.google.com/maps?q=-0.938500,119.905500' : value;
            log.push(['write', field, value]);
        },
        say: (words) => log.push(['say', words]),
        ask: (conflicts) => log.push(['ask', conflicts.map((entry) => `${entry.label}: ${entry.old} -> ${entry.value}`)]),
        closeAsk: () => log.push(['closeAsk']),
        focus: (field) => log.push(['focus', field]),
    };

    return { state, log, flow: replyFlow(view, reader), last: (kind) => log.filter((entry) => entry[0] === kind).pop() };
}

test('a reply fills the empty form, says what is missing and puts the cursor there', () => {
    const ui = page({ text: 'Nama penerima: Siti\nNo. HP/WA: 081234567890\nAlamat lengkap: Jl. Kartini 7', fulfillment: 'local_delivery' });
    ui.flow.run();
    assert.deepEqual(ui.state.values, { customer_name: 'Siti', customer_phone: '081234567890', address: 'Jl. Kartini 7', postcode: '', location_url: '' });
    assert.deepEqual(ui.last('say'), ['say', 'Terisi: nama, nomor HP, alamat. Belum ada: Sharelok.']);
    assert.deepEqual(ui.last('focus'), ['focus', 'location_url']);
    assert.equal(ui.state.fulfillment, 'local_delivery', 'cara menerima is the staff\'s choice');
});

test('everything asked for is there: nothing is missing and focus stays', () => {
    const ui = page({ text: template({ name: ' Siti', phone: ' 081234567890', address: ' Jl. Kartini 7', pin: ` ${sharelok}` }) });
    ui.flow.run();
    assert.deepEqual(ui.last('say'), ['say', 'Terisi: nama, nomor HP, alamat, Sharelok.']);
    assert.equal(ui.last('focus'), undefined);
    assert.deepEqual(ui.log.filter((entry) => entry[0] === 'write').pop(), ['write', 'location_url', sharelok]);

    // Read again (the paste, then the button): the link already put into "Titik antar" is not a difference.
    ui.flow.run();
    assert.equal(ui.last('ask'), undefined);
    assert.deepEqual(ui.last('say'), ['say', 'Terisi: nama, nomor HP, alamat, Sharelok.']);
});

test('a different value is never written without asking; "Ganti" writes it, "Biarkan" keeps the old one', () => {
    const text = 'Nama penerima: Siti Aminah\nAlamat lengkap: Jl. Kartini 7';
    const replaced = page({ text, values: { customer_name: 'Budi', customer_phone: '081234567890' }, fulfillment: 'intercity' });
    replaced.flow.run();
    assert.equal(replaced.state.values.customer_name, 'Budi', 'not replaced yet');
    assert.equal(replaced.state.values.address, 'Jl. Kartini 7', 'the empty field is filled at once');
    assert.deepEqual(replaced.last('ask'), ['ask', ['Nama penerima: Budi -> Siti Aminah']]);
    assert.deepEqual(replaced.last('say'), ['say', `Terisi: alamat. ${REPLY_TEXTS.conflict}`]);
    assert.equal(replaced.flow.pending(), true);
    replaced.flow.replace();
    assert.equal(replaced.state.values.customer_name, 'Siti Aminah');
    assert.deepEqual(replaced.last('say'), ['say', 'Terisi: nama, alamat. Belum ada: kode pos.']);
    assert.deepEqual(replaced.last('focus'), ['focus', 'postcode']);
    assert.equal(replaced.flow.pending(), false);

    const kept = page({ text, values: { customer_name: 'Budi' }, fulfillment: 'pickup' });
    kept.flow.run();
    kept.flow.keep();
    assert.equal(kept.state.values.customer_name, 'Budi');
    assert.deepEqual(kept.last('say'), ['say', 'Terisi: alamat. Tidak diganti: nama. Belum ada: nomor HP.']);
    // Answering twice does nothing.
    const writes = kept.log.filter((entry) => entry[0] === 'write').length;
    kept.flow.replace();
    assert.equal(kept.log.filter((entry) => entry[0] === 'write').length, writes);
});

test('nothing read: the form is untouched and the line says what to do', () => {
    const ui = page({ text: 'oke kak nanti saya kirim', values: { customer_name: 'Budi' } });
    ui.flow.run();
    assert.equal(ui.log.some((entry) => entry[0] === 'write'), false);
    assert.deepEqual(ui.last('say'), ['say', REPLY_TEXTS.unread]);
    assert.equal(ui.last('focus'), undefined);

    const two = page({ text: '081234567890\n085298765432' });
    two.flow.run();
    assert.deepEqual(two.last('say'), ['say', `${REPLY_TEXTS.unread} ${REPLY_TEXTS.manyPhones}`]);
});

test('a location found while the order is not Dalam Kota is kept, with a word that it is only used there', () => {
    const ui = page({ text: `Nama penerima: Siti\n${sharelok}`, fulfillment: 'intercity' });
    ui.flow.run();
    assert.notEqual(ui.state.values.location_url, '');
    assert.equal(ui.state.fulfillment, 'intercity');
    assert.match(ui.last('say')[1], /^Terisi: nama, Sharelok\. Belum ada: nomor HP, alamat, kode pos\. Titik antar diisi, tetapi hanya dipakai untuk Pengiriman Dalam Kota\.$/);
});

test('"Salin pesan" copies through the clipboard, and falls back to selecting the text', async () => {
    const copied = [];
    assert.equal(await copyMessage('Halo Kak', { writeText: async (text) => { copied.push(text); } }), 'copied');
    assert.deepEqual(copied, ['Halo Kak']);
    assert.equal(await copyMessage('Halo Kak', { writeText: async () => { throw new Error('denied'); } }), 'select');
    assert.equal(await copyMessage('Halo Kak', undefined), 'select');
    assert.equal(ASK_TEXTS.copied, 'Pesan disalin.');
});
