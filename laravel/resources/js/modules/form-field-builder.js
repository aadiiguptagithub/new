// The fields of a questionnaire or a website lead form as rows, kept as text in the "definition" textarea: one field per
// line. A lead form can be a wizard; its steps are rows between the fields and lines like "== Your home ==".
const STEP_LINE = /^={2,}\s*(.*?)\s*={2,}$/u;
const TYPES = ['', 'text', 'textarea', 'number', 'date', 'select', 'location'];
const MAX_FIELDS = 20;

const isStep = row => row.hasAttribute('data-field-step');

function readLine(line) {
    const [label = '', type = '', required = '', ...choices] = line.split('|');
    return [label.trim(), type.trim(), required.trim(), choices.join('|').trim()];
}

function writeLine(row) {
    const type = row.querySelector('[data-field-type]').value;
    return [row.querySelector('[data-field-label]').value.trim(), type, row.querySelector('[data-field-required]').checked ? 'required' : '',
        type === 'select' ? row.querySelector('[data-field-choices]').value.trim() : ''].join(' | ');
}

function startBuilder(builder) {
    const definition = builder.querySelector('textarea[name="definition"]');
    const rows = builder.querySelector('[data-field-builder-rows]');
    const add = builder.querySelector('[data-field-builder-add]');
    const addStep = builder.querySelector('[data-step-add]');
    const contactStep = builder.querySelector('[data-contact-step]');
    const note = builder.querySelector('[data-builder-note]');
    const singleNote = note?.textContent;
    const stepNames = JSON.parse(builder.dataset.stepNames || '[]');
    const lines = definition.value.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
    const written = lines.filter(line => !STEP_LINE.test(line)).map(readLine);
    if (written.length > 30 || written.some(([, type, required]) => !TYPES.includes(type) || !['', 'required'].includes(required))) return;

    const fields = () => [...rows.children].filter(row => !isStep(row));
    const steps = () => [...rows.children].filter(isStep);
    const isWizard = () => stepNames.length > 0 && definition.form.querySelector('[name="form_type"]:checked')?.value === 'wizard';
    /** The step's own row and the fields under it. */
    const group = step => {
        const own = [step];
        for (let row = step.nextElementSibling; row && !isStep(row); row = row.nextElementSibling) own.push(row);
        return own;
    };

    const newField = (label = '', type = 'text', required = '', choices = '') => {
        const row = builder.querySelector('[data-field-builder-template]').content.firstElementChild.cloneNode(true);
        row.querySelector('[data-field-label]').value = label;
        row.querySelector('[data-field-type]').value = type || 'text';
        row.querySelector('[data-field-required]').checked = required === 'required';
        row.querySelector('[data-field-choices]').value = choices;
        return row;
    };
    const newStep = title => {
        const row = builder.querySelector('[data-step-template]').content.firstElementChild.cloneNode(true);
        const used = steps().map(step => step.querySelector('[data-step-title]').value.trim());
        row.querySelector('[data-step-title]').value = title ?? stepNames.find(name => !used.includes(name)) ?? '';
        return row;
    };

    /** A wizard always starts with a step. One without any gets steps of about three fields (LeadFormSchema::automaticSteps). */
    const completeSteps = () => {
        const [first] = steps();
        if (first) {
            if (first !== rows.firstElementChild) rows.prepend(first);
            return;
        }
        const all = fields();
        const size = Math.max(3, Math.ceil(all.length / stepNames.length));
        all.forEach((row, index) => { if (index % size === 0) row.before(newStep()); });
    };

    const updateSteps = wizard => {
        const all = steps();
        const names = all.map((step, index) => `${index + 1}. ${step.querySelector('[data-step-title]').value.trim() || 'Step without a name'}`);
        let at = -1;
        for (const row of rows.children) {
            if (!isStep(row)) {
                const select = row.querySelector('[data-field-step-select]');
                row.querySelector('[data-field-step-wrap]').hidden = !wizard;
                if (document.activeElement !== select) select.replaceChildren(...names.map((name, index) => new Option(name, index)));
                select.value = at;
                continue;
            }
            at += 1;
            const empty = group(row).length === 1;
            const title = row.querySelector('[data-step-title]');
            row.hidden = !wizard;
            row.querySelector('[data-step-number]').textContent = `Step ${at + 1}`;
            row.querySelector('[data-step-empty]').hidden = !empty;
            row.querySelector('[data-step-up]').disabled = at === 0;
            row.querySelector('[data-step-down]').disabled = at === all.length - 1;
            row.querySelector('[data-step-remove]').disabled = all.length === 1;
            row.querySelector('[data-step-field-add]').disabled = add.disabled;
            title.setAttribute('aria-label', `Name of step ${at + 1}`);
            title.required = wizard;
            title.setCustomValidity(wizard && empty ? 'This step has no fields. Add one or remove the step.' : '');
        }
        addStep.hidden = contactStep.hidden = !wizard;
        addStep.disabled = all.length >= stepNames.length;
        contactStep.querySelector('[data-step-number]').textContent = `Step ${all.length + 1}`;
        note.textContent = wizard ? 'Visitors see one step at a time. Name, phone and email are the last step.' : singleNote;
    };

    const update = () => {
        const wizard = isWizard();
        if (wizard) completeSteps();
        const all = fields();
        add.disabled = all.length >= MAX_FIELDS;
        for (const [index, row] of all.entries()) {
            row.querySelector('legend').textContent = `Field ${index + 1}`;
            row.querySelector('[data-field-up]').disabled = index === 0 && !(wizard && steps()[0] !== row.previousElementSibling);
            row.querySelector('[data-field-down]').disabled = index === all.length - 1 && !(wizard && row.nextElementSibling);
            row.querySelector('[data-field-remove]').disabled = all.length === 1;
            const dropdown = row.querySelector('[data-field-type]').value === 'select';
            row.querySelector('[data-field-choices-wrap]').hidden = !dropdown;
            row.querySelector('[data-field-choices]').required = dropdown;
            const label = row.querySelector('[data-field-label]');
            label.setCustomValidity(/[|\r\n]|^\s*==/.test(label.value) ? 'Use a question label without pipe characters, line breaks or == at the start.' : '');
        }
        if (stepNames.length > 0) updateSteps(wizard);
        // A single page keeps its steps too, for the day it becomes a wizard again; only a step without fields is left out.
        definition.value = [...rows.children].filter(row => !isStep(row) || wizard || group(row).length > 1)
            .map(row => isStep(row) ? `== ${row.querySelector('[data-step-title]').value.trim()} ==` : writeLine(row)).join('\n');
    };

    /** One place up or down: past the next field, or in a wizard into the step next to it. */
    const move = (row, direction) => {
        const next = `${direction}ElementSibling`;
        let beside = row[next];
        while (beside && isStep(beside) && !isWizard()) beside = beside[next];
        if (beside) beside[direction === 'previous' ? 'before' : 'after'](row);
    };
    const moveStep = (step, direction) => {
        const all = steps();
        const at = all.indexOf(step);
        if (direction === 'previous') all[at - 1].before(...group(step));
        else group(all[at + 1]).at(-1).after(...group(step));
    };
    const removeStep = step => {
        const own = group(step).slice(1);
        const next = steps()[1];
        // The fields of the first step go to the second one, all others to the step before.
        if (step === rows.firstElementChild && next) next.after(...own);
        step.remove();
    };
    const usePreset = ({ presetLabel = '', presetType = 'text', presetChoices = '' }) => {
        const [first, second] = fields();
        const row = first && !second && !first.querySelector('[data-field-label]').value.trim() ? first : newField();
        if (row !== first) rows.append(row);
        row.querySelector('[data-field-label]').value = presetLabel;
        row.querySelector('[data-field-type]').value = presetType;
        row.querySelector('[data-field-choices]').value = presetChoices;
        row.querySelector('[data-field-label]').focus();
    };

    rows.append(...lines.map(line => {
        const step = line.match(STEP_LINE);
        if (step) return stepNames.length > 0 ? newStep(step[1]) : '';
        return newField(...readLine(line));
    }).filter(Boolean));
    if (fields().length === 0) rows.append(newField());
    builder.querySelector('[data-field-builder-fallback]').hidden = true;
    builder.querySelector('[data-field-builder-editor]').hidden = false;

    // The list of steps says where a field goes with its change event; updating before that would put the old step back.
    builder.addEventListener('input', event => { if (!event.target.matches?.('[data-field-step-select]')) update(); });
    builder.addEventListener('change', event => {
        if (event.target.matches?.('[data-field-step-select]')) {
            const row = event.target.closest('.client-field-row');
            group(steps()[event.target.value]).at(-1).after(row);
            row.scrollIntoView({ block: 'nearest' });
        }
        update();
    });
    builder.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const row = button.closest('.client-field-row, [data-field-step]');
        const room = fields().length < MAX_FIELDS;
        if (button.hasAttribute('data-field-preset') && room) usePreset(button.dataset);
        else if (button.hasAttribute('data-field-builder-add') && room) rows.append(newField());
        else if (button.hasAttribute('data-step-field-add') && room) group(row).at(-1).after(newField());
        else if (button.hasAttribute('data-step-add')) rows.append(newStep());
        else if (button.hasAttribute('data-step-up')) moveStep(row, 'previous');
        else if (button.hasAttribute('data-step-down')) moveStep(row, 'next');
        else if (button.hasAttribute('data-step-remove')) removeStep(row);
        else if (button.hasAttribute('data-field-remove') && fields().length > 1) row.remove();
        else if (button.hasAttribute('data-field-up')) move(row, 'previous');
        else if (button.hasAttribute('data-field-down')) move(row, 'next');
        else return;
        const target = button.hasAttribute('data-field-builder-add') || button.hasAttribute('data-step-add') ? rows.lastElementChild
            : button.hasAttribute('data-step-field-add') ? group(row).at(-1) : null;
        update();
        if (target) target.querySelector('input').focus();
        else if (!button.isConnected) add.focus();
        else button.focus();
    });
    definition.form.addEventListener('change', event => { if (event.target.name === 'form_type') update(); });
    definition.form.addEventListener('submit', update);
    update();
}

export function initializeFormFieldBuilders() {
    for (const builder of document.querySelectorAll('[data-form-field-builder]')) {
        if (builder.dataset.builderBound === '1') continue;
        builder.dataset.builderBound = '1';
        startBuilder(builder);
    }
}
