import test from 'node:test';
import assert from 'node:assert/strict';
import { STALE_QUOTE, afterNewOngkir, bindStaleQuote, staleQuoteNote } from '../../resources/js/ui/order-change-quote.js';

test('changed products say to price the ongkir again, also when the dropped courier choice was free', () => {
    assert.equal(staleQuoteNote({ hadQuote: true, fee: 0 }), STALE_QUOTE);
    assert.equal(staleQuoteNote({ hadQuote: true, fee: 18000 }), STALE_QUOTE);
    assert.equal(staleQuoteNote({ hadQuote: false, fee: 15000 }), STALE_QUOTE);
    // Nothing to price again: the line stays as it is (a "Pasang titik antar" hint is not wiped).
    assert.equal(staleQuoteNote({ hadQuote: false, fee: 0 }), null);
    assert.equal(staleQuoteNote({ hadQuote: true, pickup: true, fee: 0 }), '');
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
    const fee = target();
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
    form.fire('order:lines-changed', { detail: { hadQuote: true, pickup: false, fee: 0 } });
    assert.equal(status.textContent, STALE_QUOTE);
    fee.fire('input');
    assert.equal(status.textContent, '');

    form.fire('order:lines-changed', { detail: { hadQuote: false, pickup: false, fee: 15000 } });
    assert.equal(status.textContent, STALE_QUOTE);
    options.fire('change');
    assert.equal(status.textContent, '');
});
