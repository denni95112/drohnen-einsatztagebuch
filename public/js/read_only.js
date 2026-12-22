// Read-only view: shows the log and refreshes it every 10 seconds

const REFRESH_MS = 10000;
let entries = null;
let order = 'desc';
let lastUpdate = null;
let isLoading = false;

function pad(value) {
    return String(value).padStart(2, '0');
}

function formatTime(date) {
    return `${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

function renderEntries() {
    const table = document.getElementById('eintraegeTabelle');
    const empty = document.getElementById('log-empty');
    table.hidden = entries.length === 0;
    empty.hidden = entries.length > 0;
    empty.textContent = 'Noch keine Einträge. Neue Einträge erscheinen hier von selbst.';
    
    // Times are local "Y-m-d H:i:s". The date is only needed when the log covers several days.
    const severalDays = new Set(entries.map(e => e.zeitpunkt.slice(0, 10))).size > 1;
    const sorted = entries.slice().sort((a, b) => (order === 'asc' ? 1 : -1) * (a.zeilennummer - b.zeilennummer));
    table.tBodies[0].replaceChildren(...sorted.map(entry => {
        const row = document.createElement('tr');
        const time = row.insertCell();
        time.className = 'when num';
        time.textContent = entry.zeitpunkt.slice(11, 16);
        const detail = document.createElement('span');
        const [, month, day] = entry.zeitpunkt.slice(0, 10).split('-');
        detail.textContent = (severalDays ? `${day}.${month}., ` : '') + `Nr. ${entry.zeilennummer}`;
        time.append(detail);
        row.insertCell().textContent = entry.text;
        return row;
    }));
}

function updateClock() {
    const clock = document.getElementById('operation-clock');
    if (!clock) return;
    const seconds = Math.max(0, Math.floor((Date.now() - Number(clock.dataset.since)) / 1000));
    clock.textContent = `${Math.floor(seconds / 3600)}:${pad(Math.floor(seconds / 60) % 60)}:${pad(seconds % 60)}`;
}

// The app writes this entry when the operation is completed
function checkCompleted() {
    const clock = document.getElementById('operation-clock');
    if (!clock || !entries.some(e => e.text === 'Ende der Dokumentation')) return;
    clock.remove();
    const state = document.getElementById('operation-state');
    state.classList.remove('state-air');
    state.textContent = 'Abgeschlossen';
}

function showProblem(message) {
    const box = document.getElementById('connection-error');
    const text = lastUpdate ? `${message} Du siehst den Stand von ${formatTime(lastUpdate)} Uhr.` : message;
    // Unchanged text must not be announced again on every attempt
    if (box.hidden || box.textContent !== text) box.textContent = text;
    box.hidden = false;
    if (!entries) document.getElementById('log-empty').textContent = 'Das Protokoll konnte noch nicht geladen werden.';
}

async function updateTable() {
    if (isLoading) return;
    isLoading = true;
    // Without a limit, a request can hang for minutes on a weak mobile connection
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 9000);
    try {
        const { einsatzId, readToken } = document.body.dataset;
        const response = await fetch(`/api/v1/einsatz/${einsatzId}/dokumentation?token=${encodeURIComponent(readToken)}`, { signal: controller.signal, cache: 'no-store' });
        if (response.status === 401 || response.status === 403) {
            showProblem('Dieser Link gilt nicht mehr. Bitte lass dir den aktuellen QR-Code zeigen.');
            return;
        }
        let data = null;
        try { data = await response.json(); } catch (error) { if (controller.signal.aborted) throw error; }
        if (!data || !data.success || !Array.isArray(data.data)) {
            showProblem('Der Server meldet einen Fehler. Die Seite versucht es alle 10 Sekunden erneut.');
            return;
        }
        const changed = JSON.stringify(data.data) !== JSON.stringify(entries);
        entries = data.data;
        lastUpdate = new Date();
        document.getElementById('connection-error').hidden = true;
        document.getElementById('last-update').textContent = `Zuletzt aktualisiert um ${formatTime(lastUpdate)} Uhr`;
        if (changed) renderEntries();
        checkCompleted();
    } catch (error) {
        showProblem('Keine Verbindung zum Server. Die Seite versucht es alle 10 Sekunden erneut.');
    } finally {
        clearTimeout(timeout);
        isLoading = false;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('log-order').addEventListener('click', event => {
        const button = event.target.closest('[data-order]');
        if (!button) return;
        order = button.dataset.order;
        document.querySelectorAll('#log-order button').forEach(b => b.setAttribute('aria-pressed', String(b === button)));
        if (entries) renderEntries();
    });
    updateClock();
    updateTable();
    setInterval(updateClock, 1000);
    setInterval(updateTable, REFRESH_MS);
    // Phones pause timers while the screen is off
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) updateTable();
    });
});
