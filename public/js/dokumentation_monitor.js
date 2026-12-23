/* global copyLink */
// Log page: what the situation monitor shows, and its link
(function () {
    'use strict';

    const box = document.getElementById('monitor');
    if (!box) return;
    const einsatzId = document.body.dataset.einsatzId;
    const el = id => document.getElementById(id);
    let state = JSON.parse(box.dataset.state);
    let running = 0;

    async function request(path, body) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 15000);
        let response;
        let answer = {};
        try {
            response = await fetch(`/api/v1/${path}`, body ? {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify(body),
                signal: controller.signal
            } : { signal: controller.signal, cache: 'no-store' });
            answer = await response.json().catch(() => ({}));
        } catch (error) {
            throw new Error('Keine Verbindung zum Server. Es wurde nichts geändert.');
        } finally {
            clearTimeout(timer);
        }
        if (response.ok && answer.success) return answer.data;
        if (response.status === 401) throw new Error('Du bist nicht mehr angemeldet. Lade die Seite neu und melde dich an.');
        throw new Error((answer.error && answer.error.message) || `Der Server meldet einen Fehler (${response.status}).`);
    }

    function showMessage(text) {
        el('monitor-message').textContent = text;
        el('monitor-message').hidden = !text;
    }

    function render() {
        const focused = document.activeElement && document.activeElement.dataset.item;
        el('monitor-items').replaceChildren(...state.items.map(item => {
            const label = document.createElement('label');
            label.className = 'check';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.checked = item.on;
            input.dataset.item = item.key;
            input.addEventListener('change', () => change(`monitor/${einsatzId}/save`, { key: item.key, on: input.checked }));
            const name = document.createElement('span');
            name.textContent = item.key.startsWith('stream-') ? `Stream: ${item.name}` : item.name;
            label.append(input, name);
            return label;
        }));
        const again = focused && [...el('monitor-items').querySelectorAll('input')].find(input => input.dataset.item === focused);
        if (again) again.focus();
        const share = el('streams-shared');
        if (!share) return;
        share.checked = state.shared;
        el('streams-share').hidden = !state.items.some(item => item.key.startsWith('stream-'));
    }

    // Several quick clicks: only the last answer counts
    async function change(path, body) {
        const number = ++running;
        showMessage('');
        try {
            await request(path, body);
        } catch (error) {
            showMessage(error.message);
        }
        if (number === running) refresh();
    }

    async function refresh() {
        const number = running;
        try {
            const answer = await request(`monitor/${einsatzId}`);
            if (number !== running) return;
            state = answer;
            render();
        } catch (error) { /* the next opening tries again */ }
    }

    // The code is only loaded if somebody wants to see it
    box.addEventListener('toggle', () => {
        if (!box.open) return;
        const qr = el('monitor-qr');
        if (qr && !qr.src) qr.src = qr.dataset.src;
        refresh();
    });
    document.addEventListener('streams-change', refresh);
    if (el('streams-shared')) {
        el('streams-shared').addEventListener('change', event => change(`streams/${einsatzId}/share`, { shared: event.target.checked }));
        el('copy-monitor-link').addEventListener('click', () => copyLink(el('monitor-link'), el('copy-monitor-status')));
    }
    render();
})();
