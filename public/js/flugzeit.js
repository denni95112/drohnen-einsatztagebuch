/*
 * Page of a running operation: when does a drone have to turn round? The hints come from "Drohnen Flugzeit Kalkulation".
 * window.TurnHints.render(element, hints) is also used by the situation monitor.
 */
window.TurnHints = (function () {
    'use strict';

    const CLASSES = { alarm: 'turn-alarm', warning: 'turn-warning', grey: 'turn-grey' };
    const NOTE = 'Flugzeit-Kalkulation in Erprobung. Es gelten die Warnungen von DJI und die Entscheidung des Piloten.';

    // Unchanged hints must not be announced again
    function render(element, hints) {
        const content = JSON.stringify(hints);
        if (element.dataset.shown === content) return;
        element.dataset.shown = content;
        element.replaceChildren(...hints.map(hint => {
            const line = document.createElement('p');
            line.className = `turn-hint ${CLASSES[hint.level] || CLASSES.grey}`;
            line.append(Object.assign(document.createElement('strong'), { textContent: `${hint.name}: ${hint.title}` }));
            if (hint.text) line.append(Object.assign(document.createElement('span'), { textContent: hint.text }));
            return line;
        }));
        if (hints.length) element.append(Object.assign(document.createElement('p'), { className: 'hint', textContent: NOTE }));
        element.hidden = !hints.length;
    }

    const box = document.getElementById('turn-hints');
    const id = Number(document.body.dataset.einsatzId);
    if (box && id) {
        const INTERVAL = 5000;
        const LOST = 30000;
        const pageTitle = document.title;
        let answered = Date.now();
        let last = [];

        const show = extra => {
            render(box, extra ? [...last, extra] : last);
            // All that can be seen while another window is in front
            const alarm = last.find(hint => hint.level === 'alarm');
            document.title = alarm ? `${alarm.title} – ${alarm.name}` : pageTitle;
        };
        const load = async () => {
            const abort = new AbortController();
            const timer = setTimeout(() => abort.abort(), 10000);
            let status = 0;
            try {
                const response = await fetch(`/api/v1/flugzeit/hints?einsatz_id=${id}`, { signal: abort.signal, cache: 'no-store' });
                status = response.status;
                const answer = await response.json();
                if (!answer.success) throw new Error();
                answered = Date.now();
                last = answer.data.hints;
                show();
            } catch (error) {
                // A hint that was shown stays, the drone may still be out there. And silence must not look like all is well
                if (Math.abs(Date.now() - answered) > LOST) {
                    show({ name: 'Flugzeit-Kalkulation', level: 'grey', title: status === 401 ? 'Du bist nicht mehr angemeldet' : 'Keine Verbindung',
                        text: status === 401 ? 'Lade die Seite neu. Hinweise zur Umkehr kommen hier nicht an.' : 'Hinweise zur Umkehr kommen hier nicht an.' });
                }
            }
            clearTimeout(timer);
            setTimeout(load, INTERVAL);
        };
        load();
    }

    return { render };
})();
