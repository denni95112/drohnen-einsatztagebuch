/* global copyLink */
// Start page: running operation time and links to the read-only view and the monitor

function updateClock() {
    const clock = document.querySelector('[data-since]');
    if (!clock) return;
    const seconds = Math.max(0, Math.floor((Date.now() - Number(clock.dataset.since)) / 1000));
    const two = value => String(value).padStart(2, '0');
    clock.textContent = `${Math.floor(seconds / 3600)}:${two(Math.floor(seconds / 60) % 60)}:${two(seconds % 60)}`;
}

document.addEventListener('DOMContentLoaded', () => {
    updateClock();
    setInterval(updateClock, 1000);
    [['copy-read-link', 'read-link', 'copy-status'], ['copy-monitor-link', 'monitor-link', 'copy-monitor-status']].forEach(([buttonId, inputId, statusId]) => {
        const button = document.getElementById(buttonId);
        if (button) button.addEventListener('click', () => copyLink(document.getElementById(inputId), document.getElementById(statusId)));
    });
});
