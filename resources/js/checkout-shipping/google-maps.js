// ORD-24 (Owner 2026-11-15): Google Maps for the pin map when the site has a browser key (GOOGLE_MAPS_BROWSER_KEY).
// The key is restricted to the site's own address in Google Cloud and capped per day below the free monthly use.
let loading = null;

export function loadGoogleMaps(key) {
    if (window.google?.maps?.importLibrary) return Promise.resolve(window.google.maps);
    loading ??= new Promise((resolve, reject) => {
        const callback = '__qammarisMapsReady';
        window[callback] = () => resolve(window.google.maps);
        const script = document.createElement('script');
        script.src = `https://maps.googleapis.com/maps/api/js?${new URLSearchParams({ key, v: 'weekly', loading: 'async', language: 'id', region: 'ID', callback })}`;
        script.async = true;
        script.onerror = () => {
            loading = null;
            reject(new Error('google-maps'));
        };
        document.head.append(script);
    });

    return loading;
}

const latLng = ([lat, lng]) => ({ lat, lng });

/** The map behind the fixed centre pin, with the same small interface as the OpenStreetMap one. */
export async function googlePinMap(element, { center, zoom, googleKey, inline = false }) {
    const maps = await loadGoogleMaps(googleKey);
    const { Map } = await maps.importLibrary('maps');
    // `inline` (card #209): in a page that scrolls, Google's own "cooperative" gestures (Ctrl + wheel, two fingers,
    // with its hints) keep a scroll over the map from moving the pin.
    const map = new Map(element, {
        center: latLng(center), zoom, disableDefaultUI: true, zoomControl: true, gestureHandling: inline ? 'cooperative' : 'greedy', clickableIcons: false,
        disableDoubleClickZoom: inline,
    });

    return {
        center: () => {
            const point = map.getCenter();

            return [point.lat(), point.lng()];
        },
        setView: (point, level) => {
            map.setCenter(latLng(point));
            map.setZoom(level ?? Math.max(map.getZoom(), 16));
        },
        zoom: () => map.getZoom(),
        refresh: () => {},
        onMove: (callback) => map.addListener('center_changed', callback),
        onSettle: (callback) => map.addListener('idle', callback),
        twoFingers: false,
        // ORD-30: the place search runs on the Google map only.
        provider: 'google',
    };
}

/** ORD-17: the chosen pin on a small, still map. */
export async function googlePreviewMap(element, point, googleKey) {
    const maps = await loadGoogleMaps(googleKey);
    const { Map } = await maps.importLibrary('maps');
    const map = new Map(element, { center: latLng(point), zoom: 17, disableDefaultUI: true, gestureHandling: 'none', clickableIcons: false, keyboardShortcuts: false });

    return { show: (next) => map.setCenter(latLng(next)) };
}
