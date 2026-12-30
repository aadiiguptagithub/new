// Lists of rows inside a form: add, remove, move up. Also shows the part of a form that belongs to a chosen option.
let nextRow = Date.now();

const listOf = repeat => repeat.querySelector('[data-repeat-list]');

function refresh(repeat) {
    const rows = Array.from(listOf(repeat).children);
    const add = repeat.querySelector('[data-repeat-add]');
    if (add) add.disabled = rows.length >= Number(repeat.dataset.repeatMax || 20);
    rows.forEach((row, index) => {
        const up = row.querySelector('[data-repeat-up]');
        if (up) up.disabled = index === 0;
    });
}

export function initializeRepeatRows(root = document) {
    root.querySelectorAll('[data-repeat]').forEach(refresh);
}

document.addEventListener('click', event => {
    const button = event.target.closest('[data-repeat-add], [data-repeat-remove], [data-repeat-up]');
    const repeat = button?.closest('[data-repeat]');
    if (!repeat) return;

    if (button.matches('[data-repeat-add]')) {
        // Posted names keep the order of the page, so any unused number will do.
        const holder = document.createElement('template');
        holder.innerHTML = repeat.querySelector('[data-repeat-template]').innerHTML.replaceAll('__ROW__', String(nextRow++));
        const row = holder.content.querySelector('[data-repeat-row]');
        listOf(repeat).append(row);
        row.querySelector('input, textarea, select')?.focus();
    } else {
        const row = button.closest('[data-repeat-row]');
        if (button.matches('[data-repeat-remove]')) row.remove();
        else row.previousElementSibling?.before(row);
    }
    refresh(repeat);
});

document.addEventListener('change', event => {
    const source = event.target.closest('[data-toggle-source]');
    if (!source) return;
    source.form?.querySelectorAll(`[data-toggle-${source.dataset.toggleSource}]`).forEach(part => {
        part.hidden = part.getAttribute(`data-toggle-${source.dataset.toggleSource}`) !== source.value;
    });
});
