// ORD-20: the delivery pin on the customer's order link (admin-made orders too). The same map as the checkout:
// the pin stays in the middle and the customer moves the map, finds their location, or (ORD-30, Google map) searches
// an address or place. "Pakai titik ini" sends the point; the server checks it is in Palu and saves it on the order.
// ORD-23: a [data-pin-field] fills the order link's form instead; the point is saved with that form.
// The admin's forms have the map in the card itself (order-pin-card.js), not this dialog.
import { distanceText, locationText, storePinGuard } from './checkout-shipping/logic.js';
import { mapSearch } from './checkout-shipping/map-search.js';
import { createPinMap } from './checkout-shipping/pin-map.js';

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
else if (field) setup(field, (latitude, longitude, useButton, close) => {
    const [lat, lng] = [latitude.toFixed(6), longitude.toFixed(6)];
    field.querySelector('[data-pin-lat]').value = lat;
    field.querySelector('[data-pin-lng]').value = lng;
    field.querySelectorAll('[data-pin-empty]').forEach((element) => { element.hidden = true; });
    field.querySelectorAll('[data-pin-chosen]').forEach((element) => { element.hidden = false; });
    const link = field.querySelector('[data-pin-maps]');
    if (link) link.href = `https://www.google.com/maps?q=${lat},${lng}`;
    const status = field.querySelector('[data-pin-status]');
    if (status) status.textContent = field.dataset.pinChosenText ?? 'Titik antar dipilih.';
    field.querySelector('[data-pin-error]')?.remove();
    close();
    field.querySelector('[data-open-map]')?.focus();
});

function setup(root, choose) {
    const config = JSON.parse(root.dataset.config);
    let pending = null;
    const dialog = document.querySelector('[data-map-dialog]');
    const message = dialog.querySelector('[data-map-message]');
    const useButton = dialog.querySelector('[data-use-pin]');
    // Card #209: the centre on the store cannot be used as the delivery pin.
    const guard = storePinGuard({ button: useButton, hint: dialog.querySelector('[data-map-store-hint]'), message }, config);
    let map = null;
    let searching = false;
    const distanceLine = dialog.querySelector('[data-map-distance]');
    const showDistance = () => { if (map && distanceLine) distanceLine.textContent = distanceText(config.origin, map.center()); };
    const findMe = () => {
        if (!('geolocation' in navigator) || !window.isSecureContext) {
            message.textContent = locationText('unsupported', { search: searching });

            return;
        }
        message.textContent = 'Mencari lokasi Anda…';
        navigator.geolocation.getCurrentPosition(
            (position) => {
                map?.setView([position.coords.latitude, position.coords.longitude], 17);
                message.textContent = locationText('found');
            },
            (error) => { message.textContent = locationText(error.code === error.PERMISSION_DENIED ? 'denied' : 'unavailable', { search: searching }); },
            { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 },
        );
    };
    const search = mapSearch(dialog, {
        moveTo: (point) => {
            pending = point;
            map?.setView(point, 17);
        },
        locate: findMe,
        say: (text) => { message.textContent = text; },
        center: () => map?.center() ?? config.point ?? config.origin,
    });

    const close = () => {
        if (dialog.open) dialog.close();
    };
    dialog.addEventListener('close', () => { document.documentElement.style.overflow = ''; });
    dialog.addEventListener('click', (event) => { if (event.target === dialog) close(); });
    dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', close));

    const open = async () => {
        if (!dialog.open) dialog.showModal();
        document.documentElement.style.overflow = 'hidden';
        message.textContent = locationText('manual', { search: searching });
        search.clear();
        if (!map) {
            const start = pending ?? config.point;
            map = await createPinMap(dialog.querySelector('[data-map]'), { center: start ?? config.origin, zoom: start ? 17 : 14, googleKey: config.googleKey });
            dialog.querySelector('[data-map-loading]')?.remove();
            guard.watch(map);
            map.onMove?.(showDistance);
            if (map.provider === 'google') {
                searching = await search.enable(config.googleKey);
                message.textContent = locationText('manual', { search: searching });
            }
        }
        showDistance();
        requestAnimationFrame(() => map.refresh());
    };
    root.querySelectorAll('[data-open-map]').forEach((button) => button.addEventListener('click', open));

    // "Temukan lokasi saya": the phone asks for permission here; every outcome leaves the map usable.
    dialog.querySelector('[data-locate-me]').addEventListener('click', findMe);

    const area = config.serviceArea;
    useButton.addEventListener('click', () => {
        if (!map || !guard.allows()) return;
        const [latitude, longitude] = map.center();
        if (latitude < area.south || latitude > area.north || longitude < area.west || longitude > area.east) {
            message.textContent = 'Titik antar harus di Palu dan sekitarnya. Geser peta ke alamat tujuan.';

            return;
        }
        choose(latitude, longitude, useButton, close);
    });
}
