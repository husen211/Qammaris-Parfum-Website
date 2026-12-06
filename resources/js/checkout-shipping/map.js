// ORD-13: the map behind the fixed centre pin. Loaded only when the customer opens the map.
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

/** ORD-17: the chosen pin on a small, still map (no dragging or zooming, so the page scrolls normally). */
export function createPreviewMap(element, point) {
    const map = L.map(element, { zoomControl: false, attributionControl: false, dragging: false, touchZoom: false, scrollWheelZoom: false,
        doubleClickZoom: false, boxZoom: false, keyboard: false }).setView(point, 17);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, referrerPolicy: 'strict-origin' }).addTo(map);

    return { show: (latlng) => { map.setView(latlng, 17); map.invalidateSize(); } };
}

/**
 * `inline` (card #209, the admin's "Titik antar" card): the map sits in a page that scrolls, so nothing but a
 * deliberate gesture moves it. The wheel zooms only after the map was clicked, and around the pin; on a touch screen
 * one finger scrolls the page and two fingers move the map; a double click zooms around the pin. Views are set
 * without animation, so the centre is exactly the point that was asked for.
 */
export function createPinMap(element, { center, zoom, inline = false }) {
    const twoFingers = inline && Boolean(window.matchMedia?.('(pointer: coarse)').matches);
    const map = L.map(element, { zoomControl: true, attributionControl: true,
        ...(inline ? { scrollWheelZoom: 'center', doubleClickZoom: 'center', dragging: !twoFingers } : {}) }).setView(center, zoom);
    map.attributionControl.setPrefix(false);
    if (inline) {
        map.scrollWheelZoom.disable();
        map.on('mousedown', () => map.scrollWheelZoom.enable());
        map.on('mouseout', () => map.scrollWheelZoom.disable());
    }
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        // The checkout sends no referrer; OpenStreetMap's tile servers refuse tiles without one ("Access blocked").
        // Only the site's origin is sent, never the page path.
        referrerPolicy: 'strict-origin',
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    }).addTo(map);

    return {
        center: () => {
            const point = map.getCenter();

            return [point.lat, point.lng];
        },
        zoom: () => map.getZoom(),
        setView: (latlng, level) => map.setView(latlng, level ?? Math.max(map.getZoom(), 16), inline ? { animate: false } : undefined),
        refresh: () => map.invalidateSize(inline ? { animate: false } : undefined),
        // Card #209: the dialog re-checks the centre against the store while the map moves.
        onMove: (callback) => map.on('move', callback),
        // The map came to rest (after a drag, a zoom, the keyboard, or a view set by the page).
        onSettle: (callback) => map.on('moveend', callback),
        twoFingers,
    };
}
