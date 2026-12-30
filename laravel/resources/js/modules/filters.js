export function initializeFilters() {
    document.querySelectorAll('[data-filter-form]').forEach((form) => {
        if (form.dataset.filterBound === '1') return;
        form.dataset.filterBound = '1';
        const update = () => {
            form.querySelectorAll('[data-filter-parent]').forEach((group) => {
                const parent = form.elements.namedItem(group.dataset.filterParent)?.value ?? '';
                group.querySelectorAll('[data-parent-values]').forEach((option) => {
                    const available = option.dataset.parentValues.split(',').includes(parent);
                    option.hidden = !available;
                    const input = option.querySelector('input');
                    input.disabled = !available;
                    if (!available && input.checked) group.querySelector('input[value=""]').checked = true;
                });
            });
        };
        form.addEventListener('change', update);
        form.addEventListener('click', (event) => {
            if (!event.target.closest('[data-filter-clear]')) return;
            if (form.closest('#lead-filters, .lf-drawer')) {
                form.querySelectorAll('select, input[type="date"], input[type="search"]').forEach(input => { input.value = ''; });
            }
            form.querySelectorAll('input[type="radio"]').forEach(input => { input.checked = input.value === ''; });
            update();
        });
        form.closest('dialog').addEventListener('close', () => { form.reset(); update(); });
        if (form.dataset.filterOptionsUrl) initializeRemoteOptions(form);
        if (form.closest('#lead-filters, .lf-drawer')) {
            const counts = () => {
                for (const section of form.querySelectorAll('.lead-filter-block')) {
                    const count = [...section.querySelectorAll('select, input:not([type="radio"]), input:checked')]
                        .filter(field => field.value.trim() !== '').length;
                    const badge = section.querySelector('.lf-count');
                    badge.hidden = !count;
                    badge.textContent = String(count);
                }
            };
            form.addEventListener('input', counts);
            form.addEventListener('change', counts);
            form.addEventListener('lead:filters-applied', counts);
            form.addEventListener('click', event => {
                if (event.target.closest('[data-filter-clear]')) counts();
            });
            form.closest('dialog').addEventListener('close', counts);
            counts();
        }
        update();
    });
    initializeCompanyPickers();
}

function initializeCompanyPickers() {
    document.querySelectorAll('[data-company-picker-input]').forEach((input) => {
        if (input.dataset.pickerBound === '1') return;
        input.dataset.pickerBound = '1';
        const select = document.getElementById(input.dataset.pickerTarget ?? '');
        if (!select || !input.dataset.pickerUrl) return;
        const placeholder = select.options[0]?.value === '' ? select.options[0].cloneNode(true) : null;
        let timer;
        let controller;

        input.addEventListener('input', () => {
            clearTimeout(timer);
            const term = input.value.trim();
            timer = setTimeout(async () => {
                controller?.abort();
                controller = new AbortController();
                const url = new URL(input.dataset.pickerUrl, location.origin);
                if (term) url.searchParams.set('q', term);
                try {
                    const response = await fetch(url, {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        cache: 'no-store',
                        signal: controller.signal,
                    });
                    if (!response.ok) return;
                    const payload = await response.json();
                    const current = select.value;
                    const nextOptions = [];
                    if (placeholder) nextOptions.push(placeholder.cloneNode(true));
                    (payload.options ?? []).forEach((item) => {
                        const opt = document.createElement('option');
                        opt.value = item.value;
                        opt.textContent = item.label;
                        opt.selected = item.value === current;
                        nextOptions.push(opt);
                    });
                    if (!nextOptions.some(opt => opt.value !== '') && term) {
                        const empty = document.createElement('option');
                        empty.value = '';
                        empty.disabled = true;
                        empty.textContent = 'No matching companies found';
                        nextOptions.push(empty);
                    }
                    select.replaceChildren(...nextOptions);
                    if ((payload.options ?? []).length === 1 && term.length >= 2) {
                        select.value = payload.options[0].value;
                    }
                } catch {
                    // Ignore aborted or offline lookup; initial options remain usable.
                }
            }, 200);
        });
    });
}

function initializeRemoteOptions(form) {
    const groups = [...form.querySelectorAll('[data-filter-remote]')];
    const snapshot = () => groups.map(group => ({ hidden: group.hidden, options: group.querySelector('.chip-options').cloneNode(true) }));
    let initial = snapshot();
    form.addEventListener('lead:filters-applied', () => { initial = snapshot(); });
    const status = form.querySelector('[data-filter-options-status]');
    const dialog = form.closest('dialog');
    let pending;

    const refresh = async (changed) => {
        pending?.abort();
        const source = form.elements.namedItem('source')?.value;
        const url = new URL(form.dataset.filterOptionsUrl, location.origin);
        if (source) url.searchParams.set('source', source);
        groups.forEach((group, index) => {
            const name = group.dataset.filterRemote;
            if (index > changed) {
                group.hidden = true;
                group.querySelector('.chip-options').replaceChildren();
            } else {
                const value = form.elements.namedItem(name)?.value;
                if (value) url.searchParams.set(name, value);
            }
        });
        status.textContent = '';
        if (!source) return;
        pending = new AbortController();
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: pending.signal });
            if (!response.ok) throw new Error('Unavailable');
            const options = await response.json();
            groups.slice(changed + 1).forEach((group) => {
                const values = options[group.dataset.filterRemote] ?? [];
                group.hidden = values.length === 0;
                if (!group.hidden) renderChips(group, values, dialog.id);
            });
        } catch (error) {
            if (error.name !== 'AbortError') status.textContent = 'Attribution filters could not load. Try selecting the source again.';
        }
    };
    form.addEventListener('change', (event) => {
        if (event.target.name === 'source') refresh(-1);
        const group = event.target.closest('[data-filter-remote]');
        if (group) refresh(groups.indexOf(group));
    });
    form.addEventListener('click', (event) => {
        if (event.target.closest('[data-filter-clear]')) refresh(-1);
    });
    dialog.addEventListener('close', () => {
        pending?.abort();
        status.textContent = '';
        groups.forEach((group, index) => {
            group.hidden = initial[index].hidden;
            group.querySelector('.chip-options').replaceWith(initial[index].options.cloneNode(true));
        });
    });
}

function renderChips(group, values, dialogId) {
    const name = group.dataset.filterRemote;
    const legend = group.querySelector('legend').textContent;
    const options = group.querySelector('.chip-options');
    ['', ...values].forEach((value, index) => {
        const option = document.createElement('div');
        option.className = 'chip-option';
        const input = document.createElement('input');
        input.type = 'radio';
        input.className = 'chip-input';
        input.id = `${dialogId}-${name}-${index}`;
        input.name = name;
        input.value = value;
        input.checked = value === '';
        const label = document.createElement('label');
        label.className = 'chip';
        label.htmlFor = input.id;
        label.textContent = value || `Any ${legend}`;
        option.append(input, label);
        options.append(option);
    });
}
