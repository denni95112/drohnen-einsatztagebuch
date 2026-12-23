// Copies the text of a read-only input and says whether that worked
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
