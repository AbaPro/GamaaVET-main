(function () {
    'use strict';

    // DataTables handles its own headers. These controls are for plain tables.
    document.querySelectorAll('th[data-date-sort]').forEach(function (header) {
        const body = header.closest('table').tBodies[0];
        const column = header.cellIndex;
        if (!body || !Array.from(body.rows).some(row => row.cells[column]?.hasAttribute('data-order'))) {
            return;
        }

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'date-sort-control';
        button.append(...header.childNodes);
        const indicator = document.createElement('span');
        indicator.className = 'date-sort-indicator';
        indicator.setAttribute('aria-hidden', 'true');
        button.append(indicator);
        header.append(button);

        button.addEventListener('click', function () {
            const ascending = header.getAttribute('aria-sort') !== 'ascending';
            const rows = [];
            for (const row of body.rows) {
                const value = row.cells[column]?.dataset.order;
                if (value !== undefined) {
                    rows.push({ row, value: value === '' ? Number.MIN_SAFE_INTEGER : Number(value) });
                }
            }

            rows.sort((a, b) => ascending ? a.value - b.value : b.value - a.value);
            for (const { row } of rows) {
                body.appendChild(row);
            }
            for (const otherHeader of header.closest('thead').querySelectorAll('th[aria-sort]')) {
                otherHeader.removeAttribute('aria-sort');
            }
            header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
        });
    });
})();
