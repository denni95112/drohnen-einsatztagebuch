// List of operations: search and sort

document.addEventListener('DOMContentLoaded', () => {
    const table = document.getElementById('einsatzTabelle');
    if (!table) return;
    const tbody = table.tBodies[0];
    const rows = Array.from(tbody.rows);
    const search = document.getElementById('operation-search');
    const select = document.getElementById('operation-sort');
    const count = document.getElementById('operation-count');

    function sortBy(column, direction) {
        const factor = direction === 'asc' ? 1 : -1;
        rows.sort((a, b) => {
            const x = a.dataset[column];
            const y = b.dataset[column];
            // A running operation has no end yet: always last
            if (!x !== !y) return x ? -1 : 1;
            return factor * x.localeCompare(y, 'de', { numeric: true });
        });
        tbody.append(...rows);
        select.value = `${column} ${direction}`;
        table.querySelectorAll('[data-sort]').forEach(button => {
            const sorted = direction === 'asc' ? 'ascending' : 'descending';
            button.parentElement.setAttribute('aria-sort', button.dataset.sort === column ? sorted : 'none');
        });
    }

    function filter() {
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        let visible = 0;
        rows.forEach(row => {
            const text = `${row.dataset.nummer} ${row.querySelector('.what').textContent} ${row.cells[2].textContent}`.toLowerCase();
            row.hidden = !words.every(word => text.includes(word));
            if (!row.hidden) visible++;
        });
        document.getElementById('no-match').hidden = visible > 0;
        const total = rows.length === 1 ? '1 Einsatz' : `${rows.length} Einsätze`;
        count.textContent = words.length ? `${visible} von ${rows.length === 1 ? '1 Einsatz' : rows.length + ' Einsätzen'}` : total;
    }

    table.tHead.addEventListener('click', event => {
        const button = event.target.closest('[data-sort]');
        if (!button) return;
        const column = button.dataset.sort;
        const current = button.parentElement.getAttribute('aria-sort');
        const isDate = column === 'start' || column === 'ende';
        const direction = current === 'none' ? (isDate ? 'desc' : 'asc') : (current === 'ascending' ? 'desc' : 'asc');
        sortBy(column, direction);
    });
    select.addEventListener('change', () => sortBy(...select.value.split(' ')));
    search.addEventListener('input', filter);
    // The browser may restore both fields after going back
    sortBy(...select.value.split(' '));
    filter();
});
