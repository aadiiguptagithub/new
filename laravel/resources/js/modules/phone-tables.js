// On a phone a table row is a small card (resources/css/phone-tables.css). The row of headings is gone there, so every
// value carries the name of its column. Rows that arrive later (a filter, a new page, a drawer) are named as they come.
// A long card stays short: its title and two values are shown, the rest opens with "Details". Nothing has to be opened where
// everything fits: a row of nothing but figures shows them side by side, a dashboard list says the rest in one small line.

const PHONE = window.matchMedia('(width <= 760px)');
const NAMELESS = /^(actions?|)$/i;
const STATUS = /\b(status|stage|state|result|outcome|disposition)\b/i;
const FIGURE = /^(?:[-–—]|[₹+-]?[\d.,]+\s?(?:%|K|L|Cr)?(?:\s?\/\s?\d+)?)$/i;
const FIELD = 'input:not([type="hidden"], [type="checkbox"]), select, textarea';

const wordsOf = head => (head.querySelector('.sr-only') ?? head).textContent.trim().replace(/\s+/g, ' ');

function nameCells(table) {
    const heads = table.tHead?.rows[table.tHead.rows.length - 1];
    if (!heads || table.classList.contains('table-compact')) return;
    const names = [...heads.cells].flatMap(head => Array(head.colSpan).fill(wordsOf(head)));
    // The first column is the title of the card, unless it only holds the box to tick.
    const title = heads.cells[0].querySelector('input') || names[0] === '' ? 1 : 0;

    for (const body of [...table.tBodies, ...(table.tFoot ? [table.tFoot] : [])]) {
        for (const row of body.rows) {
            let column = 0;
            for (const cell of row.cells) {
                const name = names[column] ?? '';
                const words = cell.textContent.trim();
                cell.toggleAttribute('data-tick', title === 1 && column === 0 && cell.colSpan === 1 && cell.querySelector('input[type="checkbox"]') !== null);
                if (column > title && cell.colSpan === 1) {
                    if (!NAMELESS.test(name)) cell.dataset.label = name;
                    cell.toggleAttribute('data-blank', words === '' && !cell.firstElementChild);
                    cell.toggleAttribute('data-wide', !cell.querySelector('input, select') && (words.length > 90 || /\S{23}/.test(words)));
                }
                column += cell.colSpan;
            }
            if (body !== table.tFoot) foldRow(row, table);
        }
    }
}

/** Shows the title and two values; what is left goes under "Details" when it is worth hiding. */
function foldRow(row, table) {
    if (row.querySelector(':scope > .row-more')) return;
    const cells = [...row.cells].filter(cell => !cell.hidden && !cell.hasAttribute('data-tick'));
    const title = cells.shift();
    if (!title || title.colSpan > 1 || cells.some(cell => cell.colSpan > 1)) return;

    // The lead cell says enough by itself, but a task is nothing without its time. A row full of fields is a form: nothing of it is hidden.
    const rich = table.matches('.ld-pro-table:not(.work-table)') && title.classList.contains('ld-lead-cell');
    if (!rich && (table.classList.contains('boq-item-table') || row.querySelectorAll(FIELD).length > 2)) return;

    const values = cells.filter(cell => cell.dataset.label && !cell.hasAttribute('data-blank'));
    const status = values.find(cell => STATUS.test(cell.dataset.label) && !FIGURE.test(cell.textContent.trim())) ?? values.find(cell => cell.querySelector('.badge'));
    const figures = cells.length > 1 && cells.length < 7 && cells.every(cell => values.includes(cell) && FIGURE.test(cell.textContent.trim()));
    row.toggleAttribute('data-figures', figures);
    if (figures) {
        cells.forEach(cell => cell.toggleAttribute('data-long', cell.textContent.trim().length > 9));
        return;
    }
    if (table.matches('.wd-table:not(.wd-visits)')) {
        row.setAttribute('data-brief', '');
        status?.setAttribute('data-state', '');
        // An empty value says nothing here, and a button needs no name of a column.
        values.filter(cell => cell !== status && cell.textContent.trim() === '—').forEach(cell => cell.setAttribute('data-blank', ''));
        cells.filter(cell => cell !== status && cell.querySelector(':scope > .button:only-child')).forEach(cell => delete cell.dataset.label);
        return;
    }
    const first = values.find(cell => cell !== status);
    const shown = rich ? [] : [first, status ?? values.find(cell => cell !== first)];
    // Buttons that are only icons stay in sight, beside "Details".
    const buttons = [...cells.at(-1).querySelectorAll('a, button, summary')];
    const tools = !cells.at(-1).dataset.label && buttons.length && buttons.every(button => button.matches('.button-icon')) ? cells.at(-1) : null;
    const more = cells.filter(cell => cell !== tools && !shown.includes(cell));
    if (more.filter(cell => !cell.hasAttribute('data-blank')).length < 2) return;

    shown.forEach(cell => cell?.setAttribute('data-shown', ''));
    tools?.setAttribute('data-tools', '');

    more.forEach(cell => cell.setAttribute('data-more', ''));
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'row-more';
    button.setAttribute('aria-expanded', String(row.hasAttribute('data-open')));
    button.textContent = 'Details';
    title.after(button);
}

function toggleRow({ target }) {
    const button = target instanceof Element ? target.closest('.row-more') : null;
    if (!button) return;
    const open = button.closest('tr').toggleAttribute('data-open');
    button.setAttribute('aria-expanded', String(open));
}

function nameIn(node) {
    if (!(node instanceof Element)) return;
    const own = node.closest('table');
    if (own) nameCells(own);
    else node.querySelectorAll('table').forEach(nameCells);
}

function openCardRow(event) {
    if (!PHONE.matches || event.defaultPrevented || event.button !== 0) return;
    const target = event.target;
    if (!(target instanceof Element)) return;
    if (target.closest('a, button, input, select, textarea, summary, label, .ld-hover-actions, .ld-check-col')) return;
    const row = target.closest('tr[data-card-href]');
    if (!row) return;
    const href = row.dataset.cardHref;
    if (href) {
        window.location.href = href;
    }
}

export function initializePhoneTables() {
    const arrivals = new MutationObserver(changes => {
        new Set(changes.filter(change => change.addedNodes.length).map(change => change.target)).forEach(nameIn);
    });
    const follow = () => {
        arrivals.disconnect();
        if (!PHONE.matches) {
            // A wide window counts the columns of a row, and this button would be one of them.
            document.querySelectorAll('.row-more').forEach(button => button.remove());
            return;
        }
        nameIn(document.body);
        arrivals.observe(document.body, { childList: true, subtree: true });
    };

    document.addEventListener('click', toggleRow);
    document.addEventListener('click', openCardRow);
    PHONE.addEventListener('change', follow);
    follow();

    // An iPhone zooms into the page when somebody taps a field with small letters; pinching stays possible there.
    if (/iPhone|iPad|iPod/.test(navigator.userAgent)) {
        document.querySelector('meta[name="viewport"]')?.setAttribute('content', 'width=device-width, initial-scale=1, maximum-scale=1');
    }
}
