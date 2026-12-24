// ORD-13/ORD-16/ORD-26/ORD-30: checkout delivery in marketplace order. The customer fills the address first (the
// kelurahan from our own list, the written address; around Palu optionally the map pin), then picks a priced option
// grouped as Instan (GoSend, GrabExpress), Reguler (J&T) or Ambil sendiri (pickup). The server prices and keeps every
// option; the page only shows them, submits the chosen option id and keeps the hidden `delivery` in step with it.
// ORD-30: Ambil di toko never hides the address (it only becomes optional), so a courier can always be chosen again.
import { createAreaSearch } from './checkout-shipping/area-search.js';
import { areaKecamatan, buyerNumber, chargedText, deliveryFor, discountText, distanceKm, distanceText, formatRupiah, inServiceArea, instantOffered, instantRequest, keptCourier, memberState, kecamatanCenter, locationStep, locationText, onBuyerNumber, onTypedRecipient, pinCardFor, pinMissing, pinSummary, pinWarning, reasonText, storePinGuard, typedRecipient } from './checkout-shipping/logic.js';
import { mapSearch } from './checkout-shipping/map-search.js';
import { createPinMap, createPreviewMap } from './checkout-shipping/pin-map.js';

/** The server itself waits at most 8 seconds for the couriers. */
const QUOTE_LIMIT_MS = 15000;

const root = document.querySelector('[data-shipping-quotes]');
if (root) setup(root);

function setup(root) {
    const form = root.closest('form');
    const config = JSON.parse(root.dataset.config);
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const deliveryInput = root.querySelector('[data-delivery-value]');
    const section = root.querySelector('[data-address-section]');
    const choices = root.querySelector('[data-shipping-choices]');
    const hint = root.querySelector('[data-shipping-hint]');
    const groups = { instant: root.querySelector('[data-shipping-group="instant"]'), jnt: root.querySelector('[data-shipping-group="jnt"]') };
    const pinBlock = root.querySelector('[data-instant-pin]');
    const manual = root.querySelector('[data-manual-option]');
    const manualInput = manual.querySelector('input');
    const template = root.querySelector('[data-option-template]');
    const areaButton = root.querySelector('[data-area-open]');
    const areaText = root.querySelector('[data-area-text]');
    const areaDialog = document.querySelector('[data-area-dialog]');
    const preview = root.querySelector('[data-pin-preview]');
    const mismatch = root.querySelector('[data-pin-mismatch]');
    const areaIdInput = root.querySelector('[data-area-id]');
    const areaLabelInput = root.querySelector('[data-area-label]');
    const areaKodeInput = root.querySelector('[data-area-kode]');
    const areaClear = root.querySelector('[data-area-clear]');
    const openLocation = pinBlock.querySelector('[data-open-location]');
    const pinLocked = pinBlock.querySelector('[data-pin-locked]');
    const pinError = pinBlock.querySelector('[data-pin-error]');
    const pinOutside = pinBlock.querySelector('[data-pin-outside]');
    const pinLatitude = pinBlock.querySelector('[data-pin-latitude]');
    const pinLongitude = pinBlock.querySelector('[data-pin-longitude]');
    const address = root.querySelector('#customer_address');
    const locationDialog = document.querySelector('[data-location-dialog]');
    const mapDialog = document.querySelector('[data-map-dialog]');
    const mapMessage = mapDialog.querySelector('[data-map-message]');
    const runs = { instant: 0, jnt: 0 };
    let area = areaIdInput.value && areaLabelInput.value
        ? { id: areaIdInput.value, label: areaLabelInput.value, pinRequired: pinBlock.dataset.pinRequired === 'true', ...(areaKodeInput.value ? { kode: areaKodeInput.value } : {}) }
        : null;
    let map = null;
    let previewMap = null;
    // After a failed submit the page brings the customer's own pin back for the small map.
    let pin = preview.dataset.point ? JSON.parse(preview.dataset.point) : null;
    let pinKecamatan = null;

    const selected = () => form.querySelector('[data-shipping-choice]:checked:not(:disabled)');
    // What the customer picked last. A courier stays chosen at its new price when its group is priced again, also twice in a row.
    let picked = null;
    const pick = () => { picked = selected() ? { kind: selected().dataset.kind, provider: selected().dataset.provider } : null; };
    // ORD-26: no "dikirim atau ambil" question any more; Ambil di toko is one of the shipping choices.
    const receive = () => (selected()?.dataset.kind === 'pickup' ? 'pickup' : 'delivery');
    const announce = () => form.dispatchEvent(new Event('shipping-options'));
    const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // One place decides what is visible, required and sent. Ambil di toko keeps the address on screen, optional.
    const sync = () => {
        const delivers = receive() === 'delivery';
        address.required = delivers;
        // ORD-30 review: a short leftover address never blocks Ambil di toko.
        if (delivers) address.setAttribute('minlength', '10'); else address.removeAttribute('minlength');
        section.querySelector('[data-pickup-note]').hidden = delivers;
        section.querySelectorAll('[data-delivery-mark]').forEach((mark) => { mark.hidden = !delivers; });
        root.querySelectorAll('[data-shipping-choice]').forEach((input) => {
            input.disabled = input === manualInput && manual.hidden;
        });
        deliveryInput.value = deliveryFor(receive(), selected()?.dataset.kind, area?.label, outside());
        announce();
    };

    const status = (group, text, error = false, retry = null) => {
        const line = group.querySelector('[data-shipping-status]');
        line.textContent = text;
        line.classList.toggle('text-red-700', error);
        line.classList.toggle('text-gray-600', !error);
        if (retry) {
            const again = Object.assign(document.createElement('button'), { type: 'button', textContent: 'Hitung ulang ongkir' });
            again.className = 'ml-1 min-h-11 font-semibold text-brand-black underline underline-offset-4';
            again.addEventListener('click', retry);
            line.append(' ', again);
        }
    };

    const offerManual = (show) => {
        manual.hidden = !show;
        if (!show) manualInput.checked = false;
    };

    const card = (option) => {
        const node = template.content.firstElementChild.cloneNode(true);
        const input = node.querySelector('input');
        input.value = option.id;
        input.dataset.kind = option.kind;
        input.dataset.provider = option.provider;
        input.dataset.charged = option.charged;
        input.dataset.price = option.price;
        input.toggleAttribute('data-member-price', Boolean(option.member_price));
        node.querySelector('[data-option-label]').textContent = option.label;
        const logo = node.querySelector('[data-option-logo]');
        const logoUrl = config.logos?.[option.provider];
        if (logoUrl) logo.src = logoUrl; else logo.removeAttribute('src');
        logo.hidden = !logoUrl;
        node.querySelector('[data-option-eta]').textContent = option.eta ?? '';
        const discount = node.querySelector('[data-option-discount]');
        discount.textContent = discountText(option);
        discount.hidden = !discount.textContent;
        const price = node.querySelector('[data-option-price]');
        price.textContent = formatRupiah(option.price);
        price.hidden = !(option.discount > 0);
        node.querySelector('[data-option-charged]').textContent = chargedText(option);

        return node;
    };

    const clearGroup = (kind) => {
        runs[kind] += 1;
        if (picked?.kind === kind) picked = null;
        groups[kind].removeAttribute('aria-busy');
        groups[kind].querySelector('[data-shipping-options]').replaceChildren();
        status(groups[kind], '');
    };

    // Each group asks the server on its own; only its latest answer may fill it (an older one is for a previous pin or area).
    // `keepCards` leaves the couriers on screen until the answer is there; the checkout's step 2 waits for the picked one.
    const quote = async (kind, { keepCards = false } = {}) => {
        const group = groups[kind];
        const run = ++runs[kind];
        const box = group.querySelector('[data-shipping-options]');
        const body = requests[kind]();
        if (!keepCards || box.childElementCount === 0) {
            group.hidden = false;
            hint.hidden = true;
            box.replaceChildren();
            status(group, 'Menghitung ongkir…');
        }
        group.setAttribute('aria-busy', 'true');
        announce();
        // A connection that hangs must not keep the customer waiting for a price.
        const limit = new AbortController();
        const stop = setTimeout(() => limit.abort(), QUOTE_LIMIT_MS);
        let reason = 'unavailable';
        try {
            const response = await fetch(config.quoteUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(body),
                signal: limit.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (run !== runs[kind]) return;
            reason = { 419: 'session', 429: 'busy' }[response.status] ?? data.reason ?? 'unavailable';
            if (response.ok && data.options?.length) {
                const focused = box.contains(document.activeElement);
                box.replaceChildren(...data.options.map(card));
                const kept = keptCourier(picked, data.options);
                if (kept) {
                    box.querySelector(`input[value="${kept.id}"]`).checked = true;
                    hint.hidden = true;
                }
                if (focused) (box.querySelector('input:checked') ?? box.querySelector('input')).focus({ preventScroll: true });
                status(group, '');
                sync();

                return;
            }
        } catch {
            if (run !== runs[kind]) return;
            reason = 'unavailable';
        } finally {
            clearTimeout(stop);
            if (run === runs[kind]) {
                group.removeAttribute('aria-busy');
                announce();
            }
        }
        const again = ['unavailable', 'busy'].includes(reason);
        // The couriers still on screen can be sent: the server checks whether they fit the recipient.
        if (again && box.childElementCount > 0) return;
        box.replaceChildren();
        status(group, reasonText(reason, kind), reason === 'cart' || reason === 'session', again ? () => quote(kind) : null);
        if (!['cart', 'session', 'busy'].includes(reason)) offerManual(true);
        sync();
    };

    // MEMBER-01: instant prices for the current pin; a member's free ongkir belongs to one number and one kelurahan,
    // so a change of either prices the instant couriers again (only with member benefits on).
    let memberKey = null;
    // MEMBER-03: on the link of an order staff made the typed recipient goes with every price request, J&T included.
    let recipientKey = null;
    const recipient = () => {
        if (!config.pricesRecipient) return {};
        const typed = typedRecipient(form);
        recipientKey = JSON.stringify(typed);

        return typed;
    };
    const requests = {
        instant: () => {
            memberKey = memberState(buyerNumber(form), area?.kode);

            return { ...instantRequest(pin, { memberBenefits: config.memberBenefits, phone: buyerNumber(form), kode: area?.kode }), ...recipient() };
        },
        jnt: () => ({ mode: 'jnt', area_id: area.id, area_label: area.label, ...recipient() }),
    };
    const refreshMember = () => {
        if (!config.memberBenefits || !pin || outside() || !instantOffered(area)) return;
        if (memberKey !== memberState(buyerNumber(form), area?.kode)) quote('instant', { keepCards: true });
    };
    onBuyerNumber(form, refreshMember);
    // Another recipient can end or bring back the free ongkir of a member's order. Only prices that depend on it are asked
    // again (or are being asked), and the couriers stay on screen: the change often comes with the tap on Kirim itself.
    if (config.pricesRecipient) {
        onTypedRecipient(form, () => {
            if (recipientKey === JSON.stringify(typedRecipient(form))) return;
            Object.keys(groups).filter((kind) => groups[kind].matches('[aria-busy]') || groups[kind].querySelector('[data-member-price]'))
                .forEach((kind) => quote(kind, { keepCards: true }));
        });
    }

    // ORD-30: the pin travels with the form (hidden fields), for every courier; the server keeps it with the order.
    const keepPin = (point) => {
        pinLatitude.value = point ? point[0].toFixed(7) : '';
        pinLongitude.value = point ? point[1].toFixed(7) : '';
        if (point) showPinError(false);
        sync();
    };
    const showPinError = (show) => {
        pinError.hidden = !show;
        if (show) pinBlock.dataset.invalid = 'true'; else delete pinBlock.dataset.invalid;
    };
    // ORD-30: the card's label says whether this destination needs the pin.
    const markPin = () => {
        const required = Boolean(area?.pinRequired);
        pinBlock.querySelector('[data-pin-required-mark]').hidden = !required;
        pinBlock.querySelector('[data-pin-optional-mark]').hidden = required;
        if (!required) showPinError(false);
    };
    // ORD-30: a pin outside the instant service area stays (staff and J&T use it); no instant couriers are asked.
    const outside = () => Boolean(pin) && !inServiceArea(pin, config.serviceArea);

    // ORD-30: no pin any more (the destination was cleared, or lies far from the store).
    const dropPin = () => {
        pin = null;
        pinKecamatan = null;
        keepPin(null);
        pinOutside.hidden = true;
        preview.hidden = true;
        pinBlock.querySelector('[data-pin-summary]').hidden = true;
        openLocation.hidden = false;
    };

    // The destination decides the groups: J&T everywhere, instant couriers around Palu (after a map pin).
    const setArea = (choice, { requote = true } = {}) => {
        area = choice;
        areaIdInput.value = choice?.id ?? '';
        areaLabelInput.value = choice?.label ?? '';
        areaKodeInput.value = choice?.kode ?? '';
        areaText.textContent = choice?.label ?? 'Ketik untuk cari daerah pengiriman';
        areaText.classList.toggle('text-gray-500', !choice);
        areaClear.hidden = !choice;
        areaButton.removeAttribute('aria-invalid');
        // ORD-30: the pin card waits for a destination; one far from the store has no instant couriers and no pin.
        const near = choice ? pinCardFor(choice) : false;
        const instant = instantOffered(choice) && !outside();
        pinBlock.hidden = Boolean(choice) && !near;
        openLocation.disabled = !choice;
        pinLocked.hidden = Boolean(choice);
        if (choice && !near) dropPin();
        markPin();
        showMismatch();
        groups.instant.hidden = !instant;
        if (!instant) clearGroup('instant');
        else if (!pin && !groups.instant.querySelector('[data-shipping-choice]')) {
            status(groups.instant, 'Tandai lokasi di Pin alamat (di atas) untuk melihat ongkir GoSend dan GrabExpress.');
        }
        if (!choice) {
            groups.jnt.hidden = true;
            clearGroup('jnt');
            offerManual(false);
            hint.hidden = receive() === 'pickup';
        } else if (requote) {
            offerManual(false);
            quote('jnt');
            refreshMember();
        }
        sync();
    };

    // Dialogs: centered pop-ups; the page behind does not scroll while one is open.
    const openDialog = (dialog) => {
        if (!dialog.open) dialog.showModal();
        document.documentElement.style.overflow = 'hidden';
    };
    const closeDialog = (dialog) => { if (dialog.open) dialog.close(); };
    [locationDialog, mapDialog, areaDialog].forEach((dialog) => {
        dialog.addEventListener('close', () => {
            if (!locationDialog.open && !mapDialog.open && !areaDialog.open) document.documentElement.style.overflow = '';
        });
        dialog.addEventListener('click', (event) => { if (event.target === dialog) closeDialog(dialog); });
        dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => closeDialog(dialog)));
    });

    const permission = async () => {
        if (!('geolocation' in navigator) || !window.isSecureContext) return 'unsupported';
        try {
            return (await navigator.permissions?.query({ name: 'geolocation' }))?.state ?? 'prompt';
        } catch {
            return 'prompt';
        }
    };
    const locate = () => new Promise((resolve) => {
        if (!('geolocation' in navigator) || !window.isSecureContext) {
            resolve({ error: 'unsupported' });

            return;
        }
        navigator.geolocation.getCurrentPosition(
            (position) => resolve({ point: [position.coords.latitude, position.coords.longitude] }),
            (error) => resolve({ error: error.code === error.PERMISSION_DENIED ? 'denied' : 'unavailable' }),
            { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 },
        );
    });

    // Card #209: the map's centre on the store cannot be used as the delivery pin.
    const pinGuard = storePinGuard({ button: mapDialog.querySelector('[data-use-pin]'), hint: mapDialog.querySelector('[data-map-store-hint]'), message: mapMessage }, config);

    // ORD-30: "Cari alamat atau nama tempat" on the Google map; "±x km dari toko" for the map's centre.
    const distanceLine = mapDialog.querySelector('[data-map-distance]');
    const showDistance = () => { if (map && distanceLine) distanceLine.textContent = distanceText(config.origin, map.center()); };
    let searching = false;
    const search = mapSearch(mapDialog, {
        moveTo: (point) => map?.setView(point, 17),
        locate: () => goToMyLocation(),
        say: (text) => { mapMessage.textContent = text; },
        center: () => map?.center() ?? config.origin,
    });

    const openMap = async (message) => {
        openDialog(mapDialog);
        mapMessage.textContent = message ?? locationText('manual', { search: searching });
        search.clear();
        // The map opens on the pin, else on the chosen kecamatan, else on the store.
        const start = pin ?? kecamatanCenter(areaKecamatan(area), config.kecamatan);
        if (!map) {
            map = await createPinMap(mapDialog.querySelector('[data-map]'), { center: start ?? config.origin, zoom: pin ? 17 : start ? 15 : 14, googleKey: config.googleKey });
            mapDialog.querySelector('[data-map-loading]')?.remove();
            pinGuard.watch(map);
            map.onMove?.(showDistance);
            if (map.provider === 'google') {
                searching = await search.enable(config.googleKey);
                if (!message) mapMessage.textContent = locationText('manual', { search: searching });
            }
        } else if (!pin && start) {
            map.setView(start, 15);
        }
        showDistance();
        requestAnimationFrame(() => map.refresh());
    };

    // Every outcome leaves the map usable: found, refused (now or earlier, "allow once" included), or no GPS.
    const goToMyLocation = async () => {
        mapMessage.textContent = 'Mencari lokasi Anda…';
        const found = await locate();
        if (found.point) {
            map?.setView(found.point, 17);
            mapMessage.textContent = locationText('found');
        } else {
            mapMessage.textContent = locationText(found.error, { search: searching });
        }
    };

    const startLocation = async () => {
        // MEMBER-03: sent to someone else, so the customer's own location is not offered first ("Lokasi saya" stays on the map).
        if (form.querySelector('[data-other-buyer]')?.checked) return openMap(null);
        const step = locationStep(await permission());
        if (step === 'ask') {
            openDialog(locationDialog);
            locationDialog.querySelector('[data-allow-location]').focus();

            return;
        }
        await openMap(step === 'map-blocked' ? locationText('denied', { search: searching }) : null);
        if (step === 'locate') await goToMyLocation();
    };

    locationDialog.querySelector('[data-allow-location]').addEventListener('click', async () => {
        closeDialog(locationDialog);
        await openMap('Mencari lokasi Anda…');
        await goToMyLocation();
    });
    locationDialog.querySelector('[data-pick-manually]').addEventListener('click', async () => {
        closeDialog(locationDialog);
        await openMap(null);
    });
    openLocation.addEventListener('click', () => { if (area) startLocation(); });
    pinBlock.querySelector('[data-change-pin]').addEventListener('click', () => openMap(null));
    mapDialog.querySelector('[data-locate-me]').addEventListener('click', goToMyLocation);

    // The summary, the small map and the hidden fields for the current pin.
    const showPin = () => {
        keepPin(pin);
        openLocation.hidden = true;
        pinBlock.querySelector('[data-pin-summary]').hidden = false;
        pinBlock.querySelector('[data-pin-text]').textContent = pinSummary(distanceKm(config.origin, pin));
        pinOutside.hidden = !outside();
        showPreview();
    };

    mapDialog.querySelector('[data-use-pin]').addEventListener('click', () => {
        if (!map || !pinGuard.allows()) return;
        pin = map.center();
        closeDialog(mapDialog);
        showPin();
        if (outside()) {
            // Only J&T (or the manual option) remains; an instant courier chosen for an earlier pin no longer applies.
            clearGroup('instant');
            groups.instant.hidden = true;
            sync();
        } else {
            groups.instant.hidden = false;
            quote('instant');
            checkPinKecamatan();
        }
        pinBlock.querySelector('[data-change-pin]').focus({ preventScroll: true });
    });

    // ORD-17/18/30: the destination search dialog (checkout-shipping/area-search.js, shared with the staff forms).
    const { open: openAreaSearch } = createAreaSearch(areaDialog, {
        url: config.areaUrl, openDialog, closeDialog,
        onTake: (choice) => {
            setArea({ ...choice, pinRequired: Boolean(choice.pin_required) });
            areaButton.focus({ preventScroll: true });
        },
    });
    areaButton.addEventListener('click', () => openAreaSearch());
    // ORD-30: the × empties the destination (and the pin that belonged to it); the field takes the focus again.
    areaClear.addEventListener('click', () => {
        dropPin();
        setArea(null);
        areaButton.focus();
    });

    // ORD-17: the chosen pin on a small map, and a hint when OpenStreetMap places it in another kecamatan.
    const showPreview = async () => {
        if (!pin) {
            preview.hidden = true;

            return;
        }
        preview.hidden = false;
        if (!previewMap) previewMap = await createPreviewMap(preview.querySelector('[data-pin-preview-map]'), pin, config.googleKey);
        previewMap.show(pin);
    };
    // ORD-30: the chosen kecamatan (second in a kelurahan label) is what the pin is compared with.
    const showMismatch = () => {
        const chosen = areaKecamatan(area);
        const differs = pinWarning(chosen, pin, pinKecamatan, config.kecamatan);
        mismatch.hidden = !differs;
        if (!differs) return;
        mismatch.querySelector('[data-pin-mismatch-text]').textContent = `Titik antar ini sepertinya di Kecamatan ${pinKecamatan}, sedangkan kecamatan yang dipilih ${chosen}. Pastikan titik dan alamat sesuai.`;
        mismatch.querySelector('[data-pin-mismatch-fix]').textContent = `Cari kelurahan di ${pinKecamatan}`;
    };
    mismatch.querySelector('[data-pin-mismatch-fix]').addEventListener('click', () => openAreaSearch(pinKecamatan));
    // ORD-17/ORD-30: the kecamatan OpenStreetMap reads for the pin, only to warn when it differs from the chosen one.
    // The destination is chosen before the pin, so the pin no longer fills or replaces it (ORD-19 did).
    const checkPinKecamatan = async () => {
        pinKecamatan = null;
        showMismatch();
        if (!pin) return;
        const asked = pin;
        try {
            const response = await fetch(`${config.pinUrl}?latitude=${asked[0]}&longitude=${asked[1]}`, { headers: { Accept: 'application/json' } });
            const data = await response.json().catch(() => ({}));
            if (asked !== pin) return;
            pinKecamatan = response.ok ? (data.kecamatan ?? null) : null;
        } catch {
            if (asked !== pin) return;
        }
        showMismatch();
    };

    // The form refused to send without an option: point at the first thing that is missing.
    form.addEventListener('shipping-missing', () => {
        const focusOn = (element, message) => {
            hint.hidden = false;
            hint.textContent = message;
            hint.classList.add('text-red-700');
            choices.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth', block: 'center' });
            element?.focus({ preventScroll: true });
        };
        if (!area) {
            focusOn(areaButton, 'Isi daerah pengiriman dulu, atau pilih Ambil di toko di bawah.');
            areaButton.setAttribute('aria-invalid', 'true');
            areaButton.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth', block: 'center' });
        } else {
            focusOn(root.querySelector('[data-shipping-choice]:not(:disabled)') ?? pinBlock.querySelector('[data-open-location]:not([hidden])'),
                'Pilih salah satu pengiriman di bawah.');
        }
    });

    form.addEventListener('change', (event) => {
        if (event.target.matches?.('[data-shipping-choice]')) {
            pick();
            hint.classList.remove('text-red-700');
            hint.hidden = Boolean(area) || receive() === 'pickup';
            sync();
        }
    });

    // ORD-30 (Owner 2026-12-07): a delivery to a covered kelurahan stops here without a pin. This runs before the
    // page's own submit handler (capture), so nothing turns busy; the card says why and "Tandai lokasi" takes focus.
    form.addEventListener('submit', (event) => {
        if (!pinMissing(receive(), area, pin)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        // ORD-32 review: on the checkout's step 2 the card is hidden; step 1 opens first (checkout-steps.js).
        form.dispatchEvent(new CustomEvent('checkout-step-back'));
        showPinError(true);
        pinBlock.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth', block: 'center' });
        openLocation.focus({ preventScroll: true });
    }, true);

    // ORD-32 review: Forward to the checkout's step 2 asks whether step 1 still has its pin.
    form.addEventListener('checkout-step-check', (event) => { if (pinMissing(receive(), area, pin)) event.preventDefault(); });

    // Back from a failed submit: the area is known again; J&T is priced again (an instant option stays as chosen).
    pick();
    if (pin) showPin();
    // MEMBER-01: what is on the page was priced for this number and kelurahan; restoring the area must not price it again.
    memberKey = memberState(buyerNumber(form), area?.kode);
    if (area) setArea(area, { requote: !root.querySelector('[data-shipping-group="jnt"] [data-shipping-choice]') || selected()?.dataset.kind !== 'jnt' });
    if (pin && !outside()) {
        checkPinKecamatan();
        // A pin sent with J&T comes back without instant prices: ask for them again.
        if (instantOffered(area) && !groups.instant.querySelector('[data-shipping-choice]')) quote('instant');
    }
    sync();
}
