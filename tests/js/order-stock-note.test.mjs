import test from 'node:test';
import assert from 'node:assert/strict';
import { bindStockNotes, stockNote } from '../../resources/js/ui/order-stock-note.js';

test('the note shows only above what the order may take, with what other orders still need', () => {
    assert.equal(stockNote({ stock: 2, held: 0, free: 2 }, 2), '');
    assert.equal(stockNote({ stock: 2, held: 0, free: 2 }, 3), 'Stok di sistem 2');
    assert.equal(stockNote({ stock: 0, held: 0, free: 0 }, 1), 'Stok di sistem 0');
    assert.equal(stockNote({ stock: 2, held: 1, free: 1 }, 2), 'Stok di sistem 2, 1 untuk pesanan lain');
    // Packed goods stay the order's own: 3 set aside, none left on the shelf.
    assert.equal(stockNote({ stock: 0, held: 0, free: 3 }, 3), '');
    // No number (App silent, product not in the App), or an empty quantity field: no note.
    assert.equal(stockNote(null, 99), '');
    assert.equal(stockNote(undefined, 99), '');
    assert.equal(stockNote({ stock: 2, held: 0, free: 2 }, Number('')), '');
});

// The list as the module sees it: rows with a quantity, a script window, and the server's answer.
function page(answer) {
    const requests = [];
    let observed = null;
    let onInput = null;
    const win = {
        location: { origin: 'https://toko.test' },
        document: { createElement: () => ({ dataset: {}, textContent: '', setAttribute() {} }) },
        MutationObserver: class {
            constructor(callback) { observed = callback; }
            observe() {}
        },
        fetch: async (url) => {
            requests.push(url.searchParams.getAll('variants[]'));
            const stock = answer(requests.length);
            return stock === null ? { ok: false } : { ok: true, json: async () => ({ stock }) };
        },
    };
    const list = { dataset: { stockUrl: '/admin/orders/product-stock?order=7' }, children: [], addEventListener: (type, fn) => { if (type === 'input') onInput = fn; } };
    const add = (variant, value) => {
        const notes = [];
        const row = { dataset: { variant: String(variant) }, append: (node) => notes.push(node) };
        const quantity = { id: `qty-${variant}`, value: String(value), parentElement: row, setAttribute(name, id) { this[name] = id; } };
        row.querySelector = (selector) => ({ 'input[type="number"]': quantity, '[data-stock-note]': notes[0] })[selector] ?? null;
        list.children.push(row);

        return { quantity, note: () => notes[0]?.textContent ?? null };
    };

    return { list, win, requests, add, changed: () => observed(), type: (row, value) => { row.quantity.value = String(value); onInput(); } };
}

test('a product is asked once when it joins the list and its note follows the quantity', async () => {
    const view = page(() => ({ 11: { stock: 2, held: 0, free: 2 } }));
    const first = view.add(11, 1);
    await bindStockNotes(view.list, view.win);
    assert.deepEqual(view.requests, [['11']]);
    assert.equal(first.note(), '');
    assert.equal(first.quantity['aria-describedby'], 'qty-11-stock');

    view.type(first, 3);
    assert.equal(first.note(), 'Stok di sistem 2');
    view.type(first, 2);
    assert.equal(first.note(), '');

    // Another product joins; the App does not know it. The first is not asked again.
    const second = view.add(12, 5);
    await view.changed();
    assert.deepEqual(view.requests, [['11'], ['12']]);
    assert.equal(second.note(), '');
});

test('no answer means no note, and the next change of the list asks again', async () => {
    const view = page((turn) => (turn === 1 ? null : { 11: { stock: 1, held: 0, free: 1 } }));
    const row = view.add(11, 4);
    await bindStockNotes(view.list, view.win);
    assert.equal(row.note(), '');
    await view.changed();
    assert.equal(row.note(), 'Stok di sistem 1');
});
