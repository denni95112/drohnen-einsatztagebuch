/* global L */
// New operation: position by GPS or map. Coordinates only reach the form when they are really chosen.

(function () {
    const DEFAULT_CENTER = [51.1657, 10.4515];
    const DEFAULT_ZOOM = 6;
    const NOMINATIM = 'https://nominatim.openstreetmap.org/';

    let map = null;
    let marker = null;
    let selectedAddress = ''; // Address of the search result under the marker

    const el = id => document.getElementById(id);

    // ---- Position in the form ----
    function formPosition() {
        const lat = parseFloat(el('gps_lat').value);
        const lng = parseFloat(el('gps_lng').value);
        return Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : null;
    }

    function setPositionStatus(text) {
        el('position-status').textContent = text;
    }

    function setFormPosition(lat, lng, note = '') {
        el('gps_lat').value = lat.toFixed(6);
        el('gps_lng').value = lng.toFixed(6);
        const number = value => value.toFixed(5).replace('.', ',');
        setPositionStatus(`Koordinaten: ${number(lat)} / ${number(lng)}. ${note}`.trim());
        const error = el('flugstandort-error');
        if (error) error.hidden = true;
    }

    async function lookUpAddress(lat, lng) {
        const typed = el('adresse').value;
        try {
            const response = await fetch(`${NOMINATIM}reverse?format=json&lat=${lat}&lon=${lng}`);
            const data = await response.json();
            if (!data.display_name) throw new Error('no address');
            // Do not overwrite what was typed while waiting
            if (el('adresse').value === typed) el('adresse').value = data.display_name;
        } catch (error) {
            setFormPosition(lat, lng, 'Die Adresse dazu war nicht abrufbar, bitte trag sie ein.');
        }
    }

    // ---- GPS ----
    function getPosition() {
        return new Promise((resolve, reject) => {
            if (!navigator.geolocation) return reject(new Error('no geolocation'));
            navigator.geolocation.getCurrentPosition(p => resolve([p.coords.latitude, p.coords.longitude]), reject, { timeout: 20000 });
        });
    }

    async function useDevicePosition() {
        const button = el('gps-btn');
        const label = el('gps-btn-text');
        button.disabled = true;
        label.textContent = 'Standort wird ermittelt…';
        try {
            const [lat, lng] = await getPosition();
            setFormPosition(lat, lng);
            await lookUpAddress(lat, lng);
        } catch (error) {
            setPositionStatus('Dein Gerät gibt keinen Standort weiter. Erlaube den Zugriff im Browser oder wähle den Ort auf der Karte.');
        } finally {
            button.disabled = false;
            label.textContent = 'Mein Standort';
        }
    }

    // Store the position of the device even if nobody asks for it, but never replace a chosen one
    async function preloadPosition() {
        try {
            const [lat, lng] = await getPosition();
            if (!formPosition()) setFormPosition(lat, lng, 'Vom Gerät übernommen.');
        } catch (error) { /* coordinates are optional */ }
    }

    // ---- Map dialog ----
    function setMarker(latLng, address = '') {
        if (marker) {
            marker.setLatLng(latLng);
        } else {
            marker = L.marker(latLng, { draggable: true, alt: 'Einsatzort' }).addTo(map);
            marker.on('dragend', () => { selectedAddress = ''; });
        }
        selectedAddress = address;
        el('map-modal-apply').disabled = false;
    }

    function removeMarker() {
        if (marker) marker.remove();
        marker = null;
        selectedAddress = '';
        el('map-modal-apply').disabled = true;
    }

    function showMap() {
        if (typeof L === 'undefined') {
            showSearchMessage('Die Karte konnte nicht geladen werden. Bitte lade die Seite neu.', true);
            return;
        }
        if (!map) {
            map = L.map('map-picker-container', { scrollWheelZoom: true });
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
            }).addTo(map);
            map.on('click', event => setMarker(event.latlng));
        }
        map.invalidateSize();
        const position = formPosition();
        map.setView(position || DEFAULT_CENTER, position ? 14 : DEFAULT_ZOOM);
        removeMarker();
        if (position) setMarker(position);
    }

    function isMapOpen() {
        return el('map-picker-modal').style.display === 'block';
    }

    function openMapModal() {
        el('map-picker-modal').style.display = 'block';
        document.body.style.overflow = 'hidden';
        document.querySelector('.map-dialog').focus();
        // Leaflet needs the size of the visible container
        requestAnimationFrame(showMap);
    }

    function closeMapModal() {
        el('map-picker-modal').style.display = 'none';
        document.body.style.overflow = '';
        el('map-search-msg').hidden = true;
        el('map-search-results').hidden = true;
        el('map-picker-open').focus();
    }

    function applyMapSelection() {
        if (!marker) return;
        const { lat, lng } = marker.getLatLng().wrap();
        const address = selectedAddress;
        setFormPosition(lat, lng);
        closeMapModal();
        if (address) el('adresse').value = address;
        else lookUpAddress(lat, lng);
    }

    // ---- Search in the map dialog ----
    function showSearchMessage(text, isError = false) {
        const message = el('map-search-msg');
        message.textContent = text;
        message.className = isError ? 'error-message' : 'hint';
        message.hidden = false;
    }

    async function runMapSearch() {
        const query = el('map-search-q').value.trim();
        const button = el('map-search-btn');
        const list = el('map-search-results');
        if (button.disabled) return;
        list.hidden = true;
        if (query.length < 2) {
            showSearchMessage('Gib mindestens 2 Zeichen ein.', true);
            return;
        }

        button.disabled = true;
        showSearchMessage('Suche läuft…');
        try {
            const response = await fetch(`${NOMINATIM}search?format=json&q=${encodeURIComponent(query)}&limit=5&dedupe=1`, {
                headers: { 'Accept': 'application/json', 'Accept-Language': 'de, en;q=0.9' }
            });
            if (response.status === 429) {
                showSearchMessage('Zu viele Anfragen. Warte kurz und such noch einmal.', true);
                return;
            }
            const items = await response.json();
            if (!Array.isArray(items)) throw new Error('unexpected answer');
            if (!items.length) {
                showSearchMessage('Kein Treffer. Versuch es mit einem anderen Begriff.', true);
                return;
            }
            el('map-search-msg').hidden = true;
            list.replaceChildren(...items.map(item => {
                const entry = document.createElement('li');
                const choose = document.createElement('button');
                choose.type = 'button';
                choose.textContent = item.display_name || `${item.lat}, ${item.lon}`;
                choose.addEventListener('click', () => useSearchResult(item));
                entry.append(choose);
                return entry;
            }));
            list.hidden = false;
        } catch (error) {
            showSearchMessage('Die Suche ist nicht erreichbar. Prüfe die Internetverbindung oder tippe auf die Karte.', true);
        } finally {
            button.disabled = false;
        }
    }

    function useSearchResult(item) {
        const lat = parseFloat(item.lat);
        const lng = parseFloat(item.lon);
        if (!map || !Number.isFinite(lat) || !Number.isFinite(lng)) return;
        setMarker([lat, lng], item.display_name || '');
        el('map-search-results').hidden = true;
        map.invalidateSize();
        const box = (item.boundingbox || []).map(parseFloat);
        if (box.length === 4 && box.every(Number.isFinite)) {
            map.fitBounds([[box[0], box[2]], [box[1], box[3]]], { padding: [24, 24], maxZoom: 16 });
        } else {
            map.setView([lat, lng], 14);
        }
        showSearchMessage(`Gewählt: ${item.display_name || 'Position auf der Karte'}`);
    }

    // ---- Form ----
    let isSubmitting = false;

    function onFormSubmit(event) {
        if (isSubmitting) {
            event.preventDefault(); // A double tap must not start two operations
            return;
        }
        const checkbox = el('create_flugstandort');
        if (window.neuerEinsatzConfig.dashboardApi && checkbox && checkbox.checked && !formPosition()) {
            event.preventDefault();
            const error = el('flugstandort-error');
            error.textContent = 'Für den Standort im Flug- und Dienstbuch fehlen Koordinaten. Nutze „Mein Standort“ oder „Auf Karte wählen“.';
            error.hidden = false;
            error.scrollIntoView({ block: 'center' });
            return;
        }
        isSubmitting = true;
    }

    document.addEventListener('DOMContentLoaded', () => {
        el('gps-btn').addEventListener('click', useDevicePosition);
        el('map-picker-open').addEventListener('click', openMapModal);
        el('map-modal-close').addEventListener('click', closeMapModal);
        el('map-modal-cancel').addEventListener('click', closeMapModal);
        el('map-modal-apply').addEventListener('click', applyMapSelection);
        el('map-picker-modal').addEventListener('click', event => {
            if (event.target.id === 'map-picker-modal') closeMapModal();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && isMapOpen()) closeMapModal();
        });
        el('map-search-btn').addEventListener('click', runMapSearch);
        el('map-search-q').addEventListener('keydown', event => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            runMapSearch();
        });
        el('new-operation-form').addEventListener('submit', onFormSubmit);
        // Coming back with the browser's back button
        window.addEventListener('pageshow', () => { isSubmitting = false; });
        preloadPosition();
    });
})();
