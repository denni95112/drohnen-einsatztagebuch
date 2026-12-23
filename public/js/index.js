/* global copyLink */
// Start page: running operation time and links to the read-only view and the monitor

function updateClock() {
    const clock = document.querySelector('[data-since]');
    if (!clock) return;
    const seconds = Math.max(0, Math.floor((Date.now() - Number(clock.dataset.since)) / 1000));
    const two = value => String(value).padStart(2, '0');
    clock.textContent = `${Math.floor(seconds / 3600)}:${two(Math.floor(seconds / 60) % 60)}:${two(seconds % 60)}`;
}

// Missions running in UAV-BOS that have no operation yet, for example after an alarm
let missionsShown = '';
let missionsAt = 0;

async function loadMissions() {
    const box = document.getElementById('missions');
    if (!box || document.hidden || Date.now() - missionsAt < 5000) return;
    missionsAt = Date.now();
    let missions;
    try {
        const response = await fetch('/api/v1/uavbos/missions', { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
        missions = (await response.json()).data.filter(item => item.active && !item.linked);
        // Started on another device in the meantime: no second operation
        if (missions.length) {
            const current = await fetch('/api/v1/live/current', { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
            if ((await current.json()).data.einsatz_id !== null) missions = [];
        }
    } catch (error) {
        return; // Without UAV-BOS the page stays as it is
    }
    // Unchanged cards must not be announced again or lose the focus
    if (JSON.stringify(missions) === missionsShown) return;
    missionsShown = JSON.stringify(missions);
    box.hidden = missions.length === 0;
    box.replaceChildren(...missions.map(item => {
        const card = document.createElement('section');
        card.className = 'card pad current running';
        const text = document.createElement('div');
        const add = (tag, content, className = '') => {
            if (!content) return;
            const line = document.createElement(tag);
            line.className = className;
            line.textContent = content;
            text.append(line);
        };
        add('p', 'Mission läuft in UAV-BOS', 'current-label');
        add('h2', item.label);
        add('p', [
            item.number && `Nr. ${item.number}`,
            item.address || item.location_comment,
            /\d/.test(item.started_at) && `seit ${item.started_at}`
        ].filter(Boolean).join(' · '));
        const link = document.createElement('a');
        link.className = 'btn btn-primary';
        link.href = `/public/index.php?page=neuer_einsatz&mission=${encodeURIComponent(item.id)}`;
        link.textContent = 'Einsatz aus Mission starten';
        card.append(text, link);
        return card;
    }));
}

document.addEventListener('DOMContentLoaded', () => {
    loadMissions();
    setInterval(loadMissions, 60000);
    document.addEventListener('visibilitychange', loadMissions);
    updateClock();
    setInterval(updateClock, 1000);
    [['copy-read-link', 'read-link', 'copy-status'], ['copy-monitor-link', 'monitor-link', 'copy-monitor-status']].forEach(([buttonId, inputId, statusId]) => {
        const button = document.getElementById(buttonId);
        if (button) button.addEventListener('click', () => copyLink(document.getElementById(inputId), document.getElementById(statusId)));
    });
});
