// ORD-20: the delivery pin on the customer's order link (admin-made orders too). The same map as the checkout:
// the pin stays in the middle and the customer moves the map, finds their location, picks a kecamatan or pastes a
// Google Maps link (card #209). "Pakai titik ini" sends the point; the server checks it is in Palu and saves it on the order.
// ORD-23: a [data-pin-field] fills its form instead (the order link's form, the admin's recipient details and the
// admin's new order); the point is saved with that form.
import { latestRead, locationText, pinFieldState, pinReadText, storePinGuard } from './checkout-shipping/logic.js';
import { createPinMap } from './checkout-shipping/pin-map.js';
import { pasteField } from './checkout-shipping/pin-paste.js';

const saved = document.querySelector('[data-order-pin]');
const field = document.querySelector('[data-pin-field]');
if (saved) setup(saved, (latitude, longitude, useButton) => {
    const form = saved.querySelector('[data-pin-form]');
    form.querySelector('[name="latitude"]').value = latitude.toFixed(6);
    form.querySelector('[name="longitude"]').value = longitude.toFixed(6);
    useButton.disabled = true;
    useButton.textContent = 'Menyimpan…';
    form.submit();
});
else if (field) {
    // The admin's field shows what was read (card #209); the order link's own form keeps its short confirmation.
    let shown = null;
    const picker = setup(field, (latitude, longitude, useButton, close) => {
        const [lat, lng] = [latitude.toFixed(6), longitude.toFixed(6)];
        const latInput = field.querySelector('[data-pin-lat]');
        const lngInput = field.querySelector('[data-pin-lng]');
        if (latInput) latInput.value = lat;
        if (lngInput) lngInput.value = lng;
        const urlInput = field.dataset.pinUrl ? document.getElementById(field.dataset.pinUrl) : null;
        if (urlInput) urlInput.value = `https://www.google.com/maps?q=${lat},${lng}`;
        if (shown) {
            shown.refresh();
        } else {
            field.querySelectorAll('[data-pin-empty]').forEach((element) => { element.hidden = true; });
            field.querySelectorAll('[data-pin-chosen]').forEach((element) => { element.hidden = false; });
            const link = field.querySelector('[data-pin-maps]');
            if (link) link.href = `https://www.google.com/maps?q=${lat},${lng}`;
            const status = field.querySelector('[data-pin-status]');
            if (status) status.textContent = field.dataset.pinChosenText ?? 'Titik antar dipilih.';
        }
        field.querySelector('[data-pin-error]')?.remove();
        close();
        field.querySelector('[data-open-map]')?.focus();
    });
    shown = pinField(field, picker);
}

// ORD-24: staff paste the customer's Sharelok or coordinates into "Titik antar". Card #209: what was read shows at
// once ("Titik terbaca: ±6,2 km dari toko · sekitar Palu Selatan") with the Google Maps check link; a Sharelok short
// link is read by the server right away; a point on the store, outside Palu or unreadable says so before saving.
function pinField(field, picker) {
    const input = field.dataset.pinUrl ? document.getElementById(field.dataset.pinUrl) : null;
    const status = field.querySelector('[data-pin-status]');
    if (!input || !status || !field.dataset.pinTexts) return null;
    const config = JSON.parse(field.dataset.config);
    const texts = JSON.parse(field.dataset.pinTexts);
    const link = field.querySelector('[data-pin-maps]');
    const mark = field.querySelector('[data-pin-mark]');
    const controls = field.dataset.pinFulfillment ? [...(input.form ?? document).querySelectorAll(field.dataset.pinFulfillment)] : [];
    const local = () => (controls.find((control) => control.type !== 'radio' || control.checked)?.value ?? '') === 'local_delivery';
    const needed = () => field.dataset.pinStrict === '1' && local();
    // Owner 2026-12-06: the customer books the courier, so the pin is optional for Dalam Kota and the field says why.
    const byCustomer = () => field.dataset.pinCustomerCourier === '1' && !needed() && local();
    let timer = null;

    const show = (state, text, point = null) => {
        field.dataset.pinState = state;
        // While a Sharelok is being read the line says only that: no old point, no Google Maps link.
        if (state === 'loading') field.setAttribute('aria-busy', 'true');
        else field.removeAttribute('aria-busy');
        status.textContent = text;
        if (state === 'error') input.setAttribute('aria-invalid', 'true');
        else input.removeAttribute('aria-invalid');
        field.querySelectorAll('[data-pin-empty]').forEach((element) => { element.hidden = Boolean(point); });
        field.querySelectorAll('[data-pin-chosen]').forEach((element) => { element.hidden = !point; });
        if (point && link) link.href = `https://www.google.com/maps?q=${point[0].toFixed(6)},${point[1].toFixed(6)}`;
    };
    const showState = (state, fromLink = false) => {
        switch (state.kind) {
            case 'ok':
                show('ok', texts.ok + pinReadText(state.point, config.origin, config.kecamatan), state.point);
                picker.moveTo(state.point);
                break;
            case 'store': show('error', texts.store); break;
            case 'outside': show('error', texts.outside); break;
            case 'unreadable': show('error', fromLink ? texts.unreadable : texts.notPoint); break;
            default: show(needed() ? 'needed' : 'empty', needed() ? texts.needed : byCustomer() ? texts.emptyCustomer : texts.empty);
        }
    };
    // A Sharelok short link carries no coordinates: the server opens it once (as it does on save) and answers the point.
    // One read at a time, and it always ends: a slow or failed read says so instead of leaving "Membaca link…" up.
    const reader = latestRead(async (value, signal) => {
        const response = await fetch(field.dataset.pinReadUrl, {
            method: 'POST', signal, credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': input.form?.querySelector('[name="_token"]')?.value ?? '' },
            body: JSON.stringify({ text: value }),
        });
        if (!response.ok) throw new Error('read');
        const answer = await response.json();

        return answer.readable ? answer.point : null;
    });
    const readLink = async (value) => {
        const answer = await reader.read(value);
        if (!answer || input.value.trim() !== value) return;
        if (answer.kind !== 'point') {
            show('error', answer.kind === 'failed' ? texts.failed : texts.unreadable);

            return;
        }
        // Kept as coordinates, so saving does not depend on reading the link a second time.
        input.value = `https://www.google.com/maps?q=${answer.point[0].toFixed(6)},${answer.point[1].toFixed(6)}`;
        showState(pinFieldState(input.value, config), true);
    };
    const refresh = () => {
        reader.cancel();
        clearTimeout(timer);
        const value = input.value.trim();
        const state = pinFieldState(value, config);
        if (state.kind === 'short-link') {
            show('loading', texts.loading);
            timer = setTimeout(() => readLink(value), 250);

            return;
        }
        showState(state, /^https:\/\//.test(value));
    };
    const markNeeded = () => {
        if (mark) mark.textContent = needed() ? texts.required : byCustomer() ? texts.optionalCustomer : texts.optional;
        if (needed()) input.setAttribute('aria-required', 'true');
        else input.removeAttribute('aria-required');
        if (['empty', 'needed'].includes(field.dataset.pinState)) showState({ kind: 'empty' });
    };
    input.addEventListener('input', refresh);
    // Saving while the link is still being read would save a point nobody has seen: wait for the line to say what it read.
    input.form?.addEventListener('submit', (event) => {
        if (field.dataset.pinState !== 'loading' || field.getClientRects().length === 0) return;
        event.preventDefault();
        status.textContent = texts.wait;
        input.focus();
    });
    controls.forEach((control) => control.addEventListener('change', markNeeded));
    markNeeded();

    return { refresh };
}

function setup(root, choose) {
    const config = JSON.parse(root.dataset.config);
    let pending = null;
    const dialog = document.querySelector('[data-map-dialog]');
    const message = dialog.querySelector('[data-map-message]');
    const useButton = dialog.querySelector('[data-use-pin]');
    // Card #209: the centre on the store cannot be used as the delivery pin.
    const guard = storePinGuard({ button: useButton, hint: dialog.querySelector('[data-map-store-hint]'), message }, config);
    let map = null;
    const moveTo = (point) => {
        pending = point;
        map?.setView(point, 17);
    };
    const paste = pasteField(dialog, config, moveTo, guard);

    const close = () => {
        if (dialog.open) dialog.close();
    };
    dialog.addEventListener('close', () => { document.documentElement.style.overflow = ''; });
    dialog.addEventListener('click', (event) => { if (event.target === dialog) close(); });
    dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', close));

    const open = async () => {
        if (!dialog.open) dialog.showModal();
        document.documentElement.style.overflow = 'hidden';
        message.textContent = locationText('manual');
        paste.clear();
        if (!map) {
            const start = pending ?? config.point;
            map = await createPinMap(dialog.querySelector('[data-map]'), { center: start ?? config.origin, zoom: start ? 17 : 14, googleKey: config.googleKey });
            dialog.querySelector('[data-map-loading]')?.remove();
            guard.watch(map);
            // Something pasted while the map was still loading.
            if (pending && pending !== start) map.setView(pending, 17);
        }
        requestAnimationFrame(() => map.refresh());
    };
    root.querySelectorAll('[data-open-map]').forEach((button) => button.addEventListener('click', open));

    // "Temukan lokasi saya": the phone asks for permission here; every outcome leaves the map usable.
    dialog.querySelector('[data-locate-me]').addEventListener('click', () => {
        if (!('geolocation' in navigator) || !window.isSecureContext) {
            message.textContent = locationText('unsupported');

            return;
        }
        message.textContent = 'Mencari lokasimu…';
        navigator.geolocation.getCurrentPosition(
            (position) => {
                map?.setView([position.coords.latitude, position.coords.longitude], 17);
                message.textContent = locationText('found');
            },
            (error) => { message.textContent = locationText(error.code === error.PERMISSION_DENIED ? 'denied' : 'unavailable'); },
            { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 },
        );
    });

    const chips = dialog.querySelector('[data-kecamatan-list]');
    Object.entries(config.kecamatan).forEach(([name, point]) => {
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'min-h-10 shrink-0 border border-gray-300 bg-white px-3 text-sm text-brand-black [touch-action:manipulation] active:bg-gray-100';
        chip.textContent = name;
        chip.addEventListener('click', () => {
            map?.setView(point, 15);
            message.textContent = `Peta di ${name}. Sekarang geser sampai pin tepat di titik antar.`;
        });
        chips.append(chip);
    });

    const area = config.serviceArea;
    useButton.addEventListener('click', () => {
        if (!map || !guard.allows()) return;
        const [latitude, longitude] = map.center();
        if (latitude < area.south || latitude > area.north || longitude < area.west || longitude > area.east) {
            message.textContent = 'Titik antar harus di Palu dan sekitarnya. Geser peta ke lokasi Anda.';

            return;
        }
        choose(latitude, longitude, useButton, close);
    });

    return { moveTo };
}
