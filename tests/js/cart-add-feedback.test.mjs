import test from 'node:test';
import assert from 'node:assert/strict';
import { addCartItem, initProductCart } from '../../resources/js/ui/product-cart.js';
import { basketFlightFrames, animateQuantity, flyIntoBasket } from '../../resources/js/ui/cart-motion.js';

test('add feedback uses the real successful server response and preserves quantity/CSRF', async () => {
  const result = await addCartItem('/cart/add', { variant_id: 12, quantity: 2 }, 'synthetic-test-token', async (url, options) => {
    assert.equal(url, '/cart/add');
    assert.equal(options.method, 'POST');
    assert.equal(options.headers['X-CSRF-TOKEN'], 'synthetic-test-token');
    assert.deepEqual(JSON.parse(options.body), { variant_id: 12, quantity: 2 });
    return { ok: true, json: async () => ({ success: true, cart_count: 3 }) };
  });
  assert.equal(result.cart_count, 3);
});

test('sold-out, rejected quantity, expired session and transport errors never return success', async () => {
  for (const message of ['Produk Habis.', 'Jumlah maksimal 99.']) {
    await assert.rejects(addCartItem('/cart/add', {}, '', async () => ({ ok: false, json: async () => ({ success: false, message }) })), { message });
  }
  await assert.rejects(addCartItem('/cart/add', {}, '', async () => ({ ok: false, json: async () => { throw new SyntaxError('HTML'); } })), /Muat ulang/);
  await assert.rejects(addCartItem('/cart/add', {}, '', async () => { throw new Error('offline'); }), /offline/);
});

test('flight travels from product to basket, curves upwards and finishes invisible at target', () => {
  const frames = basketFlightFrames({ x: 200, y: 400 }, { x: 320, y: 30 });
  assert.equal(frames[0].transform, 'translate(200px, 400px) scale(1)');
  assert.match(frames.at(-1).transform, /^translate\(320px, 30px\)/);
  assert.equal(frames.at(-1).opacity, 0);
  const halfway = frames[15].transform.match(/translate\(([\d.]+)px, ([\d.]+)px\)/);
  assert.ok(Number(halfway[2]) < (400 + 30) / 2);
  assert.ok(frames.every(frame => Number.isFinite(frame.offset) && frame.opacity >= 0 && frame.opacity <= 1));
});

test('busy CTA prevents duplicate requests; rejected add restores retry without badge success', async () => {
  const original = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch };
  const handlers = {};
  const pageHandlers = {};
  const events = [];
  const states = ['idle', 'loading', 'added'].map(state => ({ dataset: { cartState: state } }));
  const button = { dataset: { cartAddUrl: '/cart/add', variantId: '12' }, disabled: false,
    setAttribute: (key, value) => { button[key] = value; }, querySelectorAll: () => states,
    addEventListener: (key, callback) => { handlers[key] = callback; } };
  const feedback = { textContent: '', classList: { add() {}, remove() {} } };
  let release;
  let calls = 0;
  globalThis.document = { getElementById: () => ({ value: '2' }), querySelectorAll: () => [],
    querySelector: selector => selector === '[data-add-to-cart]' ? button : selector === '[data-cart-feedback]' ? feedback : null };
  globalThis.window = { addEventListener: (key, callback) => { pageHandlers[key] = callback; }, dispatchEvent: event => events.push(event), matchMedia: () => ({ matches: true }) };
  globalThis.fetch = () => { calls++; return new Promise(resolve => { release = resolve; }); };
  try {
    initProductCart();
    const first = handlers.click();
    await handlers.click();
    assert.equal(calls, 1);
    assert.equal(button.dataset.phase, 'loading');
    assert.equal(button.disabled, true);
    release({ ok: false, json: async () => ({ success: false, message: 'Produk Habis.' }) });
    await first;
    assert.equal(button.dataset.phase, 'idle');
    assert.equal(button.disabled, false);
    assert.equal(feedback.textContent, 'Produk Habis.');
    assert.deepEqual(events, []);
  } finally {
    pageHandlers.pageshow?.();
    for (const [key, value] of Object.entries(original)) {
      if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
    }
  }
});

test('STOCK-04: a sold-out refusal loads the page again at Kabari saya; any other refusal stays on the page', async () => {
  const original = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch };
  const handlers = {};
  const pageHandlers = {};
  const calls = [];
  const button = { dataset: { cartAddUrl: '/cart/add', variantId: '12' }, disabled: false, setAttribute: () => {}, querySelectorAll: () => [],
    addEventListener: (key, callback) => { handlers[key] = callback; } };
  const feedback = { textContent: '', classList: { add() {}, remove() {} } };
  const history = { scrollRestoration: 'auto', state: { kept: 1 }, replaceState: (...args) => calls.push(['replaceState', ...args]) };
  globalThis.document = { getElementById: () => ({ value: '1' }), querySelectorAll: () => [],
    querySelector: selector => selector === '[data-add-to-cart]' ? button : selector === '[data-cart-feedback]' ? feedback : null };
  globalThis.window = { addEventListener: (key, callback) => { pageHandlers[key] = callback; }, dispatchEvent: () => {}, matchMedia: () => ({ matches: true }),
    history, location: { reload: () => calls.push(['reload', history.scrollRestoration]) } };
  const refuse = body => { globalThis.fetch = async () => ({ ok: false, json: async () => ({ success: false, ...body }) }); };
  try {
    initProductCart();
    refuse({ message: 'Stok tidak cukup.', sold_out: false });
    await handlers.click();
    assert.deepEqual(calls, []);
    assert.equal(feedback.textContent, 'Stok tidak cukup.');
    assert.equal(button.dataset.phase, 'idle');

    refuse({ message: 'Stok habis.', sold_out: true });
    await handlers.click();
    assert.deepEqual(calls, [['replaceState', { kept: 1 }, '', '#kabari'], ['reload', 'manual']]);
    assert.equal(button.dataset.phase, 'loading', 'busy until the page is there');
  } finally {
    pageHandlers.pageshow?.();
    for (const [key, value] of Object.entries(original)) {
      if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
    }
  }
});

test('reduced motion skips both quantity animation and the flying overlay', () => {
  const original = { document: globalThis.document, window: globalThis.window };
  globalThis.window = { matchMedia: () => ({ matches: true }) };
  globalThis.document = { querySelector: () => ({}), getElementById: () => null,
    createElement: () => { assert.fail('Reduced motion must not create a flight overlay'); } };
  try {
    const noAnimation = { animate: () => { assert.fail('Reduced motion must not animate'); } };
    animateQuantity(noAnimation, 1);
    flyIntoBasket(noAnimation);
  } finally {
    for (const [key, value] of Object.entries(original)) {
      if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
    }
  }
});

test('phone bar presses the page button, mirrors its state and error, and hides while that button is in view', async () => {
  const original = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch, IntersectionObserver: globalThis.IntersectionObserver };
  const handlers = {};
  const stickyHandlers = {};
  const pageHandlers = {};
  let observed;
  let observerCallback;
  const button = { dataset: { cartAddUrl: '/cart/add', variantId: '12' }, disabled: false,
    setAttribute: () => {}, querySelectorAll: () => [],
    addEventListener: (key, callback) => { handlers[key] = callback; }, click: () => handlers.click() };
  const stickyButton = { disabled: false, textContent: '', addEventListener: (key, callback) => { stickyHandlers[key] = callback; } };
  const stickyError = { textContent: '', hidden: true };
  const sticky = { hidden: true, offsetHeight: 76,
    querySelector: selector => selector === '[data-sticky-cart-button]' ? stickyButton : selector === '[data-sticky-cart-error]' ? stickyError : null };
  const body = { style: { paddingBottom: '' } };
  globalThis.document = { body, getElementById: () => ({ value: '1' }), querySelectorAll: () => [],
    querySelector: selector => selector === '[data-add-to-cart]' ? button : selector === '[data-sticky-cart]' ? sticky : null };
  globalThis.window = { addEventListener: (key, callback) => { pageHandlers[key] = callback; }, dispatchEvent: () => {}, matchMedia: () => ({ matches: true }) };
  globalThis.IntersectionObserver = class { constructor(callback) { observerCallback = callback; } observe(target) { observed = target; } };
  globalThis.fetch = async () => ({ ok: false, json: async () => ({ success: false, message: 'Stok tinggal 1.' }) });
  try {
    initProductCart();
    assert.equal(observed, button);
    assert.equal(stickyButton.textContent, 'Tambah ke keranjang');
    observerCallback([{ isIntersecting: false }]);
    assert.equal(sticky.hidden, false);
    assert.equal(body.style.paddingBottom, '76px');
    await stickyHandlers.click();
    assert.equal(stickyButton.disabled, false);
    assert.equal(stickyError.textContent, 'Stok tinggal 1.');
    assert.equal(stickyError.hidden, false);
    observerCallback([{ isIntersecting: true }]);
    assert.equal(sticky.hidden, true);
    assert.equal(stickyError.hidden, true);
    assert.equal(body.style.paddingBottom, '');
  } finally {
    pageHandlers.pageshow?.();
    for (const [key, value] of Object.entries(original)) {
      if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
    }
  }
});
