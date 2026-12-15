import Alpine from '@alpinejs/csp';

// Keep the original row, controls and sort links in place at every width.
// Tables with grouped headers or spanning data cells retain native horizontal scrolling.
function prepareTable(table) {
    if (table.tHead?.rows.length !== 1) return;

    const headers = Array.from(table.tHead.rows[0].cells);
    const rows = Array.from(table.tBodies).flatMap(body => Array.from(body.rows));
    const records = rows.filter(row => row.cells.length > 1);
    if (headers.some(cell => cell.colSpan !== 1) || records.some(row => row.cells.length !== headers.length)) return;

    const labels = headers.map(header => header.textContent.trim().replace(/\s+/g, ' '));
    const actions = labels.findIndex(label => /^actions?$/i.test(label));
    if (actions >= 0) headers[actions].classList.add('admin-row-actions');

    for (const row of records) {
        for (const cell of row.cells) {
            const column = cell.cellIndex;
            if (column === actions) cell.classList.add('admin-row-actions');
            else cell.dataset.columnLabel = labels[column];
        }
    }
    table.classList.add('admin-records');
}

Alpine.data('adminTables', () => ({
    init() {
        this.$root.querySelectorAll('.admin-data-table-wrap > table').forEach(prepareTable);
    },
}));
