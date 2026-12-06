// ORD-24: one entry for the pin map. Google Maps when the page has a browser key; otherwise the OpenStreetMap map.
// Card #209: the place search (Photon, Google Places) is gone; the dialog's field reads a pasted link (pin-paste.js).
// Google not loading (blocked, offline, key refused) falls back to the OpenStreetMap map, so a pin can always be set.
export async function createPinMap(element, options) {
    if (options.googleKey) {
        try {
            return await (await import('./google-maps.js')).googlePinMap(element, options);
        } catch { /* fall back below */ }
    }

    return (await import('./map.js')).createPinMap(element, options);
}

export async function createPreviewMap(element, point, googleKey) {
    if (googleKey) {
        try {
            return await (await import('./google-maps.js')).googlePreviewMap(element, point, googleKey);
        } catch { /* fall back below */ }
    }

    return (await import('./map.js')).createPreviewMap(element, point);
}
