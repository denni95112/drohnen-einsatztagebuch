/*
 * Addresses and coordinates with Nominatim (OpenStreetMap).
 * Address.reverse(lat, lng) -> "Seeweg 14, 38300 Musterstadt"
 * Address.search(text, near) -> { latitude, longitude, name } or null. near = [lat, lng]: prefer places around it
 * Both throw if the service does not answer.
 */
window.Address = (function () {
    'use strict';

    const NOMINATIM = 'https://nominatim.openstreetmap.org/';

    async function get(path) {
        const abort = new AbortController();
        const timer = setTimeout(() => abort.abort(), 10000);
        try {
            const response = await fetch(NOMINATIM + path, { signal: abort.signal });
            if (!response.ok) throw new Error('no answer');
            return await response.json();
        } finally {
            clearTimeout(timer);
        }
    }

    // Without district, state and country
    function short(data) {
        const parts = data.address || {};
        const road = parts.road || parts.square || parts.pedestrian || parts.footway || parts.path || parts.track || parts.cycleway;
        const town = parts.city || parts.town || parts.village || parts.municipality || parts.hamlet;
        if (!road || !town) return data.display_name;
        return `${[road, parts.house_number].filter(Boolean).join(' ')}, ${[parts.postcode, town].filter(Boolean).join(' ')}`;
    }

    async function reverse(lat, lng) {
        const data = await get(`reverse?format=json&addressdetails=1&accept-language=de&lat=${lat}&lon=${lng}`);
        if (!data.display_name) throw new Error('no address');
        return short(data);
    }

    async function search(text, near = null) {
        const box = near ? `&viewbox=${near[1] - 0.6},${near[0] + 0.4},${near[1] + 0.6},${near[0] - 0.4}` : '';
        const [hit] = await get(`search?format=json&addressdetails=1&accept-language=de&limit=1&q=${encodeURIComponent(text)}${box}`);
        return hit ? { latitude: Number(hit.lat), longitude: Number(hit.lon), name: short(hit) } : null;
    }

    return { reverse, search };
})();
