// ORD-30 (Owner 2026-12-07): Google place search for the pin map, with the Places API (New) only: autocomplete
// suggestions in a session, then the picked place's location (no other field, no Geocoding). Loaded only with the
// site's browser key, after the Google map itself.
import { loadGoogleMaps } from './google-maps.js';
import { suggestionRows } from './logic.js';

/** Bias radius around the map's centre, in metres (Google allows up to 50 km). */
const BIAS_METRES = 30000;

export async function createPlaces(googleKey) {
    const maps = await loadGoogleMaps(googleKey);
    const { AutocompleteSuggestion, AutocompleteSessionToken } = await maps.importLibrary('places');
    let token = new AutocompleteSessionToken();
    let used = false;
    // ORD-30 review: a session ends with a pick, or when the search is closed or cleared without one.
    const renew = () => {
        if (!used) return;
        token = new AutocompleteSessionToken();
        used = false;
    };

    return {
        /** Suggestions for what was typed, near `center` ([lat, lng]): [{ main, secondary, prediction }]. */
        suggest: async (input, center) => {
            used = true;
            const { suggestions } = await AutocompleteSuggestion.fetchAutocompleteSuggestions({
                input,
                sessionToken: token,
                includedRegionCodes: ['id'],
                language: 'id',
                region: 'id',
                ...(center ? { locationBias: { center: { lat: center[0], lng: center[1] }, radius: BIAS_METRES } } : {}),
            });

            return suggestionRows(suggestions);
        },
        /** The picked suggestion's point ([lat, lng]) or null; this ends the session, the next search starts a new one. */
        locate: async (row) => {
            const place = row.prediction.toPlace();
            await place.fetchFields({ fields: ['location'] });
            renew();

            return place.location ? [place.location.lat(), place.location.lng()] : null;
        },
        /** The search was closed or cleared without a pick: the next search starts a new session. */
        end: renew,
    };
}
