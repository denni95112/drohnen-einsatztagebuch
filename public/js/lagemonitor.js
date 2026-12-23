/* global LiveMap, Streams */
/*
 * Situation monitor. Runs for days on a TV: every request ends, every state recovers
 * by itself, and data that is no longer refreshed is shown as old.
 */
(function () {
    'use strict';

    const REFRESH_MS = 10000;
    // The server itself waits for several answers of UAV-BOS
    const TIMEOUT_MS = 35000;
    const STALE_MS = 25000;
    const TELEMETRY_MAX_AGE = 120;
    const WEATHER_MAX_AGE = 1800;
    const VERSION_CHECK_MS = 3600000;
    const TILE_RETRY_MS = 60000;
    const MANY_DRONES = 3;
    const DEFAULT_STREAMS = 4; // more at once would be too small and too much data
    const SOURCES_KEY = 'monitor-sources';

    const byId = id => document.getElementById(id);
    const { einsatzId: fixedId, token, version, timezone } = document.body.dataset;
    const wide = window.matchMedia('(min-width: 1000px) and (min-height: 560px)');

    let data = null;        // last answer
    let view = 'loading';   // loading, live, wait or problem
    let lastSuccess = null;
    let failure = '';
    let map = null;
    let shownId = null;
    let timer = null;
    let isLoading = false;
    let clockOffset = 0;
    let lastVersionCheck = Date.now();
    let lastTileRetry = 0;
    let wakeLock = null;
    const failedTiles = new Set();

    const pad = value => String(value).padStart(2, '0');
    // Time zone of the server like the log entries, small computers often stay on UTC
    const timeFormat = seconds => {
        const options = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', ...(seconds ? { second: '2-digit' } : {}) };
        try {
            return new Intl.DateTimeFormat('de-DE', { ...options, timeZone: timezone });
        } catch (error) {
            return new Intl.DateTimeFormat('de-DE', options); // unknown to this browser
        }
    };
    const timeFormats = { long: timeFormat(true), short: timeFormat(false) };
    const formatTime = (ms, seconds = true) => timeFormats[seconds ? 'long' : 'short'].format(new Date(ms + clockOffset));
    const formatDuration = seconds => `${Math.floor(seconds / 3600)}:${pad(Math.floor(seconds / 60) % 60)}:${pad(seconds % 60)}`;

    // Unchanged text must not be announced again
    function setText(node, text) {
        if (node.textContent !== text) node.textContent = text;
        node.hidden = text === '';
    }

    /* ---- Loading ---- */

    function problem(kind, message) {
        return Object.assign(new Error(message), { kind });
    }

    async function get(url, signal) {
        const response = await fetch(url, { signal, cache: 'no-store' });
        // Small computers behind a TV often have a wrong clock
        const serverTime = Date.parse(response.headers.get('Date') || '');
        if (serverTime) clockOffset = Math.abs(serverTime - Date.now()) > 5000 ? serverTime - Date.now() : 0;
        let body = null;
        try { body = await response.json(); } catch (error) { if (signal.aborted) throw error; }
        if (body && body.success && body.data) return body.data;
        // Only trust answers of the app: during an update the web server may answer 403 or 404
        const code = body && body.error ? body.error.code : '';
        if (code === 'UNAUTHORIZED') throw problem('access', '');
        if (code === 'NOT_FOUND') throw problem('gone', '');
        throw problem('server', 'Der Server meldet einen Fehler.');
    }

    async function load(signal) {
        const id = fixedId || (await get('/api/v1/live/current', signal)).einsatz_id;
        return id ? get(`/api/v1/live/${id}${token ? `?token=${encodeURIComponent(token)}` : ''}`, signal) : null;
    }

    async function refresh() {
        if (isLoading || document.hidden) return;
        isLoading = true;
        clearTimeout(timer);
        const started = Date.now();
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), TIMEOUT_MS);
        try {
            const answer = await load(controller.signal);
            succeeded(answer);
        } catch (error) {
            if (error.kind === 'access') {
                failure = '';
                showProblem(token ? 'Dieser Link gilt nicht mehr' : 'Deine Anmeldung ist abgelaufen',
                    token ? 'Bitte lass dir den aktuellen QR-Code zeigen.' : 'Melde dich wieder an, dann öffne den Lagemonitor neu.', !token);
            } else if (error.kind === 'gone') {
                failure = '';
                // Without a fixed operation the next request finds out what is running now
                if (fixedId) showProblem('Diesen Einsatz gibt es nicht mehr', 'Er wurde im Einsatztagebuch gelöscht.');
                else showWait();
            } else {
                failure = error.kind === 'server' ? error.message : 'Keine Verbindung zum Server.';
            }
        } finally {
            clearTimeout(timeout);
            isLoading = false;
            timer = setTimeout(refresh, Math.max(1000, REFRESH_MS - Math.max(0, Date.now() - started)));
            showFailure();
        }
    }

    function succeeded(answer) {
        failure = '';
        lastSuccess = Date.now();
        if (answer) showLive(answer);
        else showWait();
        retryTiles();
    }

    // Leaflet does not load failed tiles again, after a network failure the map would stay grey
    function retryTiles() {
        if (!failedTiles.size || Date.now() - lastTileRetry < TILE_RETRY_MS) return;
        lastTileRetry = Date.now();
        const tiles = [...failedTiles].filter(tile => tile.isConnected);
        failedTiles.clear();
        tiles.forEach(tile => { tile.src = tile.getAttribute('src'); });
    }

    // Only while nobody needs the monitor: a reload ends the full screen
    const isUnused = () => view === 'wait' || view === 'problem' || (view === 'live' && !data.operation.running);

    async function checkVersion() {
        if (!isUnused() || Date.now() - lastVersionCheck < VERSION_CHECK_MS || failure) return;
        lastVersionCheck = Date.now();
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), TIMEOUT_MS);
        try {
            const response = await fetch(location.href, { cache: 'no-store', signal: controller.signal });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const current = page.body.dataset.version;
            if (current && current !== version && isUnused()) location.reload();
        } catch (error) { /* next try in an hour */ } finally {
            clearTimeout(timeout);
        }
    }

    /* ---- Views ---- */

    function setView(name) {
        view = name;
        const live = name === 'live';
        byId('monitor-live').hidden = !live;
        byId('monitor-idle').hidden = live;
        byId('monitor-times').hidden = !live;
        document.querySelector('.monitor-clock').hidden = name !== 'wait';
        if (live) return;
        data = null;
        shownId = null;
        if (map) map.destroy();
        map = null;
        failedTiles.clear();
        byId('monitor-map').replaceChildren();
        Streams.sync(byId('monitor-streams'), []);
        byId('monitor-state').hidden = true;
        byId('monitor-title').textContent = 'Lagemonitor';
        byId('monitor-subtitle').textContent = unitName;
    }

    function showIdle(title, text) {
        setText(byId('idle-title'), title);
        setText(byId('idle-text'), text);
        byId('idle-login').hidden = true;
    }

    function showWait() {
        setView('wait');
        showIdle('Kein laufender Einsatz', 'Sobald ein Einsatz startet, erscheint er hier von selbst.');
    }

    function showProblem(title, text, login = false) {
        setView('problem');
        showIdle(title, text);
        byId('idle-login').hidden = !login;
    }

    function showLive(answer) {
        const { operation } = answer;
        const isNew = shownId !== operation.id;
        const logChanged = isNew || !data || JSON.stringify(data.entries) !== JSON.stringify(answer.entries);
        if (view !== 'live') setView('live');
        data = answer;
        shownId = operation.id;

        const type = operation.type || 'Einsatz';
        setText(byId('monitor-title'), type.charAt(0).toUpperCase() + type.slice(1));
        setText(byId('monitor-subtitle'), [operation.number && `Einsatz ${operation.number}`, operation.address].filter(Boolean).join(', '));
        const state = byId('monitor-state');
        state.classList.toggle('state-air', operation.running);
        byId('monitor-times').classList.toggle('ended', !operation.running);
        setText(state, operation.running ? 'Einsatz läuft' : 'Abgeschlossen');

        if (isNew) {
            // A new map without the trails and the section of the previous operation
            if (map) map.destroy();
            const box = document.createElement('div');
            byId('monitor-map').replaceChildren(box);
            failedTiles.clear();
            map = LiveMap.create(box);
        }
        renderSources();
        renderSituation();
        if (logChanged) renderEntries();
        byId('monitor-updated').textContent = `Stand ${formatTime(lastSuccess)} Uhr`;
        tick();
        trim();
    }

    /* ---- Content ---- */

    // While no new data arrives, the received data keeps getting older
    function agedData() {
        const seconds = Math.max(0, Math.round((Date.now() - lastSuccess) / 1000));
        const older = age => (age === null ? null : age + seconds);
        const weather = data.weather && { ...data.weather, age_seconds: older(data.weather.age_seconds) };
        if (weather) weather.stale = weather.stale || weather.age_seconds > WEATHER_MAX_AGE;
        return {
            ...data,
            weather,
            drones: data.drones.map(drone => {
                const age = older(drone.age_seconds);
                return { ...drone, age_seconds: age, fresh: drone.fresh && age <= TELEMETRY_MAX_AGE };
            })
        };
    }

    function dronesHint(situation) {
        const { operation, drones } = situation;
        if (!operation.running) return 'Der Einsatz ist abgeschlossen. Live-Daten gibt es nur während des Einsatzes.';
        if (!situation.uavbos) return 'Live-Positionen gibt es nur mit UAV-BOS. Die Einträge laufen ohne weiter.';
        if (!situation.mission_linked) return `Es ist noch keine UAV-BOS-Mission ausgewählt.${token ? '' : ' Das geht auf der Seite des Einsatzes.'}`;
        if (situation.error) return 'UAV-BOS antwortet gerade nicht, deshalb fehlen die Drohnen. Die Seite versucht es weiter.';
        if (situation.loading) return 'Die Drohnen werden geladen…';
        if (!drones.length) return 'In der UAV-BOS-Mission ist noch keine Drohne.';
        const lost = drones.filter(drone => drone.fresh && (drone.latitude === null || drone.longitude === null));
        return lost.length ? `Nicht auf der Karte, weil die Position fehlt: ${lost.map(drone => drone.name).join(', ')}` : '';
    }

    function renderSituation() {
        const situation = agedData();
        const { operation } = situation;
        const stale = isStale();
        // The drones that matter come first if there is not enough space for all
        const low = drone => (drone.fresh && drone.battery_percent !== null ? drone.battery_percent : 100);
        const many = situation.drones.length > MANY_DRONES;
        situation.drones.sort((a, b) => b.fresh - a.fresh || (many ? low(a) - low(b) : 0));

        const cards = byId('monitor-cards');
        LiveMap.renderDrones(cards, situation);
        cards.classList.toggle('many', many);
        if (stale) {
            cards.querySelectorAll('.state-ok').forEach(state => {
                state.classList.remove('state-ok');
                state.textContent = `Stand ${formatTime(lastSuccess)}`;
            });
        }
        setText(byId('drones-hint'), dronesHint(situation));

        byId('monitor-weather').hidden = !(operation.running && situation.uavbos && situation.weather_station_id);
        byId('weather-text').textContent = LiveMap.weatherText(situation.weather)
            || (situation.weather_loading ? 'Wird geladen…' : 'Die Wetterstation liefert gerade keine Werte.');

        map.update(situation);
        byId('map-hint').hidden = operation.latitude !== null && operation.longitude !== null
            || situation.drones.some(drone => drone.latitude !== null && drone.longitude !== null);
    }

    /* ---- Map and streams: each can be switched off on this device ---- */

    const chosen = (() => {
        try { return JSON.parse(localStorage.getItem(SOURCES_KEY)) || {}; } catch (error) { return {}; }
    })();

    function choose(key, on) {
        chosen[key] = on;
        // Only what exists now, otherwise the list would grow with every operation
        const known = ['map', ...data.streams.map(stream => String(stream.id))];
        Object.keys(chosen).forEach(name => { if (!known.includes(name)) delete chosen[name]; });
        try { localStorage.setItem(SOURCES_KEY, JSON.stringify(chosen)); } catch (error) { /* only for now */ }
        renderSources();
        trim();
    }

    function renderSources() {
        const { streams } = data;
        const isOn = (key, standard) => (key in chosen ? chosen[key] : standard);
        const shown = streams.filter((stream, index) => isOn(String(stream.id), index < DEFAULT_STREAMS));
        const showsMap = isOn('map', true) || !shown.length;
        const box = byId('monitor-sources');
        const sources = streams.length ? [['map', 'Karte', showsMap], ...streams.map(stream => [String(stream.id), stream.name, shown.includes(stream)])] : [];
        const signature = JSON.stringify(sources);
        if (box.dataset.signature !== signature) {
            const focused = document.activeElement && document.activeElement.dataset.source;
            box.dataset.signature = signature;
            box.replaceChildren(...sources.map(([key, name, on]) => {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'chip';
                chip.dataset.source = key;
                chip.textContent = name;
                chip.setAttribute('aria-pressed', String(on));
                chip.addEventListener('click', () => choose(key, !on));
                return chip;
            }));
            box.hidden = !sources.length;
            const again = focused && [...box.children].find(chip => chip.dataset.source === focused);
            if (again) again.focus();
        }
        byId('monitor-map-card').hidden = !showsMap;
        byId('monitor-streams').hidden = !shown.length;
        Streams.sync(byId('monitor-streams'), shown);
    }

    function renderEntries() {
        // Times are local "Y-m-d H:i:s". The date is only needed when the entries cover several days.
        const severalDays = new Set(data.entries.map(entry => entry.time.slice(0, 10))).size > 1;
        byId('monitor-entries').replaceChildren(...data.entries.map(entry => {
            const item = document.createElement('li');
            const time = document.createElement('time');
            const [, month, day] = entry.time.slice(0, 10).split('-');
            time.className = 'num';
            time.textContent = (severalDays ? `${day}.${month}. ` : '') + entry.time.slice(11, 16);
            const text = document.createElement('span');
            text.textContent = entry.text;
            item.append(time, text);
            return item;
        }));
        byId('log-empty').hidden = data.entries.length > 0;
    }

    // The large layout does not scroll: whatever does not fit completely is left out
    function trim() {
        if (view !== 'live') return;
        const fit = (box, items, onHidden) => {
            items.forEach(item => { item.hidden = false; });
            onHidden(0);
            if (!wide.matches) return;
            for (let count = items.length - 1; count > 0 && box.scrollHeight > box.clientHeight + 1; count--) {
                items[count].hidden = true;
                onHidden(items.length - count);
            }
        };
        const more = byId('drones-more');
        fit(document.querySelector('.monitor-drones'), [...byId('monitor-cards').children], count => {
            setText(more, count ? `${count} weitere ${count === 1 ? 'Drohne' : 'Drohnen'} ohne Platz auf dem Bildschirm` : '');
        });
        fit(document.querySelector('.monitor-log'), [...byId('monitor-entries').children], () => {});
    }

    /* ---- Clock and age of the data ---- */

    function isStale() {
        return lastSuccess !== null && (failure !== '' || Date.now() - lastSuccess > STALE_MS);
    }

    function showFailure() {
        const stale = view !== 'problem' && (isStale() || (view === 'loading' && failure !== ''));
        document.body.classList.toggle('is-stale', stale);
        let text = '';
        if (stale) {
            text = failure || 'Es kommen gerade keine neuen Daten an.';
            if (view === 'live') text += ` Du siehst den Stand von ${formatTime(lastSuccess)} Uhr.`;
            if (view === 'wait') text += ' Ein neuer Einsatz erscheint erst, wenn die Verbindung wieder steht.';
            text += ' Die Seite versucht es weiter.';
        }
        const box = byId('monitor-alert');
        const changed = box.textContent !== text;
        setText(box, text);
        if (view === 'live' && (stale || changed)) {
            renderSituation();
            trim();
        }
    }

    function tick() {
        const time = formatTime(Date.now(), false);
        document.querySelectorAll('[data-clock]').forEach(clock => {
            if (clock.textContent !== time) clock.textContent = time;
        });
        if (view !== 'live') return;
        const since = data.operation.running ? Math.max(0, Math.round((Date.now() - lastSuccess) / 1000)) : 0;
        byId('monitor-duration').textContent = formatDuration(data.operation.elapsed_seconds + since);
    }

    /* ---- Screen ---- */

    async function keepAwake() {
        // Only offered on HTTPS. Without it the device decides when the screen turns off.
        if (!('wakeLock' in navigator) || document.hidden || wakeLock) return;
        try {
            wakeLock = await navigator.wakeLock.request('screen');
            wakeLock.addEventListener('release', () => { wakeLock = null; });
        } catch (error) { /* e.g. low battery, next try when the page becomes visible */ }
    }

    function setupFullscreen() {
        const button = byId('monitor-fullscreen');
        if (!document.fullscreenEnabled) return; // e.g. iPhone
        button.hidden = false;
        button.addEventListener('click', () => {
            const change = document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen();
            change.catch(() => { /* the page stays as it is */ });
        });
        document.addEventListener('fullscreenchange', () => {
            button.querySelector('span').textContent = document.fullscreenElement ? 'Vollbild beenden' : 'Vollbild';
        });
    }

    const unitName = byId('monitor-subtitle').textContent;
    setupFullscreen();
    keepAwake();
    tick();
    refresh();
    setInterval(tick, 1000);
    setInterval(() => {
        if (isStale() || !byId('monitor-alert').hidden) showFailure();
        checkVersion();
    }, 5000);

    byId('monitor-map').addEventListener('error', event => {
        if (event.target.classList.contains('leaflet-tile')) failedTiles.add(event.target);
    }, true);
    new ResizeObserver(() => { if (map) map.resize(); }).observe(byId('monitor-map'));
    window.addEventListener('resize', trim);
    if (document.fonts) document.fonts.ready.then(trim);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) return;
        keepAwake();
        refresh();
    });
})();
