// ORD-30 (Owner 2026-12-07): "Cara menerima" in the staff forms (Buat pesanan → Isi sekarang, Data penerima, Ubah
// pesanan) is three large choices instead of a dropdown. Until one is chosen the group is highlighted and address,
// kode pos and the Titik antar card stay hidden; "Buat pesanan" with nothing chosen stops at the group. After a choice
// the pin's point is checked against the instant-courier service area (config `orders.shipping_quotes.service_area`)
// and a notice offers the other choice when they disagree. It never switches by itself: one tap on "Ganti" does.
import { inServiceArea, pointFromText } from '../checkout-shipping/logic.js';

export { inServiceArea };

export const DELIVERIES = ['local_delivery', 'intercity'];

/**
 * What a choice shows (the views mark it with data-show-for): address and the Titik antar card for both deliveries,
 * "Daerah pengiriman" only for luar kota (ORD-33), nothing for pickup or while nothing is chosen.
 */
export function fieldsFor(choice) {
    const delivery = DELIVERIES.includes(choice);

    return { chosen: Boolean(choice), address: delivery, area: choice === 'intercity', pin: delivery };
}

/** Whether an element marked data-show-for="local_delivery intercity" shows for this choice. */
export function showsFor(list, choice) {
    return Boolean(choice) && String(list ?? '').split(/\s+/).includes(choice);
}

/**
 * The notice under the Titik antar card, or null. `labels` are the choices' own labels, so the notice names exactly
 * what staff tap. A point on the store says nothing here: the card itself refuses it.
 */
export function coverageNotice(choice, point, area, labels = {}) {
    if (!point || !area) return null;
    const inside = inServiceArea(point, area);
    if (choice === 'intercity' && inside) {
        return { to: 'local_delivery', text: `Titik ini masih di area kurir instan. Ganti ke ${labels.local_delivery ?? 'Pengiriman Dalam Kota'}?` };
    }
    if (choice === 'local_delivery' && !inside) {
        return { to: 'intercity', text: `Titik ini di luar jangkauan kurir instan. Ganti ke ${labels.intercity ?? 'Kirim ke luar kota'}?` };
    }

    return null;
}

/**
 * ORD-33: Kirim ke luar kota with a "Daerah pengiriman" in Palu, Sigi or Donggala (where every courier needs the pin)
 * offers Pengiriman Dalam Kota. The pin's own notice comes first; this one only when the pin says nothing.
 */
export function areaNotice(choice, nearStore, labels = {}) {
    return choice === 'intercity' && nearStore
        ? { to: 'local_delivery', text: `Daerah ini di sekitar Palu. Ganti ke ${labels.local_delivery ?? 'Pengiriman Dalam Kota'}?` }
        : null;
}

export const CHOICE_TEXTS = {
    missing: 'Pilih cara menerima pesanan.',
};

export function bindFulfillmentChoice(root) {
    const form = root.closest('form');
    if (!form) return;
    const radios = [...root.querySelectorAll('input[type="radio"][name="fulfillment"]')];
    if (!radios.length) return;
    const group = root.querySelector('[data-fulfillment-group]');
    const prompt = root.querySelector('[data-fulfillment-prompt]');
    const error = root.querySelector('[data-fulfillment-error]');
    const labels = Object.fromEntries(radios.map((radio) => [radio.value, radio.dataset.label ?? '']));
    const chosen = () => radios.find((radio) => radio.checked)?.value ?? '';
    const pinField = form.querySelector('[data-pin-field]');
    const pinInput = pinField?.dataset.pinUrl ? document.getElementById(pinField.dataset.pinUrl) : null;
    const area = pinField ? JSON.parse(pinField.dataset.config || '{}').serviceArea ?? null : null;
    const notice = form.querySelector('[data-coverage-notice]');
    const areaInput = form.querySelector('[data-area-kode]');
    const noticeText = notice?.querySelector('[data-coverage-text]');
    const noticeSwitch = notice?.querySelector('[data-coverage-switch]');
    let offer = null;

    const showError = (show) => {
        if (error) error.hidden = !show;
        // One sentence at a time: the error replaces the prompt.
        if (prompt) prompt.hidden = show || Boolean(chosen());
        // ORD-30 review: the radios carry aria-invalid and the fieldset names the error, so a screen reader hears it
        // on the choice itself; the group only shows it (data-invalid).
        if (show) group?.setAttribute('data-invalid', 'true');
        else group?.removeAttribute('data-invalid');
        radios.forEach((radio) => (show ? radio.setAttribute('aria-invalid', 'true') : radio.removeAttribute('aria-invalid')));
        if (error?.id && show) root.setAttribute('aria-describedby', error.id);
        else if (error?.id) root.removeAttribute('aria-describedby');
    };
    const checkCoverage = () => {
        if (!notice) return;
        // Only a point the card shows as read counts; while it is empty, read or refused there is nothing to compare.
        // The saved point is the hidden field order-pin-card.js adds (the visible one may show a picked place's name).
        const pinValue = (pinField?.querySelector('[data-pin-value]') ?? pinInput)?.value;
        const point = pinField && ['ok', 'error'].includes(pinField.dataset.pinState) ? pointFromText(pinValue) : null;
        offer = (pinField?.getClientRects().length ? coverageNotice(chosen(), point, area, labels) : null)
            ?? (areaInput?.value ? areaNotice(chosen(), areaInput.dataset.nearStore === 'true', labels) : null);
        notice.hidden = !offer;
        if (offer && noticeText.textContent !== offer.text) noticeText.textContent = offer.text;
    };
    const sync = () => {
        const choice = chosen();
        if (group) group.dataset.unchosen = choice ? 'false' : 'true';
        if (prompt) prompt.hidden = Boolean(choice);
        if (choice) showError(false);
        form.querySelectorAll('[data-show-for]').forEach((element) => {
            element.hidden = !showsFor(element.dataset.showFor, choice);
        });
        checkCoverage();
    };

    radios.forEach((radio) => radio.addEventListener('change', sync));
    // order-pin-card.js says when what the card shows changes (a paste, a place, the map moved).
    pinField?.addEventListener('pin:shown', checkCoverage);
    // ORD-33: order-area-field.js announces a picked or cleared "Daerah pengiriman" with a change on its input.
    areaInput?.addEventListener('change', checkCoverage);
    noticeSwitch?.addEventListener('click', () => {
        const target = offer && radios.find((radio) => radio.value === offer.to);
        if (!target) return;
        target.checked = true;
        target.dispatchEvent(new Event('change', { bubbles: true }));
        target.focus();
    });
    // "Buat pesanan" with nothing chosen: the group says so and takes the focus; the form is not sent.
    form.addEventListener('submit', (event) => {
        if (chosen() || root.getClientRects().length === 0) return;
        event.preventDefault();
        showError(true);
        root.scrollIntoView({ block: 'center', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        radios[0].focus({ preventScroll: true });
    });
    sync();
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-fulfillment-choice]').forEach((root) => bindFulfillmentChoice(root));
}
