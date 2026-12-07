/*
 * Card #211 (Owner 2026-12-06): "Minta data ke customer" above the recipient fields of the admin's "Buat pesanan"
 * form. It shows the ready WhatsApp message for the chosen "cara menerima", copies it, and opens a chat when a
 * number is known (the link comes from the server, which owns the number rule). Copying or opening WhatsApp records
 * nothing on the order.
 */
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

/** The message for the chosen "cara menerima"; nothing chosen yet asks like Pengiriman Dalam Kota (key ''). */
export function messageFor(messages, fulfillment) {
    return messages?.[fulfillment ?? ''] ?? messages?.[''] ?? '';
}

/** Only a wa.me chat link is ever put on the button. */
export function usableLink(url) {
    return typeof url === 'string' && url.startsWith('https://wa.me/') ? url : null;
}

export function bindRecipientRequest(root, win = window) {
    const form = root.closest('form');
    if (!form) return;
    const messages = JSON.parse(root.dataset.messages || '{}');
    const control = (name) => form.querySelector(`[name="${name}"]`);
    // ORD-30: "Cara menerima" is a set of radios now (a select elsewhere): the checked one counts.
    const fulfillment = () => form.querySelector('[name="fulfillment"]:checked, select[name="fulfillment"]')?.value ?? '';
    const message = root.querySelector('[data-ask-message]');
    const status = root.querySelector('[data-ask-status]');
    const link = root.querySelector('[data-ask-whatsapp]');
    const noNumber = root.querySelector('[data-ask-no-number]');
    const copy = root.querySelector('[data-ask-copy]');
    // Said again even when the words are the same (a second copy). A timer, not a frame: a tab in the background still gets it.
    const say = (text) => {
        status.textContent = '';
        win.setTimeout(() => { status.textContent = text; }, 40);
    };
    const showLink = (url) => {
        const usable = usableLink(url);
        link.hidden = !usable;
        if (usable) link.href = usable;
        else link.removeAttribute('href');
        noNumber.hidden = Boolean(usable);
    };
    let turn = 0;
    let request = null;
    let timer = null;
    const refreshLink = async () => {
        win.clearTimeout(timer);
        request?.abort();
        const mine = ++turn;
        const phone = control('customer_phone')?.value.trim() ?? '';
        if (phone === '' || !root.open) {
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
            say(ASK_TEXTS.linkFailed);
        }
    };
    const showMessage = () => {
        message.value = messageFor(messages, fulfillment()) || message.value;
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
        say(ASK_TEXTS[result]);
    });
    root.addEventListener('toggle', () => {
        if (!root.open) return;
        showMessage();
        refreshLink();
    });
    form.querySelectorAll('[name="fulfillment"]').forEach((choice) => choice.addEventListener('change', () => {
        showMessage();
        refreshLink();
    }));
    ['input', 'change'].forEach((type) => control('customer_phone')?.addEventListener(type, () => {
        // The old link would open the old number: it goes at once and comes back for the number as typed.
        showLink(null);
        win.clearTimeout(timer);
        timer = win.setTimeout(refreshLink, 500);
    }));
    showMessage();
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-recipient-request]').forEach((root) => bindRecipientRequest(root));
}
