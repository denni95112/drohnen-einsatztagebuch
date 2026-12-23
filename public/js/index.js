// Start page: running operation time and links to the read-only view and the monitor

function updateClock() {
    const clock = document.querySelector('[data-since]');
    if (!clock) return;
    const seconds = Math.max(0, Math.floor((Date.now() - Number(clock.dataset.since)) / 1000));
    const two = value => String(value).padStart(2, '0');
    clock.textContent = `${Math.floor(seconds / 3600)}:${two(Math.floor(seconds / 60) % 60)}:${two(seconds % 60)}`;
}

async function copyLink(input, status) {
    let copied = false;
    try {
        await navigator.clipboard.writeText(input.value);
        copied = true;
    } catch (error) {
        // Browsers only offer the clipboard on HTTPS, but many units use plain HTTP in their network
        input.focus();
        input.select();
        input.setSelectionRange(0, input.value.length);
        try { copied = document.execCommand('copy'); } catch (e) { /* the text stays selected */ }
    }
    status.textContent = copied ? 'Link kopiert.' : 'Automatisch kopieren geht hier nicht. Der Link ist markiert, du kannst ihn jetzt selbst kopieren.';
    status.hidden = false;
}

document.addEventListener('DOMContentLoaded', () => {
    updateClock();
    setInterval(updateClock, 1000);
    [['copy-read-link', 'read-link', 'copy-status'], ['copy-monitor-link', 'monitor-link', 'copy-monitor-status']].forEach(([buttonId, inputId, statusId]) => {
        const button = document.getElementById(buttonId);
        if (button) button.addEventListener('click', () => copyLink(document.getElementById(inputId), document.getElementById(statusId)));
    });
});
