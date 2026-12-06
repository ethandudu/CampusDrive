/**
 * Click-to-sort for tables marked with the "sortable" class.
 *
 * - Headers with a data-sort attribute ("text", "number" or "date") are clickable;
 *   clicking toggles ascending / descending order.
 * - A cell may carry data-sort-value to sort on something other than its text
 *   (e.g. a timestamp for a formatted date).
 * - Rows with data-sort-pinned stay at the top (e.g. the "back" row).
 * - Rows with data-sort-group are sorted by group first (e.g. folders before files).
 * - Rows without sortable cells (a single colspan cell such as "empty folder") are left alone.
 * - The current order is re-applied whenever the tbody content is replaced (AJAX rendering).
 */
(function () {
    const collator = new Intl.Collator(document.documentElement.lang || undefined, {
        numeric: true,
        sensitivity: 'base',
    });

    function cellValue(row, index, type) {
        const cell = row.cells[index];
        if (!cell) {
            return null;
        }
        const raw = cell.dataset.sortValue ?? cell.textContent.trim();
        if (raw === '') {
            return null;
        }
        if (type === 'number') {
            const number = parseFloat(raw);
            return Number.isNaN(number) ? null : number;
        }
        if (type === 'date') {
            const time = /^-?\d+$/.test(raw) ? Number(raw) : Date.parse(raw);
            return Number.isNaN(time) ? null : time;
        }
        return raw;
    }

    function compare(a, b, type) {
        // Empty values always go last, whatever the direction.
        if (a === null && b === null) return 0;
        if (a === null) return 1;
        if (b === null) return -1;
        return type === 'text' ? collator.compare(a, b) : a - b;
    }

    function initTable(table) {
        const tbody = table.tBodies[0];
        const headers = Array.from(table.querySelectorAll('thead th[data-sort]'));
        if (!tbody || !headers.length) {
            return;
        }

        let state = null; // { index, type, direction }
        // Re-apply the chosen order when rows are re-rendered (folder navigation, search...).
        const observer = new MutationObserver(() => applySort());

        function updateIndicators() {
            headers.forEach(th => {
                const active = state && th.cellIndex === state.index;
                th.setAttribute('aria-sort', active ? (state.direction === 1 ? 'ascending' : 'descending') : 'none');
                th.querySelector('.sort-indicator').textContent = active ? (state.direction === 1 ? '▲' : '▼') : '↕';
                th.querySelector('.sort-indicator').classList.toggle('opacity-25', !active);
            });
        }

        function applySort() {
            if (!state) {
                return;
            }
            const rows = Array.from(tbody.rows);
            const sortable = rows.filter(row => !row.hasAttribute('data-sort-pinned') && row.cells.length > 1);
            if (sortable.length < 2) {
                return;
            }
            const pinned = rows.filter(row => row.hasAttribute('data-sort-pinned'));
            const others = rows.filter(row => !pinned.includes(row) && !sortable.includes(row));

            sortable.sort((rowA, rowB) => {
                const groupDiff = Number(rowA.dataset.sortGroup ?? 0) - Number(rowB.dataset.sortGroup ?? 0);
                if (groupDiff !== 0) {
                    return groupDiff;
                }
                const a = cellValue(rowA, state.index, state.type);
                const b = cellValue(rowB, state.index, state.type);
                if (a === null || b === null) {
                    return compare(a, b, state.type);
                }
                return compare(a, b, state.type) * state.direction;
            });

            [...pinned, ...sortable, ...others].forEach(row => tbody.appendChild(row));
            // Drop the mutations caused by our own reordering so they don't re-trigger a sort.
            observer.takeRecords();
        }

        headers.forEach(th => {
            th.style.cursor = 'pointer';
            th.style.userSelect = 'none';
            th.tabIndex = 0;
            const indicator = document.createElement('span');
            indicator.className = 'sort-indicator ms-1 small';
            th.appendChild(indicator);

            const onActivate = () => {
                const index = th.cellIndex;
                state = state && state.index === index
                    ? {...state, direction: -state.direction}
                    : {index, type: th.dataset.sort || 'text', direction: 1};
                updateIndicators();
                applySort();
            };
            th.addEventListener('click', onActivate);
            th.addEventListener('keydown', event => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    onActivate();
                }
            });
        });
        updateIndicators();
        observer.observe(tbody, {childList: true});
    }

    function init() {
        document.querySelectorAll('table.sortable').forEach(initTable);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
