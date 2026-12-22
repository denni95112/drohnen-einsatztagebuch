function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

document.addEventListener('DOMContentLoaded', function() {
    const dropdown = document.getElementById('database_path_dropdown');
    const customInput = document.getElementById('database_path_custom');
    const customField = document.getElementById('database_path_custom_field');

    function toggleCustomInput() {
        const custom = dropdown.value === 'custom';
        customField.style.display = custom ? '' : 'none';
        customInput.required = custom;
        if (!custom) customInput.value = '';
    }

    dropdown.addEventListener('change', toggleCustomInput);
    toggleCustomInput();

    const libDownloadForm = document.getElementById('libDownloadForm');
    if (!libDownloadForm) return;

    const btn = document.getElementById('downloadLibsBtn');
    const status = document.getElementById('downloadStatus');
    const note = (text, state) => '<p class="note' + (state ? ' note-' + state : '') + '">' + escapeHtml(text) + '</p>';

    libDownloadForm.addEventListener('submit', function(e) {
        e.preventDefault();
        status.style.display = '';
        if (!libDownloadForm.querySelector('input[type="checkbox"]:checked')) {
            status.innerHTML = note('Wähle mindestens eine Bibliothek.', 'stop');
            return;
        }

        btn.disabled = true;
        status.innerHTML = note('Die Bibliotheken werden heruntergeladen. Das kann einige Minuten dauern.');

        const formData = new FormData(libDownloadForm);
        formData.append('ajax', '1');
        formData.append('download_libs', '1');

        fetch('/public/index.php?page=setup', {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(response => {
            const contentType = response.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                return response.text().then(text => {
                    throw new Error('Unerwartete Antwort vom Server: ' + text.substring(0, 500));
                });
            }
            return response.json();
        })
        .then(data => {
            const results = Object.entries(data.results || {});
            let html = data.error ? note(data.error, 'stop') : '';

            results.forEach(([lib, result]) => {
                if (result.success) {
                    html += note(lib + ' ist installiert.', 'ok');
                    return;
                }
                html += note(lib + ': ' + (result.error || 'Der Download hat nicht geklappt.'), 'stop');
                if (result.manual_instructions) {
                    html += '<h3>' + escapeHtml(result.manual_instructions.title) + '</h3>' +
                        '<pre class="steps">' + escapeHtml(result.manual_instructions.steps.join('\n')) + '</pre>';
                }
            });
            if (data.debug_output) {
                html += '<p class="hint">Ausgabe des Servers: ' + escapeHtml(data.debug_output.substring(0, 200)) + '</p>';
            }

            const allSuccess = !data.error && results.length > 0 && results.every(([, result]) => result.success);
            if (data.remaining && Object.keys(data.remaining).length > 0) {
                html += note('Es fehlt noch: ' + Object.keys(data.remaining).join(', ') + '. Versuche es noch einmal.', 'air');
            } else if (allSuccess) {
                html += note('Fertig. Die Seite wird neu geladen.', 'ok');
                setTimeout(() => window.location.reload(), 2000);
            }
            status.innerHTML = html;
        })
        .catch(error => {
            status.innerHTML = note('Der Download hat nicht geklappt: ' + error.message, 'stop');
        })
        .finally(() => { btn.disabled = false; });
    });
});
