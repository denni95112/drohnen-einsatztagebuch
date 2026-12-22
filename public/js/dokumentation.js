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

    // The server forgets the token after a while without requests, the login lasts longer
    async function renewCsrfToken() {
        const html = await (await fetch(window.location.href)).text();
        const meta = new DOMParser().parseFromString(html, 'text/html').querySelector('meta[name="csrf-token"]');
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
            } catch (error) {
                showMessage(message, error.message);
            }
            textEntry.readOnly = false;
            button.removeAttribute('aria-disabled');
            fitHeight();
            textEntry.focus();
        });
    }

    // ---- UAV-BOS: mission and flight heights ----
    const uavBos = document.getElementById('uavbos');
    if (uavBos) {
        const select = document.getElementById('uavbos-mission');
        const saveButton = document.getElementById('uavbos-save');
        const state = document.getElementById('uavbos-state');
        const message = document.getElementById('uavbos-message');
        const mission = () => document.body.dataset.uavbosMission;
        let polling = false;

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

        // Loaded on demand, so that a slow service does not delay the page
        let loaded = false;
        uavBos.addEventListener('toggle', async () => {
            if (!uavBos.open || loaded) return;
            loaded = true;
            try {
                const missions = await request('/api/v1/uavbos/missions', undefined, 40);
                select.replaceChildren(new Option('Keine Mission', ''), ...missions.map(item =>
                    new Option(`${item.label} (${item.started_at}${item.active ? ', läuft' : ''})`, item.id)));
                if (mission() && !missions.some(item => item.id === mission())) {
                    select.add(new Option('Ausgewählte Mission (nicht mehr verfügbar)', mission()));
                }
                select.value = mission();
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
                const result = await request(`/api/v1/uavbos/${einsatzId}/mission`, { mission_id: select.value }, 40);
                document.body.dataset.uavbosMission = result.mission_id || '';
                state.textContent = result.mission_id ? 'ausgewählt' : 'keine ausgewählt';
                showMessage(message, '');
                if (!result.mission_id) showHeights({});
                pollHeights();
            } catch (error) {
                showMessage(message, `Die Mission wurde nicht gespeichert. ${error.message}`);
            }
            saveButton.disabled = false;
        });

        pollHeights();
        setInterval(pollHeights, 60000);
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

    const completeButton = document.querySelector('[data-action="complete"]');
    if (completeButton) {
        completeButton.addEventListener('click', async () => {
            const flying = cards.filter(card => flightStart(card)).map(card => card.dataset.drohneName);
            const warnings = [];
            if (flying.length) warnings.push(`Noch in der Luft: ${flying.join(', ')}. Die Landung kann danach nicht mehr eingetragen werden.`);
            if (textEntry.value.trim()) warnings.push('Der Text im Eingabefeld ist noch nicht eingetragen.');
            if (!confirm(['Einsatz wirklich abschließen?', ...warnings].join('\n\n'))) return;
            completeButton.disabled = true;
            showMessage(pageMessage, '');
            try {
                await request(`/api/v1/einsatz/${einsatzId}/complete`, {});
                window.location.reload();
            } catch (error) {
                showMessage(pageMessage, `Der Einsatz wurde nicht abgeschlossen. ${error.message}`);
                completeButton.disabled = false;
            }
        });
    }
})();
