let templateOrderBound = false;

export function initializeBoqTemplateOrder() {
    if (templateOrderBound) return;
    templateOrderBound = true;
    document.addEventListener('change', event => {
        if (!event.target.matches('[data-template-type]')) return;
        const name = event.target.form?.querySelector('[data-template-name]');
        if (name && (!name.value.trim() || /^New (Project|Room|Work) Template$/i.test(name.value.trim()))) {
            const label = event.target.value === 'room' ? 'Room Template' : (event.target.value === 'work' ? 'Work Template' : 'Project Template');
            name.value = `New ${label}`;
        }
    });
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-scope-move]');
        const row = button?.closest('li');
        const list = row?.closest('[data-scope-order]');
        if (!list) return;
        if (button.dataset.scopeMove === 'up' && row.previousElementSibling) {
            row.previousElementSibling.before(row);
        } else if (button.dataset.scopeMove === 'down' && row.nextElementSibling) {
            row.nextElementSibling.after(row);
        }
        button.focus();
    });
}
