// MEMBER-03 (Owner 2026-12-24): points and vouchers at the checkout without an account. The customer sends a code from their own
// WhatsApp: the number it came from is proven, is the buyer, and its points and vouchers can be used. This script asks the server how
// far that is, shows it on the card and keeps the picks; the server reads the wallet again when the order is made.
import { formatRupiah } from './checkout-shipping/logic.js';
import { blockedBy, cardState, draftOf, keptPicks, linkOf, ordersForAnother, pickVoucher, pollDelay, savings, withoutPrefix } from './checkout-member/logic.js';
import { phoneText, STEP_SETTLE_MS } from './checkout-steps/logic.js';

const TAPPED = 'qammaris-member-code';
/** Remembered in place of a code, with the number after it: "Ganti nomor" was pressed and the server has not answered yet. */
const GIVEN_UP = 'given-up:';
const LATE_MS = 30000;
const ANSWER_LIMIT_MS = 12000;

const form = document.querySelector('[data-order-checkout][data-checkout-step]');
const card = form?.querySelector('[data-member-card]');
if (card) setup(form, card);

function setup(form, card) {
    const part = (name) => card.querySelector(`[data-member-${name}]`);
    const open = part('open');
    const total = document.querySelector('[data-running-total]');
    const goods = Number(form.querySelector('[data-paperbag-summary]').dataset.subtotal);
    const wanted = JSON.parse(card.dataset.picked);
    // On a phone WhatsApp takes this tab and gives it back; a second tab would stay behind empty.
    const phone = window.matchMedia('(hover: none) and (pointer: coarse)').matches;
    if (!phone) Object.assign(open, { target: '_blank', rel: 'noopener' });

    let answer = { state: 'loading' };
    let misses = 0;
    let link = null;
    let resent = false;
    let picked = [];
    let usesPoints = wanted.points;
    // A tap that waits for its link or for an answer; on a computer with the tab it already opened.
    let busy = null;
    let run = 0;
    let running = null;
    let asked = 0;
    let startedAt = 0;
    let seenSince = Date.now();
    let sending = false;
    let movedAt = -Infinity;
    let timer;

    const onStepTwo = () => form.dataset.checkoutStep === '2';
    const proven = () => ['member', 'not_member'].includes(answer.state);
    const view = () => (misses > 2 ? 'unavailable' : cardState(answer, { tapped: tapped(), resent }));
    const late = () => Date.now() - seenSince > LATE_MS;
    const usable = () => link !== null && link.staleAt > Date.now();

    // The code WhatsApp was opened with, or the number given up; it outlives a reload (private browsing may refuse the storage).
    let code = null;
    try { code = sessionStorage.getItem(TAPPED); } catch { /* only for this page then */ }
    const givenUp = () => (code?.startsWith(GIVEN_UP) ? code.slice(GIVEN_UP.length) : null);
    const tapped = () => (givenUp() ? null : code);
    const remember = (value) => {
        code = value;
        try { if (value) sessionStorage.setItem(TAPPED, value); else sessionStorage.removeItem(TAPPED); } catch { /* same */ }
    };

    // --- What the server says ---

    // No answer, an error and an unreadable one are the same: null.
    const post = async (url, body, options) => {
        const limit = new AbortController();
        const stop = setTimeout(() => limit.abort(), ANSWER_LIMIT_MS);
        try {
            const response = await fetch(url, {
                method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ token: card.dataset.token, ...body }), signal: limit.signal, ...options,
            });

            return response.ok ? await response.json() : null;
        } catch {
            return null;
        } finally {
            clearTimeout(stop);
        }
    };
    // One question at a time; only the latest one's answer counts.
    const ask = async (url, body) => {
        const current = ++run;
        running = url;
        clearTimeout(timer);
        const next = await post(url, body);
        if (current !== run) return;
        running = null;
        // Points may not be on offer at all, so nothing shows before the server has said so; step 2 asks again.
        if (!next?.state && answer.state === 'loading' && !('offered' in card.dataset)) return;
        receive(next?.state ? next : { state: 'unavailable' });
    };
    const start = () => {
        startedAt = Date.now();

        return ask(card.dataset.start, { given_up: givenUp() });
    };
    // The request of "Ganti nomor" can get lost; then every next question is that one again, never one about the old number.
    const status = () => (givenUp() ? start() : ask(card.dataset.status));

    const receive = (next) => {
        if (next.state === 'unavailable') {
            // Two missed answers change nothing while the message is on its way, and none do once the number is proven.
            misses = proven() ? 0 : ['waiting', 'hidden'].includes(view()) ? misses + 1 : 3;
        } else {
            misses = 0;
            if (next.state !== 'hidden' || late()) resent = false;
            if (givenUp() || ['off', 'ready', 'member', 'not_member'].includes(next.state)) remember(null);
            if (next.state === 'member') picked = keptPicks(goods, next.vouchers, answer.phone === next.phone ? picked : wanted.vouchers);
            answer = next;
            link = linkOf(next, Date.now());
        }
        const tap = busy;
        busy = null;
        const height = card.offsetHeight;
        render();
        if (card.offsetHeight !== height) movedAt = performance.now();
        if (proven() && onStepTwo()) fillBuyer();
        if (tap?.opens && link) openLink(tap.tab);
        else tap?.tab?.close();
        prepare();
    };

    // A code is made when step 2 opens and again before it runs out, so the link is there before the tap.
    const prepare = () => {
        clearTimeout(timer);
        if (document.hidden || !onStepTwo()) return;
        const state = view();
        if (['waiting', 'hidden'].includes(state) || (state === 'unavailable' && tapped())) timer = setTimeout(status, misses ? 5000 : pollDelay(asked++));
        else if (['ready', 'expired'].includes(state)) {
            // Never in a row, whatever the server says about its time.
            const wait = Math.max(link ? link.staleAt - Date.now() : 0, startedAt + LATE_MS - Date.now());
            if (wait > 0) timer = setTimeout(start, wait);
            else start();
        }
    };

    // Back on this page or on step 2: ask at once whether the message came in.
    const look = () => {
        if (busy || sending) return;
        clearTimeout(timer);
        // The first question may still be on its way.
        if (document.hidden || !onStepTwo() || (answer.state === 'loading' && running)) return;
        asked = 0;
        seenSince = Date.now();
        if (link || tapped() || ['loading', 'unavailable'].includes(view())) status();
        else prepare();
    };

    // --- What is typed ---

    // A phone may drop this page while WhatsApp is open. From the first tap on, the server has the form as it is now, at most a
    // second old, and fills it in when the page is loaded again (CartController::showCheckout).
    let keeps = 'kept' in card.dataset;
    let kept = null;
    let keepTimer = null;
    const keep = async () => {
        clearTimeout(keepTimer);
        keepTimer = null;
        if (!keeps || sending) return;
        const draft = { ...draftOf(new FormData(form)), checkout_step: form.dataset.checkoutStep };
        const now = JSON.stringify(draft);
        if (now === kept) return;
        kept = now;
        const answered = await post(card.dataset.keep, { draft, at: Date.now() }, { keepalive: true });
        if (answered) keeps = answered.kept;
        else if (kept === now) {
            kept = null;
            keepSoon(5000);
        }
    };
    const keepSoon = (wait = 1000) => { if (keeps) keepTimer ??= setTimeout(keep, wait); };
    ['input', 'change', 'shipping-options', 'checkout-step', 'checkout-total'].forEach((name) => form.addEventListener(name, () => keepSoon()));

    // --- WhatsApp ---

    const sent = () => {
        resent = view() === 'hidden';
        remember(link.code);
        keeps = true;
        keep();
        asked = 0;
        seenSince = Date.now();
        render();
        prepare();
    };
    const openLink = (tab) => {
        const { url } = link;
        sent();
        if (tab) tab.location.replace(url);
        else window.location.assign(url);
    };
    const tap = () => {
        if (busy) return;
        // Only the tap itself may open a tab, so it opens empty until the link is there.
        const tab = phone ? null : window.open('', '_blank');
        if (tab) tab.opener = null;
        if (usable()) return openLink(tab);
        busy = { opens: true, tab };
        render();
        // The code may be on its way already.
        if (running !== card.dataset.start) start();
    };
    open.addEventListener('click', (event) => {
        if (usable()) return sent();
        event.preventDefault();
        tap();
    });
    part('retry').addEventListener('click', () => {
        if (view() === 'expired') return tap();
        busy = {};
        render();
        status();
    });
    part('change').addEventListener('click', () => {
        remember(GIVEN_UP + answer.phone);
        releaseBuyer();
        usesPoints = true;
        answer = { state: 'ready' };
        link = null;
        render();
        open.focus({ preventScroll: true });
        start();
    });

    // --- Whose order it is ---

    const other = form.querySelector('[data-other-buyer]');
    const buyerPhone = form.querySelector('#buyer_phone');
    const provenNumber = () => `+${answer.phone}`;
    // What was typed there before the proven number took its place; "Ganti nomor" brings it back. It goes with the form ("0": no
    // tick), so a page that is loaded again knows it too.
    const typedField = part('typed');
    let typed = typedField.disabled ? null : { other: typedField.value !== '0', number: typedField.value === '0' ? '' : typedField.value };
    const setTyped = (value) => {
        typed = value;
        typedField.disabled = value === null;
        typedField.value = (value?.other && value.number) || '0';
    };
    let filling = false;
    const setBuyer = (isOther, number, locked) => {
        const same = other.checked === isOther && buyerPhone.value === number;
        other.checked = isOther;
        buyerPhone.value = number;
        buyerPhone.readOnly = locked;
        if (same) return;
        // The page, the ongkir, the paperbag and the recap follow the number.
        filling = true;
        other.dispatchEvent(new Event('change', { bubbles: true }));
        filling = false;
    };
    const fillBuyer = () => {
        if (!typed) setTyped({ other: other.checked, number: buyerPhone.value });
        if (ordersForAnother(answer.phone, form.querySelector('#customer_phone').value)) setBuyer(true, withoutPrefix(provenNumber()), true);
        else setBuyer(false, typed.number, false);
    };
    const releaseBuyer = () => {
        const before = typed;
        setTyped(null);
        if (before) setBuyer(before.other, before.number, false);
    };
    // Ticked by the customer on step 1: whose number goes there is known already.
    other.addEventListener('change', () => {
        if (filling || !typed) return;
        if (!proven()) return setTyped(null);
        setTyped({ ...typed, other: other.checked });
        if (other.checked) setBuyer(true, withoutPrefix(provenNumber()), true);
    });

    // --- The card ---

    const say = (text) => { part('status').textContent = text; };
    const rows = new Map();
    const voucherRow = (voucher) => {
        const row = part('voucher-row').content.firstElementChild.cloneNode(true);
        row.querySelector('input').value = voucher.id;
        row.querySelector('[data-voucher-label]').textContent = voucher.label;
        row.querySelector('[data-voucher-value]').textContent = `-${formatRupiah(voucher.value)}`;

        return row;
    };
    const renderWallet = () => {
        const { points, vouchers } = answer;
        // The same rows stay while the customer ticks, and with them the focus.
        if (rows.size !== vouchers.length || vouchers.some((voucher) => !rows.has(voucher.id))) {
            rows.clear();
            vouchers.forEach((voucher) => rows.set(voucher.id, voucherRow(voucher)));
            part('vouchers').replaceChildren(...rows.values());
        }
        for (const voucher of vouchers) {
            const blocked = blockedBy(goods, vouchers, picked, voucher);
            const input = rows.get(voucher.id).querySelector('input');
            input.checked = picked.includes(voucher.id);
            input.disabled = blocked !== '';
            rows.get(voucher.id).querySelector('[data-voucher-note]').textContent = blocked
                || [voucher.count > 1 ? `1 dari ${voucher.count} voucher` : '', `s.d. ${voucher.until}`.replaceAll(' ', '\u00a0')].filter(Boolean).join(' · ');
        }
        const { most, used, discount } = savings(goods, answer, picked, usesPoints);
        // Vouchers can cover the goods alone. The row stays in its place then, with nothing left to use points on.
        part('points-row').hidden = points.balance < 1;
        part('use-points').checked = used > 0;
        part('use-points').disabled = most < 1;
        part('points-count').textContent = most ? new Intl.NumberFormat('id-ID').format(most) : '';
        part('points-value').textContent = most ? `-${formatRupiah(most * points.rupiah)}` : '';
        part('points').value = used;
        part('empty').hidden = points.balance > 0 || vouchers.length > 0;

        return discount;
    };

    const render = () => {
        const state = view();
        const isLate = state === 'waiting' && late();
        const news = card.dataset.state !== state || part('late').hidden === isLate;
        const focused = card.contains(document.activeElement);
        card.dataset.state = state;
        // Nothing to offer; only the reason why a try with points came back stays on the page.
        card.hidden = state === 'off' && part('error').hidden;
        card.querySelectorAll('[data-member-when]').forEach((element) => { element.hidden = !element.dataset.memberWhen.split(' ').includes(state); });
        part('wait').hidden = isLate;
        part('late').hidden = !isLate;
        if (link) open.href = link.url;
        [open, part('retry')].forEach((control) => control.setAttribute('aria-busy', String(busy !== null)));
        if (proven()) {
            part('name').textContent = answer.name ?? '';
            part('tier').textContent = answer.tier ?? '';
            part('phone').textContent = phoneText(provenNumber());
        }
        // Only what is shown is posted.
        part('points').disabled = state !== 'member';
        if (state !== 'member') rows.forEach((row) => { row.querySelector('input').disabled = true; });
        card.dataset.discount = String(state === 'member' ? renderWallet() : 0);
        // The page's own script works out the total and the button.
        form.dispatchEvent(new Event('member-points'));
        if (!news || !onStepTwo()) return;
        say([...card.querySelectorAll('[data-member-say]')].filter((line) => line.offsetParent).map((line) => line.innerText).concat(state === 'member' ? `Total ${total.textContent}` : []).join('. '));
        // The link that had the focus made room for what came next.
        if (focused && !document.activeElement?.offsetParent) part('title').focus({ preventScroll: true });
    };

    // The answer can change the card's size under the finger: a tap just after that was meant for what stood there before.
    card.closest('[data-step-panel]').addEventListener('click', (event) => {
        if (performance.now() - movedAt >= STEP_SETTLE_MS || !event.target.closest('[data-member-card], [data-payment-methods]')) return;
        event.preventDefault();
        event.stopPropagation();
    }, true);
    // Why the last try came back is old news once the customer does something on the card.
    card.addEventListener('click', ({ target }) => { if (target.closest('a, button, input')) part('error').hidden = true; }, true);
    card.addEventListener('change', ({ target }) => {
        if (target === part('use-points')) usesPoints = target.checked;
        else if (target.matches('[data-member-voucher]')) picked = pickVoucher(answer.vouchers, picked, target.value, target.checked);
        else return;
        render();
        say(`Total ${total.textContent}`);
    });

    form.addEventListener('checkout-step', () => {
        if (proven() && onStepTwo()) fillBuyer();
        look();
    });
    // The order is on its way: nothing on the card changes under it. Without an answer it goes on after the page's own limit.
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        run += 1;
        running = null;
        sending = true;
        clearTimeout(timer);
        timer = setTimeout(() => {
            sending = false;
            busy = null;
            look();
        }, 20000);
    });
    document.addEventListener('visibilitychange', () => {
        keep();
        look();
    });
    window.addEventListener('online', look);
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        sending = false;
        status();
    });

    // Loaded again before the server knew about "Ganti nomor": the form came back with the old number.
    if (givenUp()) releaseBuyer();
    // The form can be newer than what the server has: a refused try fills it in with what was sent.
    keepSoon();
    card.dataset.running = '';
    // A try with points that came back says why on the card, which may be below the fold.
    if (!part('error').hidden && onStepTwo()) {
        part('error').scrollIntoView({ block: 'center', behavior: 'instant' });
        part('error').focus({ preventScroll: true });
    }
    status();
}
