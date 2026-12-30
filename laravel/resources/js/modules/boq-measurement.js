export function initializeBoqMeasurement() {
    const form = document.querySelector('[data-measurement-form]');
    if (!form || form.dataset.measurementBound === '1') return;
    form.dataset.measurementBound = '1';
    const rows = form.querySelector('[data-measurement-rows]');
    const add = form.querySelector('[data-measurement-add]');
    const template = form.querySelector('[data-measurement-row-template]');
    function updateRows() {
        [...rows.children].forEach((row, index) => {
            row.querySelectorAll('[data-measurement-field]').forEach(input => {
                input.name = `rows[${index}][${input.dataset.measurementField}]`;
                input.setAttribute('aria-label', `Row ${index + 1} ${input.dataset.measurementField}`);
            });
            row.querySelector('[data-measurement-remove]').disabled = rows.children.length === 1;
        });
        add.disabled = rows.children.length >= 100;
    }
    add.addEventListener('click', () => {
        if (rows.children.length >= 100) return;
        rows.append(template.content.cloneNode(true));
        updateRows();
        rows.lastElementChild.querySelector('input').focus();
    });
    rows.addEventListener('click', event => {
        const remove = event.target.closest('[data-measurement-remove]');
        if (!remove || rows.children.length <= 1) return;
        remove.closest('tr').remove();
        updateRows();
        add.focus();
    });
    updateRows();
}
