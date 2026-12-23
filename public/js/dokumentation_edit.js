/* global Address */
// Log page: correct type and place, and the place of the two edit sections on wide screens
(function () {
    'use strict';

    const el = id => document.getElementById(id);
    const form = el('operation-form');
    if (!form) return;

    // ---- On wide screens beside the log, otherwise below it. Moving keeps what was typed ----
    const wide = window.matchMedia('(min-width: 1500px)');
    const sections = [el('uavbos'), el('edit-operation')].filter(Boolean);
    const side = document.querySelector('.side');
    const below = document.createComment('edit sections');
    sections[0].before(below);
    const place = () => {
        if (wide.matches) side.append(...sections);
        else below.after(...sections);
    };
    place();
    wide.addEventListener('change', place);

    // ---- Saving loads the page again: keep an entry that is not finished ----
    const entry = el('textEntry');
    const draftKey = `entry-draft-${document.body.dataset.einsatzId}`;
    try {
        const draft = sessionStorage.getItem(draftKey);
        sessionStorage.removeItem(draftKey);
        if (draft && !entry.value) {
            entry.value = draft;
            entry.dispatchEvent(new Event('input'));
        }
    } catch (error) { /* no storage */ }
    const keepDraft = () => {
        try { if (entry.value.trim()) sessionStorage.setItem(draftKey, entry.value); } catch (error) { /* no storage */ }
    };
    el('edit-operation').addEventListener('submit', event => { if (event.target !== form) keepDraft(); });

    // ---- Type and place ----
    const address = el('adresse');
    const show = (id, text) => {
        el(id).textContent = text;
        el(id).hidden = !text;
    };

    const fromPosition = el('address-from-position');
    if (fromPosition) {
        fromPosition.addEventListener('click', async () => {
            fromPosition.disabled = true;
            show('operation-message', '');
            show('operation-status', 'Adresse wird ermittelt…');
            try {
                address.value = await Address.reverse(form.dataset.latitude, form.dataset.longitude);
                el('move-position').checked = false; // the point is already right
                show('operation-status', 'Prüfe die Adresse und speichere sie dann.');
            } catch (error) {
                show('operation-status', '');
                show('operation-message', 'Die Adresse war nicht abrufbar. Trag sie von Hand ein.');
            }
            fromPosition.disabled = false;
        });
    }

    let sending = false;
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (sending) return;
        sending = true;
        show('operation-message', '');
        form.elements.gps_lat.value = form.elements.gps_lng.value = '';
        try {
            if (el('move-position').checked) {
                show('operation-status', 'Adresse wird auf der Karte gesucht…');
                const hit = await Address.search(address.value).catch(() => {
                    throw new Error('Die Kartensuche antwortet nicht. Versuche es noch einmal oder speichere ohne den Punkt auf der Karte.');
                });
                if (!hit) throw new Error('Zu dieser Adresse gibt es keinen Punkt auf der Karte. Prüfe die Schreibweise oder speichere ohne den Punkt auf der Karte.');
                if (!confirm(`Gefunden: ${hit.name}\n\nPunkt auf der Karte dorthin setzen?`)) {
                    show('operation-status', '');
                    sending = false;
                    return;
                }
                form.elements.gps_lat.value = hit.latitude.toFixed(6);
                form.elements.gps_lng.value = hit.longitude.toFixed(6);
            }
            keepDraft();
            form.submit(); // without another submit event
        } catch (error) {
            show('operation-status', '');
            show('operation-message', error.message);
            sending = false;
        }
    });
    window.addEventListener('pageshow', () => { sending = false; });
})();
