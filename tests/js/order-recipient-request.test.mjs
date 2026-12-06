import test from 'node:test';
import assert from 'node:assert/strict';
import { ASK_TEXTS, copyMessage, messageFor, usableLink } from '../../resources/js/ui/order-recipient-request.js';

test('"Salin pesan" copies through the clipboard, and falls back to selecting the text', async () => {
    const copied = [];
    assert.equal(await copyMessage('Halo Kak', { writeText: async (text) => { copied.push(text); } }), 'copied');
    assert.deepEqual(copied, ['Halo Kak']);
    assert.equal(await copyMessage('Halo Kak', { writeText: async () => { throw new Error('denied'); } }), 'select');
    assert.equal(await copyMessage('Halo Kak', undefined), 'select');
    assert.equal(ASK_TEXTS.copied, 'Pesan disalin.');
    assert.match(ASK_TEXTS.select, /^Belum bisa menyalin otomatis/);
});

test('the message follows cara menerima; nothing chosen or an unknown choice shows the default one', () => {
    const messages = { '': 'dalam kota', pickup: 'ambil', local_delivery: 'dalam kota', intercity: 'luar kota' };
    assert.equal(messageFor(messages, 'pickup'), 'ambil');
    assert.equal(messageFor(messages, 'intercity'), 'luar kota');
    assert.equal(messageFor(messages, ''), 'dalam kota');
    assert.equal(messageFor(messages, undefined), 'dalam kota');
    assert.equal(messageFor(messages, 'terbang'), 'dalam kota');
    assert.equal(messageFor(undefined, 'pickup'), '');
});

test('"Buka WhatsApp" only ever gets a wa.me chat link', () => {
    assert.equal(usableLink('https://wa.me/6281234567890?text=Halo'), 'https://wa.me/6281234567890?text=Halo');
    for (const other of [null, undefined, '', 'javascript:alert(1)', 'http://wa.me/6281234567890', 'https://wa.me.evil.example/1', 'https://evil.example/?https://wa.me/']) {
        assert.equal(usableLink(other), null);
    }
});
