/* global L, Address */
// New operation: position by GPS or map. Coordinates only reach the form when they are really chosen.

(function () {
    const DEFAULT_CENTER = [51.1657, 10.4515];
    const DEFAULT_ZOOM = 6;
    const NOMINATIM = 'https://nominatim.openstreetmap.org/';

    let map = null;
    let marker = null;
    let selectedAddress = ''; // Address of the search result under the marker
    // 'device' (automatic), 'gps' (button), 'address' (typed), 'mission' or 'user' (map)
    let positionSource = '';
    let gpsAddress = ''; // Address the button "Mein Standort" has found
    let addressRequest = 0;
    let pendingAddress = null; // Search for the typed address
    let devicePosition = null;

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
        showLocationHint();
    }

    // The location in the flight log needs coordinates
    function showLocationHint() {
        const hint = el('flugstandort-hint');
        if (hint) hint.hidden = formPosition() !== null || !el('create_flugstandort').checked;
    }

    function isFormPosition(lat, lng) {
        return el('gps_lat').value === lat.toFixed(6) && el('gps_lng').value === lng.toFixed(6);
    }

    async function lookUpAddress(lat, lng) {
        const typed = el('adresse').value;
        try {
            const address = await Address.reverse(lat, lng);
            // Do not overwrite what was typed while waiting
            if (el('adresse').value === typed && isFormPosition(lat, lng)) el('adresse').value = address;
        } catch (error) {
            if (isFormPosition(lat, lng)) setFormPosition(lat, lng, 'Die Adresse dazu war nicht abrufbar, bitte trag sie ein.');
        }
    }

    function clearFormPosition() {
        el('gps_lat').value = el('gps_lng').value = positionSource = '';
        showLocationHint();
    }

    // A typed address moves the coordinates, but not a point that was chosen on the map or comes from a mission
    async function followAddress() {
        const text = el('adresse').value.trim();
        const request = ++addressRequest;
        if (positionSource === 'user' || positionSource === 'mission') {
            setFormPosition(...formPosition(), positionSource === 'user'
                ? 'Sie bleiben beim Punkt, den du auf der Karte gewählt hast.' : 'Sie bleiben bei denen der Mission.');
            return;
        }
        // Only something added, for example "Hintereingang"
        if (positionSource === 'gps' && gpsAddress && text.includes(gpsAddress)) return;
        const near = formPosition() || devicePosition;
        const byButton = positionSource === 'gps';
        // Nobody chose these, so they must not stay at another address
        if (!byButton) clearFormPosition();
        if (text === '') {
            if (!byButton && devicePosition) useStoredDevicePosition();
            else if (!byButton) setPositionStatus('Noch keine Koordinaten (optional).');
            return;
        }
        const sourceBefore = positionSource;
        setPositionStatus('Koordinaten zur Adresse werden gesucht…');
        let hit = null;
        let problem = 'Die Adresse wurde auf der Karte nicht gefunden.';
        try {
            hit = await Address.search(text, near);
        } catch (error) {
            problem = 'Die Adresssuche antwortet nicht.';
        }
        // Typed again or another position chosen in the meantime
        if (request !== addressRequest || positionSource !== sourceBefore) return;
        if (hit) {
            setFormPosition(hit.latitude, hit.longitude, `Gefunden: ${hit.name}`);
            positionSource = 'address';
        } else if (byButton) {
            setFormPosition(...formPosition(), `${problem} Das ist weiter der Standort deines Geräts.`);
        } else {
            setPositionStatus(`${problem} Der Einsatz startet ohne Koordinaten, außer du nutzt „Mein Standort“ oder „Auf Karte wählen“.`);
        }
    }

    function startFollowing() {
        const search = followAddress().finally(() => { if (pendingAddress === search) pendingAddress = null; });
        pendingAddress = search;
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
        const missionBefore = mission;
        button.disabled = true;
        label.textContent = 'Standort wird ermittelt…';
        try {
            const [lat, lng] = await getPosition();
            // A mission chosen while waiting is the newer decision
            if (positionSource === 'mission' && mission !== missionBefore) return;
            setFormPosition(lat, lng);
            positionSource = 'gps';
            gpsAddress = '';
            const typed = el('adresse').value;
            await lookUpAddress(lat, lng);
            if (positionSource === 'gps' && el('adresse').value !== typed) gpsAddress = el('adresse').value;
            forgetReplaced();
        } catch (error) {
            setPositionStatus('Dein Gerät gibt keinen Standort weiter. Erlaube den Zugriff im Browser oder wähle den Ort auf der Karte.'
                + (formPosition() ? ' Die bisherigen Koordinaten bleiben eingetragen.' : ''));
        } finally {
            button.disabled = false;
            label.textContent = 'Mein Standort';
        }
    }

    // Store the position of the device even if nobody asks for it, but never replace a chosen one
    async function preloadPosition() {
        try {
            devicePosition = await getPosition();
            // A typed address has its own coordinates
            if (!formPosition() && el('adresse').value.trim() === '') useStoredDevicePosition();
        } catch (error) { /* coordinates are optional */ }
    }

    function useStoredDevicePosition() {
        setFormPosition(...devicePosition, 'Vom Gerät übernommen.');
        positionSource = 'device';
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
        positionSource = 'user';
        closeMapModal();
        if (address) el('adresse').value = address;
        else lookUpAddress(lat, lng).then(forgetReplaced);
        forgetReplaced();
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

    // ---- Mission from UAV-BOS ----
    // The same words may stand in every keyword, so only a single match counts
    const KEYWORDS = {
        'Personensuche': /personen-?\s?suche|vermisst|vermißt/,
        'Brandeinsatz': /brand(?!enburg|is)|(^|[^a-zäöüß])feuer(?![a-zäöüß])/,
        'Erkundung': /erkundung/,
        'Öl auf Gewässer': /(^|[^a-zäöüß])(ö|oe)l(?!spur).*(gewässer|wasser|fluss|kanal|hafen)|gewässerverunreinigung/,
        'Ölspur': /(ö|oe)lspur/,
        'Übung': /übung|probealarm/
    };
    // Also codes like H14
    const TECHNICAL_HELP = /^h\d|(^|[^a-zäöüß])thl?(?![a-zäöüß])|hilfeleistung|technische hilfe/;

    let mission = null;
    let chosenAt = 0;
    let filled = {}; // What the mission wrote into the form, to take back exactly that
    let kept = [];
    // From the start page: this mission is chosen as soon as it is loaded
    let wantedMission = new URLSearchParams(window.location.search).get('mission') || '';

    function typeForKeyword(keyword) {
        const text = keyword.normalize('NFC').toLowerCase();
        const matches = Object.keys(KEYWORDS).filter(type => KEYWORDS[type].test(text));
        if (!matches.length && TECHNICAL_HELP.test(text)) return 'sonst. TH';
        return matches.length === 1 ? matches[0] : '';
    }

    function typeInputs() {
        return [...document.querySelectorAll('input[name="einsatzart"]')];
    }

    function fillText(id, label, value) {
        const input = el(id);
        if (!value) return;
        if (input.value.trim() === '') {
            input.value = value.replace(/\s+/g, ' ');
            filled[id] = { label, value: input.value };
        } else if (input.value !== value) {
            kept.push(label);
        }
    }

    function useMission(item) {
        clearMission();
        mission = item;
        el('uavbos_mission_id').value = item.id;

        const type = typeForKeyword(item.label);
        const checked = typeInputs().find(input => input.checked);
        const wanted = typeInputs().find(input => input.value === type);
        if (wanted && !checked) {
            wanted.checked = true;
            filled.einsatzart = { label: 'Art des Einsatzes', value: type };
        } else if (wanted && checked !== wanted) {
            kept.push('Art des Einsatzes');
        }
        if (item.has_street) fillText('adresse', 'Einsatzort', item.address);
        // Without a position the service may report 0, 0
        const located = item.latitude !== null && item.longitude !== null && (item.latitude !== 0 || item.longitude !== 0);
        if (located && (positionSource === 'user' || positionSource === 'gps')) {
            kept.push('Koordinaten');
        } else if (located) {
            setFormPosition(item.latitude, item.longitude, 'Aus der Mission übernommen.');
            positionSource = 'mission';
            filled.position = { label: 'Koordinaten' };
            if (el('adresse').value.trim() === '') lookUpMissionAddress(item);
        }
        // Otherwise the address of the coordinates follows
        if (!item.has_street && positionSource !== 'mission') fillText('adresse', 'Einsatzort', item.address || item.location_comment);
        if (!located && item.address && el('adresse').value === item.address) startFollowing();
        fillText('einsatznummer', 'Einsatznummer', item.number);
        showMission();
    }

    // Position chosen after the mission: the note must not call it taken from the mission
    function forgetReplaced() {
        if (mission === null) return;
        if (positionSource !== 'mission') delete filled.position;
        ['adresse', 'einsatznummer'].forEach(id => {
            if (filled[id] && el(id).value !== filled[id].value) delete filled[id];
        });
        showMission();
    }

    async function lookUpMissionAddress(item) {
        const input = el('adresse');
        input.dataset.placeholder = input.dataset.placeholder || input.placeholder;
        input.placeholder = 'Adresse wird ermittelt…';
        await lookUpAddress(item.latitude, item.longitude);
        // Another mission may be waiting for its address
        if (mission === item || mission === null) input.placeholder = input.dataset.placeholder;
        if (mission !== item || positionSource !== 'mission') return;
        // The note of the mission is often no place, so it is only used without an address
        if (input.value === '') input.value = item.address || item.location_comment;
        const address = input.value;
        if (address === '') return;
        filled.adresse = { label: 'Einsatzort', value: address };
        showMission();
    }

    function clearMission() {
        ['adresse', 'einsatznummer'].forEach(id => {
            if (filled[id] && el(id).value === filled[id].value) el(id).value = '';
        });
        typeInputs().forEach(input => {
            if (filled.einsatzart && input.value === filled.einsatzart.value) input.checked = false;
        });
        if (positionSource === 'mission') {
            clearFormPosition();
            if (el('adresse').value.trim() !== '') startFollowing();
            else if (devicePosition) useStoredDevicePosition();
            else setPositionStatus('Noch keine Koordinaten (optional).');
            showLocationHint();
        }
        mission = null;
        filled = {};
        kept = [];
        el('uavbos_mission_id').value = '';
        showMission();
    }

    function showMission() {
        document.querySelectorAll('.mission').forEach(button => {
            button.setAttribute('aria-pressed', String(mission !== null && button.dataset.id === mission.id));
        });
        el('mission-clear').hidden = mission === null;
        if (mission === null) {
            el('mission-status').textContent = 'Tippe auf eine Mission, um ihre Angaben zu übernehmen.';
            return;
        }
        const labels = Object.values(filled).map(entry => entry.label);
        el('mission-status').textContent = [
            'Die Mission wird mit dem Einsatz verknüpft.',
            labels.length ? `Übernommen: ${labels.join(', ')}.` : '',
            kept.length ? `Schon ausgefüllt und nicht geändert: ${kept.join(', ')}.` : ''
        ].filter(Boolean).join(' ');
    }

    function missionButton(item) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'mission';
        button.dataset.id = item.id;
        const title = document.createElement('strong');
        title.textContent = item.label;
        const details = document.createElement('span');
        details.className = 'sub';
        details.textContent = [
            item.number && `Nr. ${item.number}`,
            item.address || item.location_comment,
            /\d/.test(item.started_at) && `seit ${item.started_at}`,
            item.linked && 'hat schon einen Einsatz'
        ].filter(Boolean).join(' · ');
        button.append(title);
        if (details.textContent) button.append(details);
        button.addEventListener('click', () => {
            // A double tap must not take the choice back at once
            if (!mission || mission.id !== item.id) {
                chosenAt = Date.now();
                useMission(item);
            } else if (Date.now() - chosenAt > 1000) {
                clearMission();
            }
        });
        return button;
    }

    async function loadMissions() {
        const status = el('mission-status');
        const finish = text => {
            status.textContent = text;
            el('mission-reload').hidden = false;
        };
        el('mission-reload').hidden = true;
        status.textContent = 'Laufende Missionen werden geladen…';
        const abort = new AbortController();
        const timer = setTimeout(() => abort.abort(), 40000);
        try {
            const response = await fetch('/api/v1/uavbos/missions', { headers: { 'Accept': 'application/json' }, signal: abort.signal });
            const result = await response.json();
            if (!response.ok || !Array.isArray(result.data)) throw new Error('unexpected answer');
            const running = result.data.filter(item => item.active);
            if (!running.length) {
                finish('In UAV-BOS läuft gerade keine Mission.');
                return;
            }
            el('mission-list').replaceChildren(...running.map(missionButton));
            el('mission-list').hidden = false;
            const wanted = running.find(item => item.id === wantedMission);
            if (wanted && !wanted.linked && mission === null) useMission(wanted);
            else showMission();
            if (wantedMission && !wanted) el('mission-status').textContent = 'Die gewählte Mission läuft nicht mehr. Tippe auf eine andere, um ihre Angaben zu übernehmen.';
            if (wanted && wanted.linked) el('mission-status').textContent = 'Zu dieser Mission gibt es schon einen Einsatz. Du findest ihn auf der Startseite.';
            wantedMission = '';
        } catch (error) {
            finish('Die Missionen konnten nicht geladen werden. Starte den Einsatz ohne Mission, du kannst sie später im Protokoll zuordnen.');
        } finally {
            clearTimeout(timer);
        }
    }

    // ---- Form ----
    let isSubmitting = false;
    let isWaiting = false;

    function onFormSubmit(event) {
        if (isSubmitting) {
            event.preventDefault(); // A double tap must not start two operations
            return;
        }
        if (pendingAddress) {
            // The coordinates of the address just typed are still missing, wait for them a moment
            event.preventDefault();
            if (isWaiting) return;
            isWaiting = true;
            const button = event.target.querySelector('button[type="submit"]');
            Promise.race([pendingAddress, new Promise(resolve => setTimeout(resolve, 5000))]).then(() => {
                addressRequest++; // too late now
                pendingAddress = null;
                isWaiting = false;
                button.click();
            });
            return;
        }
        isSubmitting = true;
    }

    document.addEventListener('DOMContentLoaded', () => {
        el('gps-btn').addEventListener('click', useDevicePosition);
        el('adresse').addEventListener('change', () => {
            startFollowing();
            forgetReplaced();
        });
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
        if (el('create_flugstandort')) el('create_flugstandort').addEventListener('change', showLocationHint);
        showLocationHint();
        preloadPosition();
        if (window.neuerEinsatzConfig.uavBos) {
            el('mission-clear').addEventListener('click', clearMission);
            el('mission-reload').addEventListener('click', loadMissions);
            loadMissions();
        }
    });
})();
