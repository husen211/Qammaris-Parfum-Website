import { animateQuantity, flyIntoBasket } from './cart-motion.js';

// Keep successful feedback behind the existing server's availability/quantity validation.
export async function addCartItem(url, payload, token, fetcher = fetch) {
  const response = await fetcher(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
    body: JSON.stringify(payload),
  });
  let data;
  try { data = await response.json(); } catch { throw new Error('Produk belum dapat ditambahkan. Muat ulang halaman dan coba lagi.'); }
  if (!response.ok || !data.success) throw Object.assign(new Error(data.message || 'Produk belum dapat ditambahkan. Coba lagi.'), { soldOut: data.sold_out === true });
  return data;
}

// STOCK-04: the last bottle went to another order. The server now shows this page as sold out, so load it again at
// "Kabari saya" (restock-request.js scrolls there; manual restoration keeps the browser from the old position).
function showSoldOut() {
  window.history.scrollRestoration = 'manual';
  window.history.replaceState(window.history.state, '', '#kabari');
  window.location.reload();
}

export function initProductCart() {
  const button = document.querySelector('[data-add-to-cart]');
  const quantity = document.getElementById('quantity');
  if (!button || !quantity) return;
  const feedback = document.querySelector('[data-cart-feedback]');
  const controls = [...document.querySelectorAll('[data-quantity-change]')];
  // Phone bar (UI-AUDIT-03): a second way to press the same button while it is off screen.
  const sticky = document.querySelector('[data-sticky-cart]');
  const stickyButton = sticky?.querySelector('[data-sticky-cart-button]');
  const stickyError = sticky?.querySelector('[data-sticky-cart-error]');
  const stickyLabels = { idle: 'Tambah ke keranjang', loading: 'Menambahkan…', added: 'Ditambahkan' };
  const showStickyError = message => { if (stickyError) { stickyError.textContent = message; stickyError.hidden = message === ''; } };
  let resetTimer;
  const setPhase = phase => {
    button.dataset.phase = phase;
    button.disabled = phase !== 'idle';
    button.setAttribute('aria-busy', String(phase === 'loading'));
    const labels = { idle: 'Tambah ke keranjang', loading: 'Menambahkan…', added: 'Ditambahkan ke keranjang' };
    button.setAttribute('aria-label', labels[phase]);
    button.querySelectorAll('[data-cart-state]').forEach(element => { element.hidden = element.dataset.cartState !== phase; });
    if (stickyButton) { stickyButton.disabled = phase !== 'idle'; stickyButton.textContent = stickyLabels[phase]; }
    controls.forEach(control => { control.disabled = phase === 'loading' || (control.dataset.quantityChange === '-1' ? quantity.value <= 1 : quantity.value >= 99); });
  };
  controls.forEach(control => control.addEventListener('click', () => {
    const change = Number(control.dataset.quantityChange);
    quantity.value = Math.min(99, Math.max(1, Number(quantity.value) + change));
    animateQuantity(quantity, change);
    controls.forEach(item => { item.disabled = item.dataset.quantityChange === '-1' ? quantity.value <= 1 : quantity.value >= 99; });
  }));
  button.addEventListener('click', async () => {
    if (button.disabled) return;
    clearTimeout(resetTimer);
    setPhase('loading');
    showStickyError('');
    if (feedback) { feedback.textContent = 'Menambahkan produk…'; feedback.classList.remove('text-red-700'); }
    try {
      const data = await addCartItem(button.dataset.cartAddUrl, { variant_id: Number(button.dataset.variantId), quantity: Number(quantity.value) }, document.querySelector('meta[name="csrf-token"]')?.content || '');
      if (Number.isSafeInteger(data.cart_count) && data.cart_count >= 0) window.dispatchEvent(new CustomEvent('qammaris:cart-updated', { detail: { count: data.cart_count } }));
      setPhase('added');
      if (feedback) feedback.textContent = 'Produk ditambahkan. Buka keranjang untuk melanjutkan.';
      // Decoration must never turn a completed mutation into a retry/error.
      try { flyIntoBasket(sticky && !sticky.hidden && stickyButton ? stickyButton : button); } catch { /* Successful addition remains visible without motion. */ }
      resetTimer = setTimeout(() => setPhase('idle'), 1600);
    } catch (error) {
      if (error.soldOut) { showSoldOut(); return; }
      setPhase('idle');
      const message = error.message || 'Produk belum dapat ditambahkan. Coba lagi.';
      if (feedback) { feedback.textContent = message; feedback.classList.add('text-red-700'); }
      showStickyError(message);
    }
  });
  if (sticky && stickyButton && typeof IntersectionObserver !== 'undefined') {
    stickyButton.addEventListener('click', () => button.click());
    // Shown only while the page's own button is out of view; the page keeps room for the bar so it never covers the footer.
    new IntersectionObserver(([entry]) => {
      sticky.hidden = entry.isIntersecting;
      if (sticky.hidden) showStickyError('');
      document.body.style.paddingBottom = sticky.hidden ? '' : `${sticky.offsetHeight}px`;
    }).observe(button);
  }
  window.addEventListener('pageshow', () => { clearTimeout(resetTimer); setPhase('idle'); });
  setPhase('idle');
}

if (typeof document !== 'undefined') initProductCart();
