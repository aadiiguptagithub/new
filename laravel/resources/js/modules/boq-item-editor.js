// The BOQ item form: what each unit can be measured by, the size boxes, and the live price.

const SIZE_WORDS = {
    length: { unit: 'metres (m)', example: name => `Example: a ${name} of 10 ft is 3.048.` },
    area: { unit: 'square metres (m²)', example: name => `Example: a ${name} of 10 ft × 6 ft is 5.574.` },
    volume: { unit: 'cubic metres (m³)', example: name => `Example: a ${name} of 1 cubic foot is 0.0283.` },
};
const USUAL_FORMULA = { length: 'L * N', area: 'L * W * N', volume: 'L * W * H * N' };
const FIELDS_OF = { manual: 'QN', length: 'LN', area_lw: 'LWN', area_lh: 'LHN', volume: 'LWHN' };
const PREVIEW_PAUSE_MS = 350;
const PICTURE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
// The server keeps a small thumbnail, so a phone photo is shrunk here instead of being uploaded in full.
const PICTURE_SIDE = 1000;

const rupees = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
const amount = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 4 });
const unitKey = code => (code ?? '').trim().toLowerCase().replace(/[.\s_-]/g, '');
const isBlank = input => input.value.trim() === '';

/** The letters a formula uses; "x" is a multiplication sign, not a size. */
const lettersIn = formula => [...new Set(formula.toUpperCase().match(/[LWHQN]/g) ?? [])].join('');

function show(element, visible) {
    if (!element) return;
    element.hidden = !visible;
    for (const input of element.querySelectorAll('input, select')) input.disabled = !visible;
}

function filterOptions(select, allowed) {
    for (const option of select.options) {
        option.hidden = option.disabled = !allowed(option);
    }
    if (!select.selectedOptions[0] || select.selectedOptions[0].disabled) {
        select.value = [...select.options].find(option => !option.disabled)?.value ?? '';
    }
}

/** The price panel. Returns { schedule, measured }: measured() is the quantity of the values on screen, if known. */
function initializePreview(form, missing, signal) {
    const dialog = form.closest('dialog');
    const status = form.querySelector('[data-boq-preview-result]');
    const warnings = form.querySelector('[data-boq-preview-warnings]');
    const output = name => form.querySelector(`[data-boq-${name}]`);
    const outputs = ['measured', 'purchase', 'billable', 'selling-rate', 'line-amount', 'line-discount', 'line-tax', 'line-total'].map(output);
    const [measured, purchase, billable, rate, lineAmount, lineDiscount, lineTax, lineTotal] = outputs;
    // What the price does not depend on; a change to these asks for nothing.
    const irrelevant = new Set(['_token', 'request_key', 'revision', 'line_stamp', 'boq_editor', 'boq_measurement_mode', 'name', 'code', 'category', 'subcategory',
        'specification', 'brand', 'execution_notes', 'reference_image', 'remove_reference_image', 'included', 'save_to_catalogue', 'custom_unit_name']);
    let timer;
    let request;
    let shown = null;
    let quantity = null;

    const signature = () => {
        const values = new URLSearchParams();
        for (const [name, value] of new FormData(form)) {
            if (!irrelevant.has(name) && typeof value === 'string') values.append(name, value.trim());
        }
        return values.toString();
    };
    const clear = (message = '') => {
        for (const field of outputs) field.textContent = '—';
        status.textContent = message;
        warnings.hidden = true;
        shown = null;
        quantity = null;
    };
    const render = saved => {
        const withUnit = value => `${amount.format(Number(value))} ${saved.unit_snapshot.code}`;
        const money = minor => rupees.format(minor / 100);
        measured.textContent = withUnit(saved.measured_quantity);
        purchase.textContent = withUnit(saved.consumption_quantity);
        billable.textContent = withUnit(saved.billable_quantity);
        rate.textContent = money(saved.unit_selling_rate_minor);
        lineAmount.textContent = money(saved.subtotal_minor);
        lineDiscount.textContent = `− ${money(saved.discount_minor)}`;
        output('discount-row').hidden = saved.discount_minor === 0;
        lineTax.textContent = `${money(saved.tax_minor)} (${amount.format(Number(saved.tax_percent))}%)`;
        lineTotal.textContent = money(saved.total_minor);
        status.textContent = '';
        warnings.replaceChildren(...(saved.warnings ?? []).map(text => {
            const item = document.createElement('li');
            item.textContent = text;
            return item;
        }));
        warnings.hidden = !saved.warnings?.length;
        quantity = saved.measured_quantity;
    };
    const ask = async () => {
        const wanted = signature();
        const controller = new AbortController();
        request = controller;
        const body = new FormData(form);
        for (const name of ['reference_image', 'specification', 'brand', 'execution_notes']) body.delete(name);
        try {
            const response = await fetch(form.dataset.previewUrl, { method: 'POST', body, headers: { Accept: 'application/json' }, signal: controller.signal });
            if (response.status === 429) {
                // Too much typing for one minute: ask again quietly, the numbers on screen stay.
                timer = setTimeout(() => { void ask(); }, Math.max(1, Number(response.headers.get('Retry-After')) || 5) * 1000);
                return;
            }
            const saved = await response.json().catch(() => ({}));
            if (controller.signal.aborted) return;
            if (response.ok) {
                render(saved);
                shown = wanted;
            } else {
                clear(response.status === 401 || response.status === 419
                    ? 'You are signed out, so the price cannot be worked out.'
                    : Object.values(saved.errors ?? {}).flat()[0] ?? saved.message ?? 'The price could not be worked out.');
            }
        } catch (error) {
            if (error?.name !== 'AbortError') clear('No connection. The price is worked out again after the next change.');
        } finally {
            if (request === controller) form.removeAttribute('data-boq-pricing');
        }
    };
    const stop = () => {
        clearTimeout(timer);
        request?.abort();
        form.removeAttribute('data-boq-pricing');
    };
    const schedule = () => {
        if (!dialog.open) return;
        const waitingFor = missing();
        if (waitingFor.length) {
            stop();
            clear(`Enter ${waitingFor.join(', ')} to see the price.`);
            return;
        }
        if (signature() === shown) {
            stop();
            return;
        }
        stop();
        quantity = null;
        form.setAttribute('data-boq-pricing', '');
        timer = setTimeout(() => { void ask(); }, PREVIEW_PAUSE_MS);
    };
    const fromField = ({ target }) => {
        if (!irrelevant.has(target.name)) schedule();
    };
    form.addEventListener('input', fromField);
    form.addEventListener('change', fromField);
    form.addEventListener('submit', stop);
    const opened = new MutationObserver(schedule);
    opened.observe(dialog, { attributes: true, attributeFilter: ['open'] });
    signal?.addEventListener('abort', () => { opened.disconnect(); stop(); }, { once: true });

    return { schedule, measured: () => (signature() === shown ? quantity : null) };
}

/** Checks a chosen picture and shrinks it. form.pictureReady resolves once the file to upload is in place. */
function initializePicture(form) {
    const picker = form.querySelector('[data-boq-image-picker]');
    const input = picker?.querySelector('input[type="file"]');
    if (!input) return;
    const row = picker.querySelector('[data-boq-image-preview]');
    const thumb = picker.querySelector('[data-boq-image-thumb]');
    const error = picker.querySelector('[data-boq-image-error]');
    const remove = picker.querySelector('input[name="remove_reference_image"]');
    const before = { src: thumb.getAttribute('src') ?? '', hidden: row.hidden };

    const prepare = async file => {
        const picture = await createImageBitmap(file);
        const scale = Math.min(1, PICTURE_SIDE / Math.max(picture.width, picture.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(picture.width * scale));
        canvas.height = Math.max(1, Math.round(picture.height * scale));
        canvas.getContext('2d').drawImage(picture, 0, 0, canvas.width, canvas.height);
        picture.close();
        thumb.src = canvas.toDataURL('image/webp', 0.7);
        if (scale === 1 && file.size < 1_000_000) return;
        const blob = await new Promise(done => { canvas.toBlob(done, 'image/webp', 0.88); });
        if (!blob) return;
        const files = new DataTransfer();
        const extension = blob.type === 'image/webp' ? '.webp' : '.png';
        files.items.add(new File([blob], file.name.replace(/\.[^.]*$/, '') + extension, { type: blob.type }));
        input.files = files.files;
    };
    const refuse = message => {
        input.value = '';
        thumb.src = before.src;
        row.hidden = before.hidden;
        error.textContent = message;
        error.hidden = false;
    };
    input.addEventListener('change', () => {
        const file = input.files?.[0];
        error.hidden = true;
        if (!file) {
            thumb.src = before.src;
            row.hidden = before.hidden;
            return;
        }
        if (!PICTURE_TYPES.includes(file.type)) {
            refuse(`${file.name} cannot be used. Choose a JPG, PNG or WebP picture.`);
            return;
        }
        form.pictureReady = prepare(file).then(() => {
            row.hidden = false;
            if (remove) remove.checked = false;
        }, () => refuse(`${file.name} cannot be opened as a picture. Choose another one.`)).finally(() => { form.pictureReady = null; });
    });
}

function initializeCatalogueSearch(form, catalogue) {
    const search = form.querySelector('[data-boq-catalogue-search]');
    if (!search || !catalogue) return;
    const found = form.querySelector('[data-boq-catalogue-found]');
    let timer;
    let request;
    const run = async () => {
        request?.abort();
        request = new AbortController();
        try {
            const response = await fetch(`${search.dataset.boqCatalogueSearch}?search=${encodeURIComponent(search.value.trim())}`,
                { headers: { Accept: 'text/html' }, signal: request.signal });
            if (!response.ok || response.redirected) throw new Error('Search failed');
            const options = new DOMParser().parseFromString(`<select>${await response.text()}</select>`, 'text/html').querySelector('select');
            const count = options.querySelectorAll('option').length;
            const chosen = catalogue.selectedOptions[0];
            // The item already picked stays in the list, whatever is searched for next.
            for (const group of catalogue.querySelectorAll('optgroup')) group.remove();
            if (chosen?.value && !options.querySelector(`option[value="${CSS.escape(chosen.value)}"]`)) catalogue.append(chosen);
            for (const option of [...catalogue.querySelectorAll(':scope > option[value]:not([value=""])')]) if (option !== chosen) option.remove();
            const value = chosen?.value ?? '';
            catalogue.append(...options.children);
            catalogue.value = value;
            found.textContent = count === 0 ? 'No item has this name or code.' : `${count} ${count === 1 ? 'item' : 'items'} listed above.`;
        } catch (error) {
            if (error?.name !== 'AbortError') found.textContent = 'The search did not work. Try again.';
        }
    };
    search.addEventListener('input', event => {
        event.stopPropagation();
        clearTimeout(timer);
        timer = setTimeout(() => { void run(); }, 300);
    });
}

export function initializeItemEditor(form, signal) {
    if (form.dataset.boqItemBound === '1') return;
    form.dataset.boqItemBound = '1';
    const field = name => form.elements.namedItem(name);
    const part = name => form.querySelector(`[data-boq-${name}]`);
    const methodsFor = JSON.parse(form.dataset.boqMethods);
    const knownUnits = JSON.parse(form.dataset.boqKnownUnits);
    const catalogue = field('catalogue_version');
    const category = field('category');
    const subcategory = field('subcategory');
    const unit = field('unit');
    const room = field('room_display');
    const group = field('group');
    const method = field('measurement[method]');
    const dimension = field('measurement[dimension_unit]');
    const formula = field('measurement[formula]');
    const unitSize = field('measurement[custom_unit_to_si]');
    const multiplier = field('measurement[multiplier]');
    const [directMode, sizesMode] = form.querySelectorAll('.boq-editor-modes input');
    const rows = part('item-rows');
    const addRow = part('item-row-add');
    const template = part('item-row-template');

    /** @returns {{ type: string, code: string, name: string }} the unit as chosen, or as typed for a new one */
    const chosenUnit = () => {
        if (unit.value === '__custom__') {
            const code = field('custom_unit_code').value.trim();
            return { type: field('custom_unit_type').value, code, name: code };
        }
        const { unitType = '', unitCode = '' } = unit.selectedOptions[0]?.dataset ?? {};
        return { type: unitType, code: unitCode, name: unitCode };
    };
    // An item saved with a formula on a counted unit keeps it as long as its unit stays.
    const saved = { method: method.value, unit: unit.value };
    const methodsNow = () => {
        const { type } = chosenUnit();
        const methods = methodsFor[type] ?? ['area_lw', 'area_lh', 'length', 'volume', 'formula'];
        return methods.length === 0 && saved.method === 'formula' && saved.unit === unit.value ? ['formula'] : methods;
    };

    // Direct quantity and sizes each keep what was typed in them while the other one is shown.
    const kept = { direct: null, sizes: null };
    const readRows = () => ({
        multiplier: multiplier.value,
        rows: [...rows.children].map(row => Object.fromEntries([...row.querySelectorAll('[data-boq-measurement-field]')].map(input => [input.dataset.boqMeasurementField, input.value]))),
    });
    const newRow = (values = {}) => {
        const row = template.content.firstElementChild.cloneNode(true);
        for (const input of row.querySelectorAll('[data-boq-measurement-field]')) {
            input.value = values[input.dataset.boqMeasurementField] ?? (input.dataset.boqMeasurementField === 'N' ? '1' : '');
        }
        return row;
    };
    const writeRows = state => {
        rows.replaceChildren(...(state?.rows ?? [{}]).map(newRow));
        multiplier.value = state?.multiplier ?? '1';
    };
    const methodOfType = {};
    const sizeOfUnit = {};
    let sizeShownFor = unit.value;

    const useSizes = wanted => {
        if (wanted === (method.value !== 'manual')) return;
        const total = wanted ? null : preview.measured();
        kept[wanted ? 'direct' : 'sizes'] = readRows();
        if (wanted) {
            const methods = methodsNow();
            method.value = methods.includes(methodOfType[chosenUnit().type]) ? methodOfType[chosenUnit().type] : methods[0];
            writeRows(kept.sizes);
        } else {
            method.value = 'manual';
            // The measured total becomes the quantity, already multiplied, so nothing is counted twice.
            writeRows(total === null ? kept.direct : { rows: [{ Q: String(Number(total)) }], multiplier: '1' });
        }
    };

    const update = () => {
        const { type, code, name } = chosenUnit();
        const methods = methodsNow();
        const counted = methods.length === 0;
        if (counted) useSizes(false);
        else if (method.value !== 'manual' && !methods.includes(method.value)) method.value = methodOfType[type] ?? methods[0];
        for (const option of method.options) {
            option.disabled = option.value !== 'manual' && !methods.includes(option.value);
            option.hidden = option.disabled || option.value === 'manual';
        }
        const manual = method.value === 'manual';
        directMode.checked = manual;
        sizesMode.checked = !manual;
        sizesMode.disabled = counted;
        const help = part('mode-help');
        help.hidden = !counted;
        help.textContent = counted ? `${name || 'This unit'} is counted, so type the quantity.` : '';

        show(part('custom-unit'), unit.value === '__custom__');
        for (const input of ['custom_unit_code', 'custom_unit_name']) field(input).required = unit.value === '__custom__';

        const custom = method.value === 'formula';
        if (custom && isBlank(formula) && document.activeElement !== formula) formula.value = USUAL_FORMULA[type] ?? 'Q * N';
        show(part('formula-field'), custom);
        const letters = custom ? lettersIn(formula.value) : FIELDS_OF[method.value];

        const askSize = !manual && type in SIZE_WORDS && code !== '' && !knownUnits[type].includes(unitKey(code));
        if (askSize && sizeShownFor !== unit.value) {
            // The size typed for one unit is not the size of another one.
            sizeOfUnit[sizeShownFor] = unitSize.value;
            unitSize.value = sizeOfUnit[unit.value] ?? '';
            sizeShownFor = unit.value;
        }
        show(part('size-field'), askSize);
        if (askSize) {
            form.querySelector(`label[for="${unitSize.id}"]`).textContent = `Size of 1 ${name} in ${SIZE_WORDS[type].unit}`;
            part('size-help').textContent = SIZE_WORDS[type].example(name);
        }

        const single = manual && rows.children.length === 1 && Number(multiplier.value) === 1
            && Number(rows.querySelector('[data-boq-measurement-field="N"]').value) === 1;
        rows.toggleAttribute('data-direct-quantity', single);
        [...rows.children].forEach((row, index) => {
            row.querySelector('legend').textContent = `Measurement ${index + 1}`;
            for (const input of row.querySelectorAll('[data-boq-measurement-field]')) {
                const key = input.dataset.boqMeasurementField;
                const cell = input.parentElement;
                const label = cell.querySelector('[data-boq-size-label]');
                const measure = key === 'Q' ? code : (key === 'N' ? '' : dimension.value);
                input.name = `measurement[rows][${index}][${key}]`;
                input.disabled = !letters.includes(key);
                cell.hidden = input.disabled || (single && key === 'N');
                label.textContent = (custom ? `${key} · ` : '') + label.dataset.boqSizeLabel + (measure ? ` (${measure})` : '');
                if ('LWH'.includes(key)) input.placeholder = ['ft', 'in'].includes(dimension.value) ? '12.5 or 7\'6"' : '12.5';
            }
            const remove = row.querySelector('[data-boq-item-row-remove]');
            remove.hidden = rows.children.length === 1;
        });
        addRow.disabled = rows.children.length >= 100;
        part('advanced').hidden = manual;
        part('row-tools').hidden = single;
        part('multiplier').hidden = single;
        part('measured-row').hidden = manual;
        const saveToCatalogue = part('save-catalogue');
        if (saveToCatalogue) show(saveToCatalogue, !catalogue?.value);
        category.required = unit.required = !catalogue?.value && !field('line');
    };

    const missing = () => {
        const labels = [];
        if (!unit.value && !catalogue?.value && !field('line')) labels.push('a unit');
        for (const input of form.elements) {
            if (input.disabled || !input.required || !input.name || !isBlank(input) || input === category || input === unit) continue;
            if (['name', 'custom_unit_name'].includes(input.name) || input.name === 'group') continue;
            const label = input.closest('.field')?.querySelector('[data-boq-size-label], label')?.textContent.trim() ?? input.name;
            if (!labels.includes(label)) labels.push(label);
        }
        return labels;
    };
    const preview = initializePreview(form, missing, signal);
    const refresh = () => { update(); preview.schedule(); };

    const subcategoryOf = { [category.value]: subcategory.value };
    let categoryShown = category.value;
    const useCategory = () => {
        filterOptions(subcategory, option => !option.dataset.category || option.dataset.category === category.value);
        const remembered = subcategoryOf[category.value];
        if (remembered && [...subcategory.options].some(option => option.value === remembered && !option.disabled)) subcategory.value = remembered;
        categoryShown = category.value;
    };
    const useRoom = () => filterOptions(group, option => option.dataset.room === room.value);

    room.addEventListener('change', useRoom);
    category.addEventListener('change', () => {
        subcategoryOf[categoryShown] = subcategory.value;
        subcategory.value = '';
        useCategory();
    });
    unit.addEventListener('change', refresh);
    field('custom_unit_type').addEventListener('change', refresh);
    field('custom_unit_code').addEventListener('input', refresh);
    dimension.addEventListener('change', update);
    formula.addEventListener('input', update);
    method.addEventListener('change', () => {
        methodOfType[chosenUnit().type] = method.value;
        update();
    });
    for (const mode of [directMode, sizesMode]) {
        mode.addEventListener('change', () => {
            if (!sizesMode.disabled) useSizes(sizesMode.checked);
            refresh();
        });
    }
    catalogue?.addEventListener('change', () => {
        const chosen = catalogue.selectedOptions[0]?.dataset ?? {};
        if (catalogue.value && chosen.name !== undefined) {
            for (const [name, key] of Object.entries({
                name: 'name', code: 'code', specification: 'specification', unit: 'unitId', material_rate: 'material',
                labour_rate: 'labour', 'measurement[waste_percent]': 'waste', category: 'categoryId',
            })) {
                field(name).value = chosen[key] ?? '';
            }
            subcategoryOf[chosen.categoryId] = chosen.subcategoryId ?? '';
            subcategory.value = '';
            useCategory();
        }
        refresh();
    });
    // A form filled in one go, by Aura, reports the change on the form itself.
    form.addEventListener('change', ({ target }) => { if (target === form) refresh(); });
    addRow.addEventListener('click', () => {
        if (rows.children.length >= 100) return;
        rows.append(newRow());
        refresh();
        rows.lastElementChild.querySelector('label:not([hidden]) input').focus();
    });
    rows.addEventListener('click', event => {
        const remove = event.target.closest('[data-boq-item-row-remove]');
        if (!remove || rows.children.length <= 1) return;
        remove.closest('fieldset').remove();
        refresh();
        addRow.focus();
    });

    initializePicture(form);
    initializeCatalogueSearch(form, catalogue);
    useRoom();
    useCategory();
    refresh();
}
