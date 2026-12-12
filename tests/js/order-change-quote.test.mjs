import test from 'node:test';
import assert from 'node:assert/strict';
import { STALE_QUOTE, afterLinesChange, afterNewOngkir, bindStaleQuote } from '../../resources/js/ui/order-change-quote.js';

test('changed products say to price the ongkir again, also when the dropped courier choice was free', () => {
    const note = (detail) => afterLinesChange(detail).note;
    assert.equal(note({ hadQuote: true, fee: 0 }), STALE_QUOTE);
    assert.equal(note({ hadQuote: true, chosen: true, fee: 18000 }), STALE_QUOTE);
    assert.equal(note({ hadQuote: false, fee: 15000 }), STALE_QUOTE);
    // A courier price kept on the order, also a free one (Rp 0), was for the old products.
    assert.equal(note({ savedQuote: true, fee: 0 }), STALE_QUOTE);
    // Nothing to price again: the line stays as it is (a "Pasang titik antar" hint is not wiped).
    assert.equal(note({ hadQuote: false, fee: 0 }), null);
    assert.deepEqual(afterLinesChange({ hadQuote: true, chosen: true, savedQuote: true, pickup: true, fee: 0 }), { note: '', clearFee: false });
});

test('a courier picked on the page empties the ongkir it filled; a typed or kept ongkir stays', () => {
    assert.equal(afterLinesChange({ hadQuote: true, chosen: true, fee: 0 }).clearFee, true);
    assert.equal(afterLinesChange({ hadQuote: true, chosen: false, fee: 0 }).clearFee, false);
    assert.equal(afterLinesChange({ savedQuote: true, fee: 0 }).clearFee, false);
    assert.equal(afterLinesChange({ fee: 15000 }).clearFee, false);
});

test('a typed ongkir or a courier picked again takes the reminder away and nothing else', () => {
    assert.equal(afterNewOngkir(STALE_QUOTE), '');
    assert.equal(afterNewOngkir('Pilih salah satu:'), 'Pilih salah satu:');
});

// The page as the module sees it: the form, the status line, the ongkir field and the courier list.
function page() {
    const target = () => {
        const own = new Map();
        return {
            addEventListener: (type, fn) => own.set(type, fn),
            fire: (type, event = {}) => own.get(type)?.(event),
        };
    };
    const status = { textContent: '' };
    const fee = { ...target(), value: '' };
    const options = target();
    const form = {
        ...target(),
        querySelector: (selector) => ({ '[data-quote-status]': status, '[data-fee]': fee, '[data-quote-options]': options })[selector] ?? null,
    };
    bindStaleQuote(form);
    return { form, status, fee, options };
}

test('the page shows the reminder when lines change and hides it once staff set the ongkir again', () => {
    const { form, status, fee, options } = page();
    // A free courier picked on the page (Rp 0): the field is emptied, so Rp 0 is not saved by accident.
    fee.value = '0';
    form.fire('order:lines-changed', { detail: { hadQuote: true, chosen: true, pickup: false, fee: 0 } });
    assert.equal(status.textContent, STALE_QUOTE);
    assert.equal(fee.value, '');
    fee.fire('input');
    assert.equal(status.textContent, '');

    fee.value = '15.000';
    form.fire('order:lines-changed', { detail: { hadQuote: false, pickup: false, fee: 15000 } });
    assert.equal(status.textContent, STALE_QUOTE);
    assert.equal(fee.value, '15.000');
    options.fire('change');
    // A free courier price kept on the order: reminded, the kept price is not touched.
    fee.value = '0';
    form.fire('order:lines-changed', { detail: { savedQuote: true, pickup: false, fee: 0 } });
    assert.equal(status.textContent, STALE_QUOTE);
    assert.equal(fee.value, '0');
    options.fire('change');
    assert.equal(status.textContent, '');
});
