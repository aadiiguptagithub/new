// Draws the enquiry form from a description of it: for the popup on the studio's own website and for the preview in the
// panel. Same markup as components/widget-shell.blade.php and widget-fields.blade.php. The popup script carries this file
// as it is (without the word "export"), so it must not import anything.

function make(tag, className = '', text = '', attributes = {}) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, value));
    return node;
}

function drawControl(field, name) {
    let ctrl;
    if (field.type === 'textarea') {
        ctrl = make('textarea', 'pw-control');
        ctrl.rows = 3;
        ctrl.maxLength = 4000;
    } else if (field.type === 'select') {
        ctrl = make('select', 'pw-control');
        ctrl.append(new Option('Select an option', ''), ...(field.options || []).map(option => new Option(option, option)));
    } else {
        ctrl = make('input', 'pw-control');
        ctrl.type = ['number', 'date', 'tel', 'email'].includes(field.type) ? field.type : 'text';
        // The server accepts decimals (1250.5 sq ft); without this the browser refuses them.
        if (field.type === 'number') { ctrl.step = 'any'; ctrl.min = '0'; ctrl.inputMode = 'decimal'; }
        if (field.type !== 'number' && field.type !== 'date') ctrl.maxLength = field.max || 250;
    }
    ctrl.name = name;
    ctrl.required = Boolean(field.required);
    if (field.hint) ctrl.placeholder = field.hint;
    if (field.fill) ctrl.autocomplete = field.fill;
    return ctrl;
}

/** One question: a label with its control, or cards to choose from inside a wizard. */
function drawField(field, asCards) {
    const name = field.name || `answers[${field.key}]`;
    const caption = field.label + (field.required ? ' *' : '');
    if (!asCards || field.type !== 'select' || field.options.length > 8) {
        const label = make('label', 'pw-field', caption);
        label.append(drawControl(field, name));
        return label;
    }
    const group = make('fieldset', 'pw-field');
    const choices = make('div', 'pw-choices');
    field.options.forEach(option => {
        const choice = make('label', 'pw-choice');
        const radio = make('input');
        Object.assign(radio, { type: 'radio', name, value: option, required: Boolean(field.required) });
        choice.append(radio, make('span', '', option));
        choices.append(choice);
    });
    group.append(make('legend', '', caption), choices);
    return group;
}

/**
 * The fields of the form, one page or the steps of a wizard ({ type, steps, fields, contactStep, button, phoneRequired }).
 * The questions come first in a wizard, the visitor's own details last.
 */
export function drawFields(form, cfg) {
    const contact = [
        make('div', 'pw-two-col'),
        drawField({ label: 'Email address', name: 'email', type: 'email', max: 254, hint: 'you@example.com', fill: 'email' }),
    ];
    contact[0].append(
        drawField({ label: 'Full name', name: 'name', required: true, max: 120, hint: 'Your full name', fill: 'name' }),
        drawField({ label: 'Phone number', name: 'phone', type: 'tel', required: true, max: 24, hint: '+91 98765 43210', fill: 'tel' }),
    );
    const consent = make('label', 'pw-check');
    consent.append(Object.assign(make('input'), { type: 'checkbox', name: 'consent', value: '1', required: true }), make('span', '', 'I agree to be contacted regarding my interior enquiry.'));

    const steps = cfg.steps || [];
    const nav = make('div', 'pw-nav');
    form.classList.add('pw-form');
    if (steps.length > 0) {
        const total = steps.length + 1;
        const progress = make('div', 'pw-progress');
        const bar = make('div', 'pw-progress-bar', '', { 'aria-hidden': 'true' });
        bar.append(...Array.from({ length: total }, (_, index) => make('i', index === 0 ? 'is-done' : '')));
        progress.append(make('p', 'pw-progress-text', `Step 1 of ${total}`, { 'aria-live': 'polite' }), bar);
        form.dataset.wizard = '';
        form.classList.add('is-first');
        form.append(progress, ...[...steps, null].map((step, index) => {
            const box = make('fieldset', index === 0 ? 'pw-step is-current' : 'pw-step', '', { 'data-wizard-step': '' });
            box.append(make('legend', 'pw-step-title', step ? step.title : cfg.contactStep, { tabindex: '-1' }));
            box.append(...(step ? step.fields.map(field => drawField(field, true)) : [...contact, consent]));
            return box;
        }));
        nav.append(make('button', 'pw-back', 'Back', { type: 'button', 'data-wizard-back': '' }), make('button', 'pw-submit pw-next', 'Continue', { type: 'button', 'data-wizard-next': '' }));
    } else {
        form.append(...contact, ...(cfg.fields || []).map(field => drawField(field, false)), consent);
    }
    const send = make('button', 'pw-submit pw-send', cfg.button, { type: 'submit' });
    nav.append(send);
    form.append(nav);
    return send;
}

/** The card around the form: the design's drawing, side panel and heading. Returns { shell, body }. */
export function drawShell(cfg) {
    const shell = make('div', 'public-widget pw-shell', '', { 'data-widget-design': cfg.design, 'data-widget-font': cfg.font });
    const rail = make('aside', 'pw-rail', '', { 'aria-label': 'Studio highlights' });
    const promise = make('div');
    const list = make('ul', 'pw-rail-list');
    list.append(...cfg.promise.points.map(point => make('li', '', point)));
    promise.append(make('span', 'pw-rail-eyebrow', cfg.promise.eyebrow), make('p', 'pw-rail-title', cfg.promise.title), list);
    rail.append(make('span', 'pw-art', '', { 'aria-hidden': 'true' }), promise, make('span', 'pw-rail-foot', cfg.promise.foot));

    const main = make('div', 'pw-main');
    const head = make('header', 'pw-head');
    head.append(make('span', 'pw-art', '', { 'aria-hidden': 'true' }), make('span', 'pw-badge', cfg.badge), make('h2', 'pw-title', cfg.title, { id: 'pw-title' }));
    if (cfg.intro) head.append(make('p', 'pw-intro', cfg.intro));
    const body = make('div', 'pw-body');
    main.append(head, body);
    shell.append(rail, main);
    return { shell, body };
}

/** What a visitor sees once the enquiry is in. */
export function drawThanks(message) {
    const thanks = make('div', 'pw-thanks', '', { role: 'status', tabindex: '-1' });
    thanks.append(make('span', 'pw-thanks-mark', '', { 'aria-hidden': 'true' }), make('p', 'pw-success-note', message));
    return thanks;
}
