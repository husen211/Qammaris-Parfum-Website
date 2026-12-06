import test from 'node:test';
import assert from 'node:assert/strict';
import { NO_PRODUCT, stepFlow, stepSummary } from '../../resources/js/ui/order-create-steps.js';

// The page as the flow sees it: what is chosen, and a log of what it was told to do.
function page({ step = 1, lines = 0, busy = false, invalid = null } = {}) {
    const log = [];
    const state = { step, lines, busy, invalid };
    const view = {
        step: () => state.step,
        busy: () => state.busy,
        lines: () => state.lines,
        invalidIn: (which) => (which === 1 ? state.invalid : null),
        stepOf: (control) => control.step ?? null,
        tell: (text) => log.push(['tell', text]),
        focusSearch: () => log.push(['focus', 'search']),
        show: (to, { quiet = false } = {}) => {
            state.step = to;
            log.push(['show', to, quiet ? 'quiet' : 'heading']);
        },
    };

    return { state, log, flow: stepFlow(view) };
}
const event = (extra = {}) => ({ prevented: false, preventDefault() { this.prevented = true; }, ...extra });

test('the summary of step 1 names the products and the chosen customer', () => {
    assert.equal(stepSummary({ lines: 1, quantity: 1 }), '1 produk · Pelanggan: belum dipilih');
    assert.equal(stepSummary({ lines: 2, quantity: 5, customer: 'Siti Sintetis · 081234567890' }), '2 produk (5 barang) · Pelanggan: Siti Sintetis · 081234567890');
    // After a refused save the page only knows that a customer was chosen.
    assert.equal(stepSummary({ lines: 3, quantity: 3, customer: ' Pelanggan dipilih ' }), '3 produk · Pelanggan dipilih');
    // An emptied quantity field never makes the count smaller than the lines.
    assert.equal(stepSummary({ lines: 2, quantity: 0, customer: '' }), '2 produk · Pelanggan: belum dipilih');
});

test('"Selanjutnya" without a product stays on step 1, says why and puts the cursor in the product search', () => {
    const { state, log, flow } = page();
    assert.equal(flow.next(), false);
    assert.equal(state.step, 1);
    assert.deepEqual(log, [['tell', NO_PRODUCT], ['focus', 'search']]);
});

test('"Selanjutnya" with a product opens step 2 on its heading and clears the reason; the customer is not needed', () => {
    const { state, log, flow } = page({ lines: 2 });
    assert.equal(flow.next(), true);
    assert.equal(state.step, 2);
    assert.deepEqual(log, [['tell', ''], ['show', 2, 'heading']]);
});

test('a quantity the browser would refuse is reported on step 1 instead of blocking the last button unseen', () => {
    let reported = 0;
    const { state, log, flow } = page({ lines: 1, invalid: { reportValidity: () => { reported++; } } });
    assert.equal(flow.next(), false);
    assert.deepEqual([state.step, reported, log.length], [1, 1, 0]);
});

test('"Kembali" returns to step 1 on its heading, and nothing moves while the order is being sent', () => {
    const open = page({ step: 2, lines: 1 });
    assert.equal(open.flow.back(), true);
    assert.deepEqual(open.log, [['show', 1, 'heading']]);

    const sending = page({ step: 2, lines: 1, busy: true });
    assert.equal(sending.flow.back(), false);
    assert.equal(sending.flow.next(), false);
    assert.deepEqual([sending.state.step, sending.log.length], [2, 0]);
});

test('Enter in a step-1 field does not send the form; buttons and composing text keep their Enter', () => {
    const { flow } = page({ lines: 1 });
    const press = (extra) => { const e = event({ key: 'Enter', isComposing: false, ...extra }); flow.keydown(e); return e.prevented; };
    assert.equal(press({ target: { tagName: 'INPUT' } }), true);
    assert.equal(press({ target: { tagName: 'BUTTON' } }), false);
    assert.equal(press({ target: { tagName: 'A' } }), false);
    assert.equal(press({ target: { tagName: 'INPUT' }, isComposing: true }), false);
    assert.equal(press({ target: { tagName: 'INPUT' }, key: 'a' }), false);
});

test('a submit that arrives while step 1 is open is stopped; on step 2 it goes through', () => {
    const first = page({ lines: 1 });
    const stopped = event();
    first.flow.submit(stopped);
    assert.deepEqual([stopped.prevented, first.state.step, first.log.length], [true, 1, 0]);

    const second = page({ step: 2, lines: 1 });
    const sent = event();
    second.flow.submit(sent);
    assert.deepEqual([sent.prevented, second.log.length], [false, 0]);
});

test('a submit from step 2 without any product goes back to step 1 and says why', () => {
    const { state, log, flow } = page({ step: 2 });
    const stopped = event();
    flow.submit(stopped);
    assert.equal(stopped.prevented, true);
    assert.equal(state.step, 1);
    assert.deepEqual(log, [['show', 1, 'quiet'], ['tell', NO_PRODUCT], ['focus', 'search']]);
});

test('a field the browser refuses on the step that is off screen brings that step back', () => {
    const { state, log, flow } = page({ step: 2, lines: 1 });
    flow.invalid({ step: 2 });
    flow.invalid({});
    assert.equal(log.length, 0);
    flow.invalid({ step: 1 });
    assert.deepEqual([state.step, log], [1, [['show', 1, 'quiet']]]);
});
