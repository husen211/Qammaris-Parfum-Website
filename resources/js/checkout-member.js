// MEMBER-03 (Owner 2026-12-24): points and vouchers at the checkout without an account. The customer sends a code from their own
// WhatsApp: the number it came from is proven, is the buyer, and its points and vouchers can be used. This script asks the server how
// far that is, shows it on the card and keeps the picks; the server reads the wallet again when the order is made.
import { formatRupiah } from './checkout-shipping/logic.js';
import { blockedBy, cardState, draftOf, keptPicks, linkOf, ordersForAnother, pickVoucher, pollDelay, savings, withoutPrefix } from './checkout-member/logic.js';

const TAPPED = 'qammaris-member-code';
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
    let timer;

    const onStepTwo = () => form.dataset.checkoutStep === '2';
    const proven = () => ['member', 'not_member'].includes(answer.state);
    const view = () => (misses > 2 ? 'unavailable' : cardState(answer, { tapped: tapped(), resent }));
    const late = () => Date.now() - seenSince > LATE_MS;
    const usable = () => link !== null && link.staleAt > Date.now();

    // The code WhatsApp was opened with; it outlives a reload (private browsing may refuse the storage).
    let code = null;
    try { code = sessionStorage.getItem(TAPPED); } catch { /* only for this page then */ }
    const tapped = () => code;
    const remember = (value) => {
        code = value;
        try { if (value) sessionStorage.setItem(TAPPED, value); else sessionStorage.removeItem(TAPPED); } catch { /* same */ }
    };

    // --- What the server says ---

    const post = (url, body, options) => fetch(url, {
        method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ token: card.dataset.token, ...body }), ...options,
    });
    // One question at a time; only the latest one's answer counts. No answer, an error and an unreadable one are the same.
    const ask = async (url, body) => {
        const current = ++run;
        running = url;
        clearTimeout(timer);
        const limit = new AbortController();
        const stop = setTimeout(() => limit.abort(), ANSWER_LIMIT_MS);
        let next = null;
        try {
            const response = await post(url, body, { signal: limit.signal });
            if (response.ok) next = await response.json();
        } catch { /* no answer */ }
        clearTimeout(stop);
        if (current !== run) return;
        running = null;
        receive(next?.state ? next : { state: 'unavailable' });
    };
    const status = () => ask(card.dataset.status);
    const start = (body) => {
        startedAt = Date.now();

        return ask(card.dataset.start, body);
    };

    const receive = (next) => {
        if (next.state === 'unavailable') {
            // Two missed answers change nothing while the message is on its way, and none do once the number is proven.
            misses = proven() ? 0 : ['waiting', 'hidden'].includes(view()) ? misses + 1 : 3;
        } else {
            misses = 0;
            if (next.state !== 'hidden' || late()) resent = false;
            if (['off', 'ready', 'member', 'not_member'].includes(next.state)) remember(null);
            if (next.state === 'member') picked = keptPicks(goods, next.vouchers, answer.phone === next.phone ? picked : wanted.vouchers);
            answer = next;
            link = linkOf(next, Date.now());
        }
        const tap = busy;
        busy = null;
        render();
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
        if (document.hidden || !onStepTwo() || answer.state === 'loading') return;
        asked = 0;
        seenSince = Date.now();
        if (link || tapped() || view() === 'unavailable') status();
        else prepare();
    };

    // --- WhatsApp ---

    // A phone may drop this page while WhatsApp is open: what is typed goes to the server, which fills the form with it again.
    const sent = () => {
        resent = view() === 'hidden';
        remember(link.code);
        post(card.dataset.start, { draft: draftOf(new FormData(form)) }, { keepalive: true }).catch(() => {});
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
        remember(null);
        releaseBuyer();
        usesPoints = true;
        answer = { state: 'ready' };
        link = null;
        render();
        open.focus({ preventScroll: true });
        start({ fresh: true });
    });

    // --- Whose order it is ---

    const other = form.querySelector('[data-other-buyer]');
    const buyerPhone = form.querySelector('#buyer_phone');
    // What was typed there before the proven number took its place; "Ganti nomor" brings it back.
    let typed = null;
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
        typed ??= { other: other.checked, number: buyerPhone.value };
        if (ordersForAnother(answer.phone, form.querySelector('#customer_phone').value)) setBuyer(true, withoutPrefix(answer.phone_text), true);
        else setBuyer(false, typed.number, false);
    };
    const releaseBuyer = () => {
        if (typed) setBuyer(typed.other, typed.number, false);
        typed = null;
    };
    // Ticked by the customer on step 1: whose number goes there is known already.
    other.addEventListener('change', () => {
        if (filling || !typed) return;
        typed.other = other.checked;
        if (other.checked) setBuyer(true, withoutPrefix(answer.phone_text), true);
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
                || [voucher.count > 1 ? `${voucher.count} voucher` : '', `s.d. ${voucher.until}`].filter(Boolean).join(' · ');
        }
        const { most, used, discount } = savings(goods, answer, picked, usesPoints);
        // Vouchers can cover the goods alone. The row stays in its place then, with nothing left to use points on.
        part('points-row').hidden = points.balance < 1;
        part('use-points').checked = used > 0;
        part('use-points').disabled = most < 1;
        part('points-count').textContent = new Intl.NumberFormat('id-ID').format(most);
        part('points-value').textContent = `-${formatRupiah(most * points.rupiah)}`;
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
            part('phone').textContent = answer.phone_text;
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
    document.addEventListener('visibilitychange', look);
    window.addEventListener('online', look);
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        sending = false;
        status();
    });

    card.dataset.running = '';
    // A try with points that came back says why on the card, which may be below the fold.
    if (!part('error').hidden && onStepTwo()) {
        part('error').scrollIntoView({ block: 'center', behavior: 'instant' });
        part('error').focus({ preventScroll: true });
    }
    status();
}
