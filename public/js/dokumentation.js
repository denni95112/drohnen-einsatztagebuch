// Running operation: flights and quick reports per drone, log, completion
(function () {
    'use strict';

    const einsatzId = parseInt(document.body.dataset.einsatzId, 10);
    const dashboardEnabled = document.body.dataset.dashboardEnabled === '1';
    const logUrl = `/api/v1/einsatz/${einsatzId}/dokumentation`;
    const tbody = document.querySelector('#eintraegeTabelle tbody');
    const cards = Array.from(document.querySelectorAll('.quick-action'));
    const pageLoaded = Date.now();

    // ---- Storage: crew and running flight are remembered on this device ----
    const memory = {}; // Fallback if the browser blocks localStorage

    function read(key) {
        try { return localStorage.getItem(key); } catch (e) { return key in memory ? memory[key] : null; }
    }
    function write(key, value) {
        try {
            if (value === null) localStorage.removeItem(key);
            else localStorage.setItem(key, value);
        } catch (e) {
            memory[key] = value;
        }
    }
    const crewKey = card => `einsatz_${einsatzId}_drohne_${card.dataset.drohneId}`;
    const startKey = card => crewKey(card) + '_startzeit';

    // Start of the running flight in milliseconds, 0 = on the ground
    function flightStart(card) {
        return parseInt(read(startKey(card)), 10) || 0;
    }

    // ---- Requests ----
    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]').content;
    }

    async function fetchPage() {
        return new DOMParser().parseFromString(await (await fetch(window.location.href)).text(), 'text/html');
    }

    // The server forgets the token after a while without requests, the login lasts longer
    async function renewCsrfToken() {
        const meta = (await fetchPage()).querySelector('meta[name="csrf-token"]');
        if (!meta) return false;
        document.querySelector('meta[name="csrf-token"]').content = meta.content;
        document.querySelectorAll('input[name="csrf_token"]').forEach(input => { input.value = meta.content; });
        return true;
    }

    // Throws an Error with a message for the user. error.unanswered: it is unknown whether the server did it
    async function request(url, body, seconds = 15, retry = true) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), seconds * 1000);
        let response, raw;
        try {
            response = await fetch(url, body === undefined ? { signal: controller.signal } : {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
                body: JSON.stringify(body),
                signal: controller.signal
            });
            raw = await response.text();
        } catch (e) {
            const error = new Error('Keine Verbindung zum Server.');
            error.unanswered = true;
            throw error;
        } finally {
            clearTimeout(timer);
        }
        let data = {};
        try { data = JSON.parse(raw) || {}; } catch (e) { /* handled below */ }
        if (response.ok && data.success) return data.data;

        const code = data.error && data.error.code;
        if (code === 'CSRF_ERROR' && retry && await renewCsrfToken().catch(() => false)) {
            return request(url, body, seconds, false);
        }
        if (response.status === 401 || code === 'CSRF_ERROR') {
            throw new Error('Du bist nicht mehr angemeldet. Lade die Seite neu und melde dich an.');
        }
        const error = new Error((data.error && data.error.message) || `Der Server meldet einen Fehler (${response.status}).`);
        error.unanswered = !data.error; // e.g. a gateway timeout
        error.code = code;
        throw error;
    }

    function showMessage(element, text) {
        element.textContent = text;
        element.hidden = !text;
    }

    function announce(text) {
        document.getElementById('announcer').textContent = text;
    }

    // ---- Log ----
    let newestFirst = true;
    let lastLine = Math.max(0, ...Array.from(tbody.rows, row => Number(row.cells[0].textContent)));

    function createRow(entry) {
        const [date, time] = entry.zeitpunkt.split(' ');
        const [year, month, day] = date.split('-');
        const row = document.createElement('tr');
        const [number, when, text] = [0, 1, 2].map(() => row.appendChild(document.createElement('td')));
        number.className = when.className = 'num';
        number.textContent = entry.zeilennummer;
        const timeElement = when.appendChild(document.createElement('time'));
        timeElement.dateTime = `${date}T${time}`;
        timeElement.title = `${day}.${month}.${year}, ${time}`;
        timeElement.textContent = (date === document.body.dataset.startDay ? '' : `${day}.${month}. `) + time.slice(0, 5);
        text.textContent = entry.text;
        return row;
    }

    // Entries come newest first
    async function loadLog() {
        const entries = await request(logUrl);
        // An entry saved while waiting is already in the table, but not in this answer
        if (entries.length && Number(entries[0].zeilennummer) < lastLine) return entries;
        const rows = entries.map(createRow);
        tbody.replaceChildren(...(newestFirst ? rows : rows.reverse()));
        lastLine = entries.length ? Number(entries[0].zeilennummer) : 0;
        document.getElementById('log-empty').hidden = entries.length > 0;
        return entries;
    }

    async function saveEntry(text) {
        const before = lastLine;
        let entry;
        try {
            entry = await request(logUrl, { text });
        } catch (error) {
            if (!error.unanswered) throw error;
            // Only the answer may be lost, then a second attempt would be a duplicate
            const entries = await loadLog().catch(() => {
                throw new Error('Keine Verbindung zum Server. Der Eintrag wurde nicht gespeichert. Versuche es noch einmal, sobald du wieder Empfang hast.');
            });
            entry = entries.find(e => Number(e.zeilennummer) > before && e.text === text.trim());
            if (!entry) throw new Error('Der Eintrag wurde nicht gespeichert. Versuche es noch einmal.');
            return;
        }
        const row = createRow(entry);
        row.className = 'new';
        if (newestFirst) tbody.prepend(row);
        else tbody.append(row);
        lastLine = Number(entry.zeilennummer);
        document.getElementById('log-empty').hidden = true;
        // Another device has written in the meantime
        if (lastLine > before + 1) loadLog().catch(() => { /* the own entry is visible */ });
    }

    document.getElementById('log-order').addEventListener('click', event => {
        newestFirst = !newestFirst;
        tbody.append(...Array.from(tbody.rows).reverse());
        event.target.textContent = newestFirst ? 'Älteste zuerst' : 'Neueste zuerst';
    });

    // ---- Drones ----
    let logWeather = async () => {}; // Set below if UAV-BOS is active
    const field = (card, name) => card.querySelector('.' + name);

    function readCrew(card) {
        const location = field(card, 'flugstandort');
        return {
            pilot: field(card, 'pilot').value,
            copilot: field(card, 'copilot').value,
            akku: field(card, 'akku').value.trim(),
            location_id: location ? location.value : ''
        };
    }

    function saveCrew(card) {
        write(crewKey(card), JSON.stringify(readCrew(card)));
    }

    function restoreCrew(card) {
        let data;
        try { data = JSON.parse(read(crewKey(card))) || {}; } catch (e) { data = {}; }
        ['pilot', 'copilot'].forEach(name => {
            const select = field(card, name);
            if (!data[name]) return;
            const known = Array.from(select.options).some(option => option.value === data[name]);
            // Whoever is in the air stays in the landing entry, even if no longer marked as present
            if (!known && flightStart(card)) select.add(new Option(data[name], data[name]));
            if (known || flightStart(card)) select.value = data[name];
        });
        // Do not log the same person twice when nobody has chosen the co-pilot yet
        const copilot = field(card, 'copilot');
        if (!data.copilot) {
            const other = Array.from(copilot.options).find(option => option.value !== field(card, 'pilot').value);
            if (other) copilot.value = other.value;
        }
        if (data.akku) field(card, 'akku').value = data.akku;
        const location = field(card, 'flugstandort');
        if (location && data.location_id !== undefined) {
            location.value = data.location_id;
            if (location.selectedIndex < 0) location.value = '';
        }
    }

    function formatClock(seconds, withHours) {
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor(seconds / 60) % 60;
        const rest = ':' + String(seconds % 60).padStart(2, '0');
        return hours || withHours ? `${hours}:${String(minutes).padStart(2, '0')}${rest}` : minutes + rest;
    }

    function updateClocks() {
        const clock = document.getElementById('operation-clock');
        if (clock) {
            clock.textContent = formatClock(Number(clock.dataset.elapsed) + Math.max(0, Math.floor((Date.now() - pageLoaded) / 1000)), true);
        }
        cards.forEach(card => {
            const start = flightStart(card);
            if (start) field(card, 'flugdauer').textContent = formatClock(Math.max(0, Math.floor((Date.now() - start) / 1000)));
        });
    }

    // A card is busy while its entry is being saved
    function renderCard(card) {
        const busy = card.dataset.busy === '1';
        const flying = flightStart(card) > 0;
        const button = field(card, 'flight');
        card.classList.toggle('flying', flying);
        button.dataset.status = flying ? 'gestartet' : 'gelandet';
        button.textContent = flying ? 'Gelandet' : 'Gestartet';
        button.setAttribute('aria-label', `${card.dataset.drohneName}: ${button.textContent}`);
        button.classList.toggle('btn-air', flying);
        button.classList.toggle('btn-primary', !flying);
        field(card, 'ground').hidden = flying;
        field(card, 'flugdauer').hidden = !flying;
        ['pilot', 'copilot', 'akku'].forEach(name => { field(card, name).disabled = flying || busy; });
        updateClocks();
    }

    function setBusy(card, busy) {
        card.dataset.busy = busy ? '1' : '';
        field(card, 'flight').setAttribute('aria-disabled', String(busy));
    }

    async function toggleFlight(card) {
        if (card.dataset.busy === '1') return;
        const name = card.dataset.drohneName;
        const button = field(card, 'flight');
        const message = field(card, 'message');
        const start = flightStart(card);
        // The same operation is open in another tab, where the state has just changed
        if ((button.dataset.status === 'gestartet') !== (start > 0)) {
            renderCard(card);
            return;
        }
        const crew = readCrew(card);
        const now = Date.now();
        showMessage(message, '');

        if (!start) {
            if (!crew.pilot) {
                showMessage(message, 'Es ist kein Pilot ausgewählt. Trage unter „Einsatzdaten ändern“ ein, wer anwesend ist.');
                return;
            }
            if (dashboardEnabled && !(/^\d{1,3}$/.test(crew.akku) && Number(crew.akku) > 0)) {
                showMessage(message, 'Trage zuerst die Akku-Nummer ein (1 bis 999). Ohne sie nimmt das Flug- und Dienstbuch den Flug nicht an.');
                field(card, 'akku').focus();
                return;
            }
        }

        setBusy(card, true);
        let text = `${name} mit Pilot ${crew.pilot} und Co-Pilot ${crew.copilot} ist mit Akku ${crew.akku} `;
        if (start) {
            const seconds = Math.max(0, Math.floor((now - start) / 1000));
            text += `gelandet. Flugdauer: ${String(Math.floor(seconds / 60)).padStart(2, '0')} Min ${String(seconds % 60).padStart(2, '0')} Sec`;
        } else {
            text += 'gestartet.';
            saveCrew(card);
            // Before the request, so that a reload in between does not lose the flight
            write(startKey(card), String(now));
        }
        button.textContent = 'Wird gespeichert…';
        ['pilot', 'copilot', 'akku'].forEach(input => { field(card, input).disabled = true; });

        try {
            await saveEntry(text);
        } catch (error) {
            if (!start) write(startKey(card), null);
            setBusy(card, false);
            renderCard(card);
            showMessage(message, `${start ? 'Landung' : 'Start'} nicht eingetragen. ${error.message}`);
            return;
        }
        if (start) write(startKey(card), null);
        renderCard(card);
        announce(start ? `${name} gelandet` : `${name} gestartet`);
        // The second tap of a double tap must not hit the opposite action
        setTimeout(() => {
            setBusy(card, false);
            renderCard(card);
        }, 1500);
        if (start && dashboardEnabled) sendFlight(card, crew, start, now);
        // Without a message: the start is logged, and the weather line shows a failure
        if (!start) logWeather().catch(() => {});
    }

    async function sendFlight(card, crew, start, end) {
        const flight = {
            pilot: crew.pilot,
            copilot: crew.copilot,
            drone_id: card.dataset.drohneId,
            battery_number: parseInt(crew.akku, 10) || 0,
            flight_start: new Date(start).toISOString(),
            flight_end: new Date(end).toISOString()
        };
        if (crew.location_id) flight.location_id = parseInt(crew.location_id, 10);
        try {
            // The server itself waits up to 15 seconds for each of its two requests
            await request('/api/v1/flights', flight, 40);
        } catch (error) {
            const time = ms => new Date(ms).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
            showMessage(field(card, 'message'),
                `Der Flug von ${crew.pilot} (${time(start)} bis ${time(end)} Uhr, Akku ${crew.akku}) steht im Protokoll, aber ` +
                (error.unanswered ? 'das Flug- und Dienstbuch hat ihn nicht bestätigt. Prüfe dort, ob er fehlt.'
                    : `nicht im Flug- und Dienstbuch: ${error.message.replace(/[.\s]+$/, '')}. Trage ihn dort nach.`));
        }
    }

    async function report(card, button) {
        if (button.getAttribute('aria-disabled') === 'true') return;
        const label = button.textContent;
        const message = field(card, 'message');
        button.setAttribute('aria-disabled', 'true');
        showMessage(message, '');
        try {
            await saveEntry(`${card.dataset.drohneName} mit Pilot ${field(card, 'pilot').value}${button.dataset.report}`);
            button.textContent = 'Eingetragen';
            announce(`${label} eingetragen`);
            await new Promise(resolve => setTimeout(resolve, 2000));
        } catch (error) {
            showMessage(message, `„${label}“ nicht eingetragen. ${error.message}`);
        }
        button.textContent = label;
        button.removeAttribute('aria-disabled');
    }

    cards.forEach(card => {
        restoreCrew(card);
        renderCard(card);
        card.addEventListener('input', () => saveCrew(card));
        card.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) return;
            if (button.classList.contains('flight')) toggleFlight(card);
            else report(card, button);
        });
    });
    // Same operation in another tab of this browser
    window.addEventListener('storage', () => cards.forEach(card => {
        if (card.dataset.busy === '1') return;
        restoreCrew(card);
        renderCard(card);
    }));
    updateClocks();
    setInterval(updateClocks, 1000);

    // ---- Own entry ----
    const form = document.getElementById('newEntryForm');
    const textEntry = document.getElementById('textEntry');
    if (form) {
        const button = form.querySelector('button');
        const label = button.textContent;
        const message = document.getElementById('entry-message');
        const fitHeight = () => {
            textEntry.style.height = 'auto';
            textEntry.style.height = textEntry.scrollHeight + 2 + 'px';
        };
        textEntry.addEventListener('input', fitHeight);
        textEntry.addEventListener('keydown', event => {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                button.click();
            }
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const text = textEntry.value;
            if (text.trim() === '' || textEntry.readOnly) return;
            textEntry.readOnly = true;
            button.setAttribute('aria-disabled', 'true');
            showMessage(message, '');
            try {
                await saveEntry(text);
                textEntry.value = '';
                announce('Eingetragen');
                // On phones the live situation may be between the field and the new row
                button.textContent = 'Eingetragen';
                setTimeout(() => { button.textContent = label; }, 2000);
            } catch (error) {
                showMessage(message, error.message);
            }
            textEntry.readOnly = false;
            button.removeAttribute('aria-disabled');
            fitHeight();
            textEntry.focus();
        });
    }

    // ---- UAV-BOS: mission, flight heights, live situation and weather ----
    const uavBos = document.getElementById('uavbos');
    if (uavBos) {
        const select = document.getElementById('uavbos-mission');
        const saveButton = document.getElementById('uavbos-save');
        const state = document.getElementById('uavbos-state');
        const message = document.getElementById('uavbos-message');
        const mission = () => document.body.dataset.uavbosMission;
        let polling = false;

        // Settings of the operation. An answer that was on its way during a change is outdated
        let settingsVersion = 0;
        let saving = 0;
        const save = async (action, body, seconds) => {
            settingsVersion++;
            saving++;
            try {
                return await request(`/api/v1/uavbos/${einsatzId}/${action}`, body, seconds);
            } finally {
                saving--;
            }
        };

        const showHeights = heights => cards.forEach(card => {
            const height = heights[card.dataset.uavbosDevice];
            const label = field(card, 'height');
            label.hidden = height === undefined;
            if (height !== undefined) label.textContent = `${Number(height).toLocaleString('de-DE')} m`;
        });

        const pollHeights = async () => {
            if (!mission() || polling) return;
            polling = true;
            try {
                // The server asks UAV-BOS once per drone
                const result = await request(`/api/v1/uavbos/${einsatzId}/heights`, {}, 55);
                showHeights(result.heights || {});
                if (result.entries.length) await loadLog();
                state.textContent = 'Höhen zuletzt abgefragt um ' + new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + ' Uhr';
                showMessage(message, '');
            } catch (error) {
                state.textContent = 'Höhen werden zurzeit nicht abgefragt';
                showHeights({});
                showMessage(message, error.message);
            }
            polling = false;
        };

        const selectMission = () => {
            if (mission() && !Array.from(select.options).some(option => option.value === mission())) {
                select.add(new Option('Ausgewählte Mission (nicht mehr verfügbar)', mission()));
            }
            select.value = mission();
        };

        const setMission = id => {
            const untouched = !select.disabled && select.value === mission();
            document.body.dataset.uavbosMission = id;
            if (untouched) selectMission();
            state.textContent = id ? 'Mission ausgewählt' : 'keine Mission';
            showMessage(message, '');
            showHeights({});
            clearDrones('');
            renderLive();
            pollHeights();
            refresh();
        };

        // Loaded on demand, so that a slow service does not delay the page
        let loaded = false;
        uavBos.addEventListener('toggle', async () => {
            if (!uavBos.open || loaded) return;
            loaded = true;
            try {
                const missions = await request('/api/v1/uavbos/missions', undefined, 40);
                select.replaceChildren(new Option('Keine Mission', ''), ...missions.map(item =>
                    new Option(`${item.label} (${item.started_at}${item.active ? ', läuft' : ''})`, item.id)));
                selectMission();
                select.disabled = saveButton.disabled = false;
                showMessage(message, '');
            } catch (error) {
                loaded = false;
                select.replaceChildren(new Option('Nicht geladen', ''));
                showMessage(message, `Die Missionen konnten nicht geladen werden. ${error.message} Klappe den Bereich zu und wieder auf, um es noch einmal zu versuchen.`);
            }
        });

        saveButton.addEventListener('click', async () => {
            saveButton.disabled = true;
            try {
                const result = await save('mission', { mission_id: select.value }, 40);
                setMission(result.mission_id || '');
            } catch (error) {
                showMessage(message, `Die Mission wurde nicht gespeichert. ${error.message}`);
            }
            saveButton.disabled = false;
        });

        // -- Live situation: every 10 seconds while it is open. Each device remembers whether it is --
        const LIVE_KEY = 'operation-live-closed';
        const LIVE_INTERVAL = 10000;
        const SETTINGS_INTERVAL = 60000; // Weather and changes of other devices
        const LIVE_MAX_AGE = 30000; // One lost answer is normal with bad reception
        const WEATHER_MAX_AGE = 180000;
        const live = document.getElementById('live');
        const liveNote = document.getElementById('live-note');
        const liveTime = document.getElementById('live-time');
        const mapBox = document.getElementById('live-map');
        const droneBox = document.getElementById('live-drones');
        const weatherLine = document.getElementById('weather');
        const weatherOn = document.getElementById('weather-on');
        try { live.open = localStorage.getItem(LIVE_KEY) !== '1'; } catch (error) { /* stays open */ }
        let liveOpen = live.open;
        let station = weatherOn.dataset.station;
        let operation = null;
        let map = null;
        let mapLoading = false;
        let requested = false;
        let due = true;
        let ended = false;
        let lastRequest = 0;
        let dronesAt = 0; // 0 = no drones are shown
        let weatherAt = Date.now();
        let liveError = '';

        const liveShown = () => live.open && mission() !== '' && !ended && !document.body.classList.contains('side-closed');

        // The outage is announced once, the regular updates never
        const showLiveNote = text => {
            if (text && text !== liveNote.textContent) announce(text);
            showMessage(liveNote, text);
        };

        const clearDrones = note => {
            dronesAt = 0;
            droneBox.replaceChildren();
            if (map && operation) map.update({ operation, drones: [] });
            liveTime.textContent = note || ended ? '' : 'Wird geladen…';
            showLiveNote(note);
        };

        const renderLive = () => {
            const shown = liveShown();
            const appeared = shown && document.getElementById('live-body').hidden;
            live.hidden = mission() === '';
            document.getElementById('live-body').hidden = !shown;
            document.getElementById('log-area').classList.toggle('with-live', shown);
            if (!shown) clearDrones('');
            else if (appeared && map) map.resize();
        };

        // Not in the page itself: a slow map library must not delay the log
        const showMap = async data => {
            if (map) {
                map.update(data);
                return;
            }
            if (mapLoading) return;
            mapLoading = true;
            try {
                if (!window.L) {
                    await new Promise((resolve, reject) => {
                        const script = document.createElement('script');
                        script.src = live.dataset.leaflet;
                        script.onload = resolve;
                        script.onerror = () => { script.remove(); reject(new Error()); };
                        document.head.append(script);
                    });
                }
                // Hidden or without a mission in the meantime
                if (liveShown() && dronesAt) {
                    mapBox.replaceChildren();
                    map = LiveMap.create(mapBox);
                    map.update(data);
                }
            } catch (error) {
                const text = document.createElement('p');
                text.className = 'empty';
                text.textContent = 'Die Karte konnte nicht geladen werden. Es wird weiter versucht.';
                mapBox.replaceChildren(text);
            }
            mapLoading = false;
        };

        const showLive = data => {
            liveError = '';
            dronesAt = Date.now();
            showLiveNote('');
            liveTime.textContent = `Stand ${new Date().toLocaleTimeString('de-DE')} Uhr`;
            if (data.drones.length) LiveMap.renderDrones(droneBox, data);
            else droneBox.textContent = 'Der Mission ist in UAV-BOS keine Drohne zugeordnet.';
            showMap(data);
        };

        const liveFailed = text => {
            liveError = `${text.replace(/[.\s]+$/, '')}. Positionen und Akkustände erscheinen wieder, sobald neue Daten kommen.`;
            if (liveShown() && !dronesAt) clearDrones(liveError);
        };

        const operationEnded = () => {
            ended = true;
            renderLive();
            weatherLine.hidden = true;
            const text = 'Der Einsatz wurde auf einem anderen Gerät abgeschlossen. Lade die Seite neu.';
            showMessage(live.hidden || !live.open || document.body.classList.contains('side-closed') ? document.getElementById('page-message') : document.getElementById('live-message'), text);
        };

        const applyLive = (data, withDrones) => {
            if (!data.operation.running) {
                operationEnded();
                return;
            }
            operation = data.operation;
            if (data.mission_linked !== (mission() !== '')) {
                // Changed on another device. Only the page itself knows the ID
                if (!data.mission_linked) setMission('');
                else fetchPage().then(page => {
                    const id = page.body.dataset.uavbosMission;
                    if (id && !mission() && !saving) setMission(id);
                }).catch(() => { /* again at the next return to the page */ });
            }
            station = data.weather_station_id || '';
            renderLive();
            renderWeatherForm();
            if (station && !data.weather_loading) {
                weatherAt = Date.now();
                weatherLine.textContent = LiveMap.weatherText(data.weather)
                    || 'Wetter: UAV-BOS liefert keine Werte. Prüfe dort die Station und das Recht weather:read.';
            }
            if (!liveShown() || !data.mission_linked || !withDrones || data.loading) return;
            if (data.error) liveFailed(data.error);
            else showLive(data);
        };

        const fetchLive = async () => {
            const version = settingsVersion;
            requested = true;
            due = false;
            lastRequest = Date.now();
            try {
                if (!window.LiveMap) throw new Error('Die Seite wurde nicht vollständig geladen. Lade sie neu.');
                const withDrones = liveShown();
                const data = await request(`/api/v1/live/${einsatzId}${withDrones ? '' : '?drones=0'}`, undefined, 35);
                if (version === settingsVersion) applyLive(data, withDrones);
                // Changed meanwhile, or just opened
                if (version !== settingsVersion || (liveShown() && !withDrones)) due = true;
            } catch (error) {
                liveFailed(error.message);
            }
            requested = false;
        };

        // Once per second
        const tick = () => {
            const age = since => Math.abs(Date.now() - since); // The clock may be set back
            if (dronesAt && age(dronesAt) > LIVE_MAX_AGE) clearDrones(liveError);
            if (station && age(weatherAt) > WEATHER_MAX_AGE) weatherLine.textContent = 'Wetter: zurzeit keine Verbindung.';
            if (requested || saving || ended || document.hidden) return;
            const interval = liveShown() ? LIVE_INTERVAL : SETTINGS_INTERVAL;
            if (due || age(lastRequest) >= interval) fetchLive();
        };
        const refresh = () => {
            due = true;
            tick();
        };

        live.addEventListener('toggle', () => {
            // The browser also reports the state at the start
            if (live.open === liveOpen) return;
            liveOpen = live.open;
            try { localStorage.setItem(LIVE_KEY, liveOpen ? '0' : '1'); } catch (error) { /* only for now */ }
            renderLive();
            if (liveShown()) refresh();
        });

        // -- Weather --
        const stationSelect = document.getElementById('weather-station');
        const weatherMessage = document.getElementById('weather-message');
        const weatherProgress = document.getElementById('weather-progress');
        let stations = null;
        let choosing = false; // Checked, but none of several stations selected yet
        let weatherBusy = false;

        const renderWeatherForm = () => {
            weatherLine.hidden = !station;
            if (weatherBusy) return;
            if (station) choosing = false;
            weatherOn.checked = station !== '' || choosing;
            document.getElementById('weather-choice').hidden = !weatherOn.checked || !stations || stations.length < 2;
            if (!stations || document.activeElement === stationSelect) return;
            stationSelect.replaceChildren(new Option('Bitte wählen', ''), ...stations.map(item => new Option(item.name, item.id)));
            if (station && !stations.some(item => item.id === station)) {
                stationSelect.add(new Option('Ausgewählte Station (nicht mehr verfügbar)', station));
            }
            stationSelect.value = station;
        };

        const loadStations = async () => {
            if (!stations || !stations.length) stations = await request('/api/v1/uavbos/weather-stations', undefined, 40);
            return stations;
        };

        const announceWeather = () => showMessage(weatherMessage, 'Die Wetterstation liefert gerade keine aktuellen Werte. Im Protokoll fehlt deshalb der Wettereintrag.');

        logWeather = async () => {
            // Also if it seems to be off here, another device may have switched it on
            const result = await request(`/api/v1/uavbos/${einsatzId}/weather`, {}, 40);
            if (result.entry) await loadLog();
            else if (result.available === false) announceWeather();
            if (!station) refresh();
        };

        const saveStation = async id => {
            try {
                await save('settings', { weather_station_id: id });
            } catch (error) {
                showMessage(weatherMessage, `Die Wetterstation wurde nicht ${id ? 'eingeschaltet' : 'ausgeschaltet'}. ${error.message}`);
                return;
            }
            station = id;
            choosing = false;
            if (!id) return;
            weatherAt = Date.now();
            weatherLine.textContent = 'Wetter wird geladen…';
            logWeather()
                .catch(error => showMessage(weatherMessage, `Das Wetter wurde nicht ins Protokoll eingetragen. ${error.message}`))
                .then(refresh);
        };

        // One change at a time, the controls keep the focus
        const changeWeather = async (progress, action) => {
            weatherBusy = true;
            showMessage(weatherMessage, '');
            showMessage(weatherProgress, progress);
            await action();
            weatherBusy = false;
            showMessage(weatherProgress, '');
            renderWeatherForm();
        };

        weatherOn.addEventListener('change', () => {
            if (weatherBusy) {
                weatherOn.checked = !weatherOn.checked;
                return;
            }
            if (!weatherOn.checked) {
                choosing = false;
                if (station) changeWeather('Wird gespeichert…', () => saveStation(''));
                else renderWeatherForm();
                return;
            }
            changeWeather('Wetterstationen werden geladen…', async () => {
                try {
                    await loadStations();
                } catch (error) {
                    showMessage(weatherMessage, error.code === 'WEATHER_FORBIDDEN'
                        ? 'Dem API-Key fehlt das Recht weather:read. Lass es in UAV-BOS freischalten und versuche es dann noch einmal.'
                        : `Die Wetterstationen konnten nicht geladen werden. ${error.message} Versuche es noch einmal.`);
                    return;
                }
                if (!stations.length) showMessage(weatherMessage, 'In UAV-BOS gibt es keine Wetterstation. Lege dort eine an und versuche es noch einmal.');
                else if (stations.length === 1) await saveStation(stations[0].id);
                else choosing = true;
            });
        });

        stationSelect.addEventListener('change', () => {
            if (weatherBusy || !stationSelect.value) {
                stationSelect.value = station;
                return;
            }
            changeWeather('Wird gespeichert…', () => saveStation(stationSelect.value));
        });

        // For the choice between several stations
        uavBos.addEventListener('toggle', () => {
            if (uavBos.open && station && !stations) loadStations().then(renderWeatherForm).catch(() => { /* switching off still works */ });
        });

        // Folded away nothing has to be loaded
        document.addEventListener('side-change', () => {
            renderLive();
            if (liveShown()) refresh();
        });

        // Another device may have changed the settings
        const returned = () => {
            // Both events come together
            if (!document.hidden && !requested && Math.abs(Date.now() - lastRequest) > 500) refresh();
        };
        document.addEventListener('visibilitychange', returned);
        window.addEventListener('focus', returned);

        pollHeights();
        setInterval(pollHeights, 60000);
        // The page itself is up to date
        due = liveShown() || station !== '';
        tick();
        setInterval(tick, 1000);
    }

    // ---- PDF and completion ----
    const pageMessage = document.getElementById('page-message');

    document.querySelector('[data-action="pdf"]').addEventListener('click', async event => {
        const button = event.currentTarget;
        const label = button.textContent;
        button.disabled = true;
        button.textContent = 'PDF wird erstellt…';
        showMessage(pageMessage, '');
        try {
            const response = await fetch(`/api/v1/einsatz/${einsatzId}/pdf`);
            if (!response.ok) {
                const data = await response.json().catch(() => ({}));
                throw new Error(response.status === 401 ? 'Du bist nicht mehr angemeldet. Lade die Seite neu und melde dich an.'
                    : (data.error && data.error.message) || `Der Server meldet einen Fehler (${response.status}).`);
            }
            const link = document.createElement('a');
            link.href = URL.createObjectURL(await response.blob());
            link.download = `einsatzbericht_${einsatzId}.pdf`;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 10000);
        } catch (error) {
            showMessage(pageMessage, 'Das PDF konnte nicht erstellt werden. ' +
                (error instanceof TypeError ? 'Keine Verbindung zum Server.' : error.message));
        }
        button.disabled = false;
        button.textContent = label;
    });

    // Also ends the mission in UAV-BOS. For a completed operation it repeats only that
    async function complete() {
        const result = await request(`/api/v1/einsatz/${einsatzId}/complete`, {}, 45);
        window.location.replace(`/public/index.php?page=dokumentation&einsatz_id=${einsatzId}${result.mission ? `&mission=${result.mission}` : ''}`);
    }

    const missionRetry = document.getElementById('mission-retry');
    if (missionRetry) {
        missionRetry.addEventListener('click', async () => {
            missionRetry.disabled = true;
            showMessage(pageMessage, '');
            try {
                await complete();
            } catch (error) {
                showMessage(pageMessage, `Die Mission wurde nicht beendet. ${error.message}`);
                missionRetry.disabled = false;
            }
        });
    }

    const completeButton = document.querySelector('[data-action="complete"]');
    if (completeButton) {
        completeButton.addEventListener('click', async () => {
            const flying = cards.filter(card => flightStart(card)).map(card => card.dataset.drohneName);
            const warnings = [];
            if (flying.length) warnings.push(`Noch in der Luft: ${flying.join(', ')}. Die Landung kann danach nicht mehr eingetragen werden.`);
            if (textEntry.value.trim()) warnings.push('Der Text im Eingabefeld ist noch nicht eingetragen.');
            if (document.body.dataset.uavbosMission) warnings.push('Die verknüpfte Mission in UAV-BOS wird auch beendet.');
            if (!confirm(['Einsatz wirklich abschließen?', ...warnings].join('\n\n'))) return;
            completeButton.disabled = true;
            showMessage(pageMessage, '');
            try {
                await complete();
            } catch (error) {
                showMessage(pageMessage, `Der Einsatz wurde nicht abgeschlossen. ${error.message}`);
                completeButton.disabled = false;
            }
        });
    }
})();
