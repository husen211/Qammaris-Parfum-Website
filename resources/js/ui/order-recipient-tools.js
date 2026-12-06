/*
 * Card #211 (Owner 2026-12-06): two helpers above the recipient fields of the admin's "Buat pesanan" form.
 * "Minta data ke customer" shows the ready WhatsApp message for the chosen "cara menerima", copies it, and opens a
 * chat when a number is known (the link comes from the server, which owns the number rule). "Tempel balasan
 * customer" reads the reply back into the fields with recipient-reply.js; it never overwrites without asking.
 * Opening WhatsApp or copying records nothing on the order.
 */
import { REPLY_TEXTS, missingFields, planFill, readReply, replySummary } from './recipient-reply.js';

export const ASK_TEXTS = {
    copied: 'Pesan disalin.',
    select: 'Belum bisa menyalin otomatis. Pesan sudah dipilih, salin dari sini.',
    linkFailed: 'Link WhatsApp belum bisa dibuat. Salin pesannya saja, atau coba lagi.',
};

/** Copies through the clipboard when the browser allows it: 'copied', or 'select' when staff must copy by hand. */
export async function copyMessage(text, clipboard) {
    try {
        if (!clipboard?.writeText) return 'select';
        await clipboard.writeText(text);

        return 'copied';
    } catch {
        return 'select';
    }
}

/**
 * The reply reader's steps, apart from the page. `view` gives: text(), values() (form values by field; undefined for
 * a field the form lacks), fulfillment(), write(field, value), say(text), ask(conflicts) / closeAsk(), focus(field).
 * `run()` reads and fills; with differing values it stops and asks; `replace()` / `keep()` answer.
 */
export function replyFlow(view, reader) {
    const order = Object.keys(reader.fields ?? {});
    const sorted = (fields) => order.filter((field) => fields.includes(field));
    const written = {};
    let pending = null;

    const finish = ({ filled, kept, notes }) => {
        pending = null;
        view.closeAsk();
        const missing = missingFields(view.values(), reader, view.fulfillment());
        const all = [...notes];
        if (filled.includes('location_url') && ['pickup', 'intercity'].includes(view.fulfillment())) all.push('localOnly');
        view.say(replySummary({ filled: sorted(filled), kept: sorted(kept), missing, notes: all }, reader));
        if ((filled.length || kept.length) && missing.length) view.focus(missing[0]);
    };
    const write = ({ field, value }) => {
        written[field] = value;
        view.write(field, value);
    };

    return {
        run: () => {
            const { values, notes } = readReply(view.text(), reader);
            const now = view.values();
            // A link this reader already put into "Titik antar" reads as coordinates there by now: not a difference.
            const again = Object.keys(values).filter((field) => written[field] === values[field] && String(now[field] ?? '').trim() !== '');
            const plan = planFill(Object.fromEntries(Object.entries(values).filter(([field]) => !again.includes(field))), now);
            plan.fill.forEach(write);
            const filled = [...plan.fill, ...plan.same].map((entry) => entry.field).concat(again);
            if (plan.conflicts.length === 0) {
                finish({ filled, kept: [], notes });

                return;
            }
            pending = { conflicts: plan.conflicts, filled, notes };
            view.ask(plan.conflicts.map((entry) => ({ ...entry, label: reader.fields[entry.field].label })));
            view.say([filled.length ? `Terisi: ${sorted(filled).map((field) => reader.fields[field].short).join(', ')}.` : '', REPLY_TEXTS.conflict].filter(Boolean).join(' '));
        },
        replace: () => {
            if (!pending) return;
            const { conflicts, filled, notes } = pending;
            conflicts.forEach(write);
            finish({ filled: [...filled, ...conflicts.map((entry) => entry.field)], kept: [], notes });
        },
        keep: () => {
            if (!pending) return;
            const { conflicts, filled, notes } = pending;
            finish({ filled, kept: conflicts.map((entry) => entry.field), notes });
        },
        pending: () => pending !== null,
    };
}

export function bindRecipientTools(root, win = window) {
    const form = root.closest('form');
    if (!form) return null;
    const doc = win.document;
    const messages = JSON.parse(root.dataset.messages || '{}');
    const reader = JSON.parse(root.dataset.reader || '{}');
    const control = (name) => form.querySelector(`[name="${name}"]`);
    const fulfillment = () => control('fulfillment')?.value ?? '';
    // Said again even when the words are the same (a second copy). A timer, not a frame: a tab in the background still gets it.
    const say = (status, text) => {
        status.textContent = '';
        win.setTimeout(() => { status.textContent = text; }, 40);
    };

    // "Minta data ke customer"
    const ask = root.querySelector('[data-recipient-ask]');
    const message = ask.querySelector('[data-ask-message]');
    const askStatus = ask.querySelector('[data-ask-status]');
    const link = ask.querySelector('[data-ask-whatsapp]');
    const noNumber = ask.querySelector('[data-ask-no-number]');
    const copy = ask.querySelector('[data-ask-copy]');
    const showLink = (url) => {
        const usable = typeof url === 'string' && url.startsWith('https://wa.me/');
        link.hidden = !usable;
        if (usable) link.href = url;
        else link.removeAttribute('href');
        noNumber.hidden = usable;
    };
    let turn = 0;
    let request = null;
    let timer = null;
    const refreshLink = async () => {
        win.clearTimeout(timer);
        request?.abort();
        const mine = ++turn;
        const phone = control('customer_phone')?.value.trim() ?? '';
        if (phone === '' || !ask.open) {
            if (phone === '') showLink(null);

            return;
        }
        request = new win.AbortController();
        try {
            const response = await win.fetch(root.dataset.whatsappUrl, {
                method: 'POST', signal: request.signal, credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name="_token"]')?.value ?? '' },
                body: JSON.stringify({ phone, fulfillment: fulfillment() || null }),
            });
            if (!response.ok) throw new Error('link');
            const answer = await response.json();
            if (mine === turn) showLink(answer.whatsapp_url);
        } catch (error) {
            if (error.name === 'AbortError' || mine !== turn) return;
            showLink(null);
            say(askStatus, ASK_TEXTS.linkFailed);
        }
    };
    const showMessage = () => {
        message.value = messages[fulfillment()] ?? messages[''] ?? message.value;
        // The whole message is on screen, however a narrow phone wraps it.
        message.style.height = 'auto';
        if (message.scrollHeight > 0) message.style.height = `${message.scrollHeight + 2}px`;
    };
    copy.hidden = false;
    copy.addEventListener('click', async () => {
        const result = await copyMessage(message.value, win.navigator.clipboard);
        if (result === 'select') {
            message.focus();
            message.select();
        }
        say(askStatus, ASK_TEXTS[result]);
    });
    ask.addEventListener('toggle', () => {
        if (!ask.open) return;
        showMessage();
        refreshLink();
    });
    control('fulfillment')?.addEventListener('change', () => {
        showMessage();
        refreshLink();
    });
    ['input', 'change'].forEach((type) => control('customer_phone')?.addEventListener(type, () => {
        // The old link would open the old number: it goes at once and comes back for the number as typed.
        showLink(null);
        win.clearTimeout(timer);
        timer = win.setTimeout(refreshLink, 500);
    }));
    showMessage();

    // "Tempel balasan customer"
    const reply = root.querySelector('[data-recipient-reply]');
    const text = reply.querySelector('[data-reply-text]');
    const replyStatus = reply.querySelector('[data-reply-status]');
    const confirm = reply.querySelector('[data-reply-conflict]');
    const list = reply.querySelector('[data-reply-conflict-list]');
    const flow = replyFlow({
        text: () => text.value,
        values: () => Object.fromEntries(Object.keys(reader.fields ?? {}).map((field) => [field, control(field)?.value])),
        fulfillment,
        write: (field, value) => {
            const input = control(field);
            // Untrusted text only ever becomes a field's value.
            input.value = value;
            // "Titik antar" reads it exactly as it reads a paste; the number's chat link follows the field as when typed.
            if (field === 'location_url') input.dispatchEvent(new win.InputEvent('input', { bubbles: true, inputType: 'insertFromPaste' }));
            if (field === 'customer_phone') input.dispatchEvent(new win.Event('change', { bubbles: true }));
        },
        say: (words) => say(replyStatus, words),
        ask: (conflicts) => {
            list.replaceChildren(...conflicts.map((entry) => {
                const item = doc.createElement('li');
                const name = doc.createElement('span');
                name.className = 'font-semibold';
                name.textContent = `${entry.label}: `;
                item.append(name, doc.createTextNode(`"${entry.old}" diganti "${entry.value}"`));

                return item;
            }));
            confirm.hidden = false;
            confirm.querySelector('[data-reply-replace]').focus();
        },
        closeAsk: () => {
            confirm.hidden = true;
            list.replaceChildren();
        },
        focus: (field) => control(field)?.focus(),
    }, reader);
    reply.hidden = false;
    reply.querySelector('[data-reply-fill]').addEventListener('click', () => flow.run());
    // A paste is read at once, after the browser has put it into the box.
    text.addEventListener('paste', () => win.setTimeout(() => flow.run(), 0));
    // Once answered the question is gone; focus rests on the next empty field, or on "Isi dari balasan".
    const settle = (answer) => () => {
        answer();
        if (!doc.activeElement || doc.activeElement === doc.body || confirm.contains(doc.activeElement)) reply.querySelector('[data-reply-fill]').focus();
    };
    confirm.querySelector('[data-reply-replace]').addEventListener('click', settle(flow.replace));
    confirm.querySelector('[data-reply-keep]').addEventListener('click', settle(flow.keep));

    return flow;
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-recipient-tools]').forEach((root) => bindRecipientTools(root));
}
