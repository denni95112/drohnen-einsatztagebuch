/*
 * Page of a running operation: when does a drone have to turn round? The hints come from "Drohnen Flugzeit Kalkulation".
 * window.TurnHints.render(element, hints) is also used by the situation monitor.
 */
window.TurnHints = (function () {
    'use strict';

    const CLASSES = { alarm: 'turn-alarm', warning: 'turn-warning', grey: 'note' };

    // Unchanged hints must not be announced again
    function render(element, hints) {
        const content = JSON.stringify(hints);
        if (element.dataset.shown === content) return;
        element.dataset.shown = content;
        element.replaceChildren(...hints.map(hint => {
            const line = document.createElement('p');
            line.className = `turn-hint ${CLASSES[hint.level] || 'note'}`;
            line.append(Object.assign(document.createElement('strong'), { textContent: `${hint.name}: ${hint.title}` }));
            if (hint.text) line.append(Object.assign(document.createElement('span'), { textContent: hint.text }));
            return line;
        }));
        if (hints.length) element.append(Object.assign(document.createElement('p'), { className: 'hint', textContent: 'Flugzeit-Kalkulation in Erprobung. Es gelten die Warnungen von DJI und die Entscheidung des Piloten.' }));
        element.hidden = !hints.length;
    }

    const box = document.getElementById('turn-hints');
    const id = Number(document.body.dataset.einsatzId);
    if (box && id) {
        const INTERVAL = 5000;
        const LOST = 30000;
        let answered = Date.now();
        let last = [];
        const load = async () => {
            const abort = new AbortController();
            const timer = setTimeout(() => abort.abort(), 10000);
            try {
                const response = await fetch(`/api/v1/flugzeit/hints?einsatz_id=${id}`, { signal: abort.signal, cache: 'no-store' });
                const answer = await response.json();
                if (!answer.success) throw new Error();
                answered = Date.now();
                last = answer.data.hints;
                render(box, last);
            } catch (error) {
                // A hint that was shown stays, the drone may still be out there
                if (last.length && Date.now() - answered > LOST) render(box, [...last, { name: 'Flugzeit-Kalkulation', level: 'grey', title: 'Keine Verbindung', text: 'Die Hinweise sind nicht mehr aktuell' }]);
            }
            clearTimeout(timer);
            setTimeout(load, INTERVAL);
        };
        load();
    }

    return { render };
})();
