/* global Streams */
// Live streams on the log page: a stream is loaded only after somebody asks for it
(function () {
    'use strict';

    const box = document.getElementById('streams');
    if (!box) return;
    const einsatzId = document.body.dataset.einsatzId;
    const el = id => document.getElementById(id);
    const opened = new Set();
    let state = JSON.parse(box.dataset.state);
    let busy = false;

    async function request(action, body) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 15000);
        let response;
        let answer = {};
        try {
            response = await fetch(`/api/v1/streams/${einsatzId}${action ? `/${action}` : ''}`, body ? {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify(body),
                signal: controller.signal
            } : { signal: controller.signal, cache: 'no-store' });
            answer = await response.json().catch(() => ({}));
        } catch (error) {
            throw new Error('Keine Verbindung zum Server. Versuche es noch einmal.');
        } finally {
            clearTimeout(timer);
        }
        if (response.ok && answer.success) return answer.data;
        if (response.status === 401) throw new Error('Du bist nicht mehr angemeldet. Lade die Seite neu und melde dich an.');
        throw new Error((answer.error && answer.error.message) || `Der Server meldet einen Fehler (${response.status}).`);
    }

    function showMessage(text) {
        el('streams-message').textContent = text;
        el('streams-message').hidden = !text;
    }

    function button(text, label, action) {
        const node = document.createElement('button');
        node.type = 'button';
        node.className = 'btn btn-small';
        node.textContent = text;
        node.setAttribute('aria-label', label);
        node.addEventListener('click', action);
        return node;
    }

    function row(stream) {
        const item = document.createElement('li');
        const name = document.createElement('span');
        name.textContent = stream.name;
        const actions = document.createElement('div');
        actions.className = 'actions';
        const isOpen = opened.has(stream.id);
        actions.append(button(isOpen ? 'Schließen' : 'Ansehen', `Stream ${stream.name} ${isOpen ? 'schließen' : 'ansehen'}`, () => {
            if (!opened.delete(stream.id)) opened.add(stream.id);
            render();
            const again = [...el('streams-list').children].find(entry => entry.dataset.id === String(stream.id));
            if (again) again.querySelector('button').focus();
        }));
        if (!stream.fixed) {
            const remove = button('Entfernen', `Stream ${stream.name} aus diesem Einsatz entfernen`, () => {
                if (confirm(`Stream „${stream.name}“ aus diesem Einsatz entfernen?`)) change('remove', { id: stream.id });
            });
            remove.classList.add('btn-danger');
            actions.append(remove);
        }
        item.dataset.id = stream.id;
        item.append(name, actions);
        return item;
    }

    function render() {
        const { streams } = state;
        el('streams-count').textContent = streams.length ? String(streams.length) : 'keine';
        el('streams-list').replaceChildren(...streams.map(row));
        el('streams-shared').checked = state.shared;
        el('streams-share').hidden = !streams.length;
        // Closed means nothing is loaded in the background
        Streams.sync(el('streams-frames'), box.open && !document.body.classList.contains('side-closed') ? streams.filter(stream => opened.has(stream.id)) : []);
        document.getElementById('log-area').classList.toggle('with-streams', box.open);
    }

    async function change(action, body) {
        if (busy) return false;
        busy = true;
        showMessage('');
        try {
            state = await request(action, body);
            return true;
        } catch (error) {
            showMessage(error.message);
            return false;
        } finally {
            busy = false;
            render();
        }
    }

    // Changes of other devices
    async function refresh() {
        if (busy || document.hidden) return;
        try {
            const answer = await request('');
            if (busy || JSON.stringify(answer) === JSON.stringify(state)) return;
            state = answer;
            render();
        } catch (error) { /* next try in a minute */ }
    }

    el('stream-form').addEventListener('submit', async event => {
        event.preventDefault();
        const known = new Set(state.streams.map(stream => stream.id));
        if (!await change('add', { name: el('stream-name').value, url: el('stream-url').value })) return;
        event.target.reset();
        state.streams.filter(stream => !known.has(stream.id) && !stream.fixed).slice(-1).forEach(stream => opened.add(stream.id));
        render();
    });
    el('streams-shared').addEventListener('change', event => change('share', { shared: event.target.checked }));
    box.addEventListener('toggle', render);
    document.addEventListener('side-change', render);
    document.addEventListener('visibilitychange', refresh);
    setInterval(refresh, 60000);
    render();
})();
