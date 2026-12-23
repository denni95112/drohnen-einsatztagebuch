/*
 * Log page on wide screens: live situation, streams and edit sections stand in an own column
 * at the right. It can be folded away to a bar with icons, each device remembers that.
 * On other screens they stay in the page. Sends "side-change" when the column opens or closes.
 */
(function () {
    'use strict';

    const KEY = 'operation-side-closed';
    const GAP = 26;
    const el = id => document.getElementById(id);
    const wide = window.matchMedia('(min-width: 1500px)');
    const column = el('side-column');
    const side = document.querySelector('.side');
    const main = document.querySelector('main');
    const toggle = el('side-toggle');
    const sections = [el('uavbos'), el('edit-operation')].filter(Boolean);
    const buttons = [...document.querySelectorAll('#side-bar [data-section]')];
    let closed = false;
    try { closed = localStorage.getItem(KEY) === '1'; } catch (error) { /* only for now */ }

    // Moving keeps what was typed
    const inLog = document.createComment('side');
    const below = document.createComment('edit sections');
    side.before(inLog);
    sections[0].before(below);

    function apply() {
        if (wide.matches) {
            if (side.parentNode !== column) column.append(side);
            side.append(...sections);
        } else if (side.parentNode === column) {
            inLog.after(side);
            below.after(...sections);
        }
        const isClosed = closed && wide.matches;
        const changed = document.body.classList.contains('side-closed') !== isClosed;
        document.body.classList.toggle('side-closed', isClosed);
        toggle.setAttribute('aria-expanded', String(!isClosed));
        toggle.querySelector('span').textContent = isClosed ? 'Ausklappen' : 'Einklappen';
        stick();
        mark();
        if (changed) document.dispatchEvent(new Event('side-change'));
    }

    // A side that is higher than the window stops at its end, otherwise its end could never be reached
    function stick() {
        const map = el('live-map');
        // Not while a section is open: the map would jump with every click
        if (map && map.offsetHeight && !side.querySelector('details[open]:not(#live)')) {
            const others = side.offsetHeight - map.offsetHeight;
            side.style.setProperty('--map-height', `${Math.max(220, Math.min(900, window.innerHeight - others - 2 * GAP))}px`);
        }
        main.style.setProperty('--main-top', `${Math.min(0, window.innerHeight - main.offsetHeight)}px`);
        side.style.setProperty('--side-top', `${Math.min(GAP, window.innerHeight - side.offsetHeight - GAP)}px`);
    }

    function setClosed(value) {
        closed = value;
        try { localStorage.setItem(KEY, value ? '1' : '0'); } catch (error) { /* only for now */ }
        apply();
    }

    function mark() {
        buttons.forEach(button => {
            const section = el(button.dataset.section);
            button.hidden = section.hidden;
            button.classList.toggle('open', !document.body.classList.contains('side-closed') && (section.open === undefined || section.open));
        });
    }

    toggle.addEventListener('click', () => setClosed(!closed));
    buttons.forEach(button => button.addEventListener('click', () => {
        const section = el(button.dataset.section);
        const wasClosed = closed;
        if (wasClosed) setClosed(false);
        // A second click closes the section again
        if (section.open !== undefined) section.open = wasClosed || !section.open;
        if (section.open === false) return;
        requestAnimationFrame(() => {
            stick();
            const box = section.getBoundingClientRect();
            if (box.top < 0 || box.bottom > window.innerHeight) section.scrollIntoView({ block: box.height > window.innerHeight - 40 ? 'start' : 'nearest', behavior: 'smooth' });
            const target = section.querySelector('summary') || section.querySelector('button');
            target.focus({ preventScroll: true });
        });
    }));

    side.querySelectorAll('details').forEach(section => section.addEventListener('toggle', mark));
    sections.forEach(section => section.addEventListener('toggle', mark));
    if (el('live')) new MutationObserver(mark).observe(el('live'), { attributes: true, attributeFilter: ['hidden'] });
    const sizes = new ResizeObserver(stick);
    sizes.observe(side);
    sizes.observe(main);
    window.addEventListener('resize', stick);
    wide.addEventListener('change', apply);
    apply();
})();
