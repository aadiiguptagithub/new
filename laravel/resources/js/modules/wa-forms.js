import { ApiError, api, goWith, pageUrl, requestKey, working } from './wa-api';
import { button, el, renderPhone } from './wa-dom';

const RULES = {
    required: (value) => value ? '' : 'Fill in this field.',
    digits: (value) => /^\d{5,20}$/.test(value) ? '' : 'Enter the ID using digits only.',
    nospace: (value) => value && !/\s/.test(value) ? '' : 'Enter the token without spaces.',
    pin: (value) => /^\d{6}$/.test(value) ? '' : 'Enter the 6-digit PIN.',
    body: (value) => {
        if (!value) return 'Write the message.';
        const numbers = variablesIn(value).map(Number);
        return numbers.every((number, index) => number === index + 1) ? '' : 'Number the variables in order, starting with {{1}}.';
    },
    url: (value) => /^https:\/\/[^\s/]+\.[^\s]+$/i.test(value) ? '' : 'Enter a full address that starts with https://',
    phone: (value) => /^\+?[\d\s()-]+$/.test(value) && /^\d{10,15}$/.test(value.replace(/\D/g, '')) ? '' : 'Enter a phone number with 10 to 15 digits.',
    template: (value) => /^[a-z0-9_]+$/.test(value) ? '' : 'Use lowercase letters, numbers and underscores only.',
    // The field holds India time without a zone, so the zone is added before comparing.
    future: (value) => new Date(`${value}+05:30`) > new Date() ? '' : 'Choose a date and time in the future.',
};

export function setError(input, message) {
    const id = `${input.id}-problem`;
    document.getElementById(id)?.remove();
    const others = (input.getAttribute('aria-describedby') ?? '').split(' ').filter((item) => item && item !== id);
    if (message) {
        input.setAttribute('aria-invalid', 'true');
        others.unshift(id);
        const holder = input.closest('[data-wa-field]');
        const error = el('p', { class: 'wa-error', id }, message);
        if (holder) holder.append(error);
        else input.closest('label').after(error);
    } else input.removeAttribute('aria-invalid');
    if (others.length) input.setAttribute('aria-describedby', others.join(' '));
    else input.removeAttribute('aria-describedby');
}

function check(input) {
    const value = input.value.trim();
    // A rule that ends with ? also accepts an empty field.
    const rule = input.dataset.waRule.replace(/\?$/, '');
    const skipped = rule !== input.dataset.waRule && !value;
    const message = rule === 'checked' ? (input.checked ? '' : 'Tick this box to continue.') : skipped ? '' : RULES[rule](value);
    setError(input, message);
    return !message;
}

/** Checks every visible field in a part of the page and moves to the first problem. */
export function validate(scope) {
    const wrong = [...scope.querySelectorAll('[data-wa-rule]')].filter((input) => !input.closest('[hidden]')).filter((input) => !check(input));
    wrong[0]?.focus();
    return wrong.length === 0;
}

/** Opens the tab or step that hides a field. */
function reveal(input) {
    const tab = input.closest('[role="tabpanel"][hidden]');
    if (tab) document.querySelector(`[role="tab"][aria-controls="${CSS.escape(tab.id)}"]`)?.click();
    input.closest('[data-wa-step-panel][hidden]')?.dispatchEvent(new CustomEvent('wa:reveal', { bubbles: true }));
}

/**
 * Puts the server's answer beside the right fields. What has no field here is shown as a message.
 * @param {ParentNode} scope
 */
export function showProblem(scope, error, notify, title = 'Not saved') {
    if (!(error instanceof ApiError)) throw error;
    const left = [];
    const shown = [];
    for (const [key, messages] of Object.entries(error.errors)) {
        const input = scope.querySelector(`[name="${CSS.escape(key)}"]:not([type="radio"]), [data-wa-name="${CSS.escape(key)}"]`);
        if (!input || input.closest('[hidden]:not([role="tabpanel"], [data-wa-step-panel])')) left.push(messages[0]);
        else shown.push([input, messages[0]]);
    }
    if (shown.length) reveal(shown[0][0]);
    for (const [input, message] of shown) {
        const zone = input.closest('[data-wa-dropzone]');
        if (zone) {
            zone.querySelector('[data-wa-drop-error]').textContent = message;
            input.setAttribute('aria-invalid', 'true');
        } else setError(input, message);
    }
    shown[0]?.[0].focus();
    if (left.length || !shown.length) notify({ title, text: left[0] ?? error.message, tone: 'error' });
}

export function bindRules(root, signal) {
    root.addEventListener('focusout', (event) => {
        if (event.target.matches?.('[data-wa-rule]:not([type="checkbox"])') && event.target.value) check(event.target);
    }, { signal });
    root.addEventListener('input', (event) => {
        if (event.target.matches?.('[data-wa-rule][aria-invalid]')) check(event.target);
        else if (event.target.matches?.('[aria-invalid]:not([type="file"])')) setError(event.target, '');
    }, { signal });
}

export function bindTabs(tabs, signal) {
    const items = [...tabs.querySelectorAll('[role="tab"]')];
    const choose = (tab) => {
        for (const item of items) {
            const on = item === tab;
            item.setAttribute('aria-selected', String(on));
            item.tabIndex = on ? 0 : -1;
            document.getElementById(item.getAttribute('aria-controls')).hidden = !on;
        }
        tabs.dispatchEvent(new CustomEvent('wa:tab', { bubbles: true }));
    };
    tabs.addEventListener('click', (event) => {
        const tab = event.target.closest('[role="tab"]');
        if (tab) choose(tab);
    }, { signal });
    tabs.addEventListener('keydown', (event) => {
        const at = items.indexOf(event.target);
        const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
        if (at < 0 || !step) return;
        event.preventDefault();
        const next = items[(at + step + items.length) % items.length];
        choose(next);
        next.focus();
    }, { signal });
}

/** Moves through step panels. onNext may refuse a step or first ask the server; onEnd runs after the last one. */
export function bindWizard(wizard, signal, { onNext = () => true, onShow = () => {}, onEnd, onExit }) {
    const panels = [...wizard.querySelectorAll('[data-wa-step-panel]')];
    const steps = [...wizard.querySelectorAll('[data-wa-stepper] > li')];
    const back = wizard.querySelector('[data-wa-back]');
    const next = wizard.querySelector('[data-wa-next]');
    const label = next.textContent;
    const backLabel = back.textContent;
    let at = 0;

    const name = () => { next.textContent = at === panels.length - 1 ? next.dataset.last : label; };
    const show = (index, focus = true) => {
        at = index;
        panels.forEach((panel, i) => { panel.hidden = i !== at; });
        steps.forEach((step, i) => {
            step.dataset.state = i < at ? 'done' : i === at ? 'current' : 'next';
            step.toggleAttribute('aria-current', false);
            if (i === at) step.setAttribute('aria-current', 'step');
            step.querySelector('[data-wa-step-note]').textContent = i < at ? ' (done)' : '';
        });
        back.disabled = at === 0 && !onExit;
        back.textContent = at === 0 && back.dataset.first ? back.dataset.first : backLabel;
        name();
        onShow(at);
        if (!focus) return;
        const heading = panels[at].querySelector('h2, h3');
        heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
        wizard.scrollIntoView({ block: 'nearest' });
    };
    back.addEventListener('click', () => { if (at === 0) onExit?.(); else show(at - 1); }, { signal });
    next.addEventListener('click', async () => {
        const step = at;
        if (next.getAttribute('aria-disabled') === 'true' || !validate(panels[step])) return;
        next.setAttribute('aria-disabled', 'true');
        next.setAttribute('aria-busy', 'true');
        if (panels[step].dataset.busy) next.textContent = panels[step].dataset.busy;
        let ready = false;
        try {
            ready = await onNext(step);
        } finally {
            next.removeAttribute('aria-disabled');
            next.removeAttribute('aria-busy');
            name();
        }
        // The person may have gone back, or closed the panel, while the server was thinking.
        if (!ready || signal.aborted || at !== step) return;
        if (step === panels.length - 1) onEnd();
        else show(step + 1);
    }, { signal });
    wizard.addEventListener('wa:reveal', (event) => show(panels.indexOf(event.target), false), { signal });
    show(0, false);
    return { show };
}

const wait = (callback, delay) => {
    let timer = 0;
    return (...values) => { clearTimeout(timer); timer = setTimeout(() => callback(...values), delay); };
};

const NOTES = { pass: 'Passed', fail: 'Failed', wait: 'Waiting', idle: 'Not run', running: 'Checking' };

const LINK_NOTES = {
    starting: 'Getting a code from WhatsApp.',
    qr: 'Waiting for the scan. The code changes by itself.',
    linking: 'Phone found. Finishing the link.',
    connected: 'Connected.',
    expired: 'This code has expired.',
};
const LINK_WAIT = 2000;
const LINK_WAIT_AFTER_ERROR = 6000;

const viewsOf = (dialog) => (view) => {
    for (const part of dialog.querySelectorAll('[data-wa-view]')) part.hidden = part.dataset.waView !== view;
};

/** The QR dialog: shows the newest code and follows the phone until it is linked. */
function bindLink(root, signal) {
    const sheet = root.querySelector('[data-wa-link-dialog]');
    const go = viewsOf(sheet);
    const view = sheet.querySelector('[data-wa-view="qr"]');
    const first = sheet.querySelector('[data-wa-view="qr-name"]');
    const box = view.querySelector('[data-wa-qr]');
    const image = view.querySelector('[data-wa-qr-image]');
    const note = view.querySelector('[data-wa-qr-note]');
    const again = view.querySelector('[data-wa-link-again]');
    let id = null;
    let turn = 0;
    let timer = 0;

    // The size of the dialog does not jump while the first code is on its way.
    const draw = ({ state, qr = null, message = null }) => {
        box.dataset.state = state;
        box.toggleAttribute('aria-busy', state === 'starting' || state === 'linking');
        image.hidden = !qr;
        if (qr && image.src !== qr) image.src = qr;
        if (!qr) image.removeAttribute('src');
        const text = message ?? LINK_NOTES[state] ?? '';
        if (note.textContent !== text) note.textContent = text;
        note.dataset.tone = ['refused', 'failed', 'expired'].includes(state) ? 'danger' : '';
        again.hidden = !['refused', 'failed', 'expired'].includes(state);
    };
    const stop = () => { turn += 1; clearTimeout(timer); };
    const follow = async (mine) => {
        let delay = LINK_WAIT;
        try {
            const { data } = await api('GET', `connections/${id}/link`, null, { signal });
            if (mine !== turn) return;
            draw(data);
            if (data.state === 'connected') { goWith({ title: 'Number connected', text: 'New messages to it appear in Chats.' }); return; }
            if (!again.hidden) return;
        } catch (error) {
            if (error.name === 'AbortError' || mine !== turn) return;
            if (error.status === 401 || error.status === 403 || error.status === 404 || error.status === 419) { draw({ state: 'failed', message: error.message }); return; }
            note.textContent = error.message;
            delay = LINK_WAIT_AFTER_ERROR;
        }
        timer = setTimeout(() => { void follow(mine); }, delay);
    };
    const watch = (channel) => {
        stop();
        id = channel;
        draw({ state: 'starting' });
        go('qr');
        view.querySelector('h3').focus({ preventScroll: true });
        void follow(turn);
    };
    /** Asks for a code for a number that is already in the table. */
    const reopen = async (channel) => {
        stop();
        const mine = turn;
        id = channel;
        draw({ state: 'starting' });
        go('qr');
        try {
            await api('POST', `connections/${channel}/link`);
            if (mine === turn) watch(channel);
        } catch (error) {
            if (mine === turn) draw({ state: 'failed', message: error.message });
        }
    };
    again.addEventListener('click', () => { void working(again, 'Asking WhatsApp…', () => reopen(id)); }, { signal });
    first.querySelector('[data-wa-link-start]').addEventListener('click', (event) => {
        const problem = first.querySelector('[data-wa-link-problem]');
        problem.hidden = true;
        if (!validate(first)) return;
        void working(event.currentTarget, 'Asking WhatsApp…', async () => {
            const input = first.querySelector('[name="name"]');
            try {
                const { data } = await api('POST', 'connections/link', { name: input.value.trim(), lead_mode: first.querySelector('[name="lead_mode"]').value });
                input.value = '';
                if (sheet.open) watch(data.public_id);
                else goWith({ title: 'Number saved', text: 'Open its QR code from the table to finish.' });
            } catch (error) {
                showProblem(first, error, ({ text }) => { problem.textContent = text; problem.hidden = false; }, 'Not linked');
            }
        });
    }, { signal });
    signal.addEventListener('abort', stop, { once: true });
    root.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-dialog-open="wa-link"]');
        if (!opener) return;
        if (opener.dataset.waLink) void reopen(opener.dataset.waLink);
        else go('qr-name');
    }, { signal });
    sheet.addEventListener('close', () => {
        stop();
        // A number was being linked, so its row is out of date.
        if (id !== null) goWith({ title: 'Number saved' });
        id = null;
    }, { signal });
}

/** Settings in the table and the card below it are saved as soon as they change, and go back when that fails. */
function bindQuickSettings(root, signal, notify) {
    for (const select of root.querySelectorAll('[data-wa-quick-lead]')) select.dataset.saved = select.value;
    const save = async (input, path, body, undo, done) => {
        input.setAttribute('aria-busy', 'true');
        input.disabled = true;
        try {
            await api('PATCH', path, body);
            done();
        } catch (error) {
            undo();
            notify({ title: 'Not saved', text: error.message, tone: 'error' });
        }
        input.disabled = false;
        input.removeAttribute('aria-busy');
        input.focus({ preventScroll: true });
    };
    root.addEventListener('change', (event) => {
        const { target } = event;
        if (target.matches('[data-wa-quick-lead]')) {
            void save(target, `connections/${target.dataset.waQuickLead}`, { lead_mode: target.value },
                () => { target.value = target.dataset.saved; }, () => goWith({ title: 'New chats setting saved' }));
        }
        if (target.matches('[data-wa-default-leads]')) {
            void save(target, 'connections/defaults', { lead_mode: target.checked ? 'auto' : 'ask' },
                () => { target.checked = !target.checked; }, () => goWith({ title: target.checked ? 'New people become leads automatically' : 'New people wait for a review' }));
        }
    }, { signal });
}

/** Connections: the setup steps and the settings of each number. */
export function initializeConnect(root, signal, notify) {
    bindQuickSettings(root, signal, notify);
    bindLink(root, signal);
    root.addEventListener('click', (event) => {
        const button = event.target.closest('[data-wa-save-number]');
        if (!button) return;
        const settings = button.closest('dialog');
        const get = (name) => settings.querySelector(`[name="${name}"]`);
        void working(button, 'Saving…', async () => {
            try {
                await api('PATCH', `connections/${button.dataset.waSaveNumber}`, {
                    name: get('name').value.trim(),
                    default_assignee: get('default_assignee').value || null,
                    lead_mode: get('lead_mode').value,
                    staff: [...settings.querySelectorAll('[data-wa-staff]:checked')].map((input) => input.value),
                });
                goWith({ title: 'Settings saved' });
            } catch (error) {
                showProblem(settings, error, notify);
            }
        });
    }, { signal });

    const sheet = root.querySelector('[data-wa-connect]');
    if (!sheet) return;
    const find = (selector) => sheet.querySelector(selector);
    const get = (name) => find(`[name="${name}"], [data-wa-name="${name}"]`);
    const SECRETS = { app_secret: 'required', access_token: 'nospace' };
    let channel = null;
    let changed = false;
    let result = null;

    const go = viewsOf(sheet);
    const copy = (id, value) => {
        const input = find(`#${id}`);
        const button = input.parentElement.querySelector('[data-copy-text]');
        input.value = value;
        button.dataset.copyText = value;
        button.disabled = !value;
    };
    const drawTests = (checks) => {
        find('[data-wa-tests]').querySelectorAll('li').forEach((item, index) => {
            const state = checks?.[index].state ?? 'idle';
            item.dataset.state = state;
            item.querySelector('[data-wa-test-note]').textContent = checks ? NOTES[state] : '';
        });
        const problem = checks?.find((check) => check.note);
        find('[data-wa-test-result]').textContent = !checks ? '' : problem?.note ?? 'Every check passed. This number is ready.';
    };
    /** A saved number keeps its secrets on the server, so they may stay blank here. */
    const fill = (data) => {
        channel = data?.public_id ?? null;
        for (const name of ['name', 'app_id', 'waba_id', 'phone_number_id']) {
            if (data) get(name).value = data[name] ?? '';
            setError(get(name), '');
        }
        for (const [name, rule] of Object.entries(SECRETS)) {
            const input = get(name);
            input.value = '';
            input.dataset.waRule = data ? `${rule}?` : rule;
            input.placeholder = data ? 'Saved. Leave blank to keep it.' : '';
            setError(input, '');
        }
        get('pin').value = '';
        get('lead_mode').value = data?.lead_mode ?? 'default';
        copy('wa-c-url', data?.callback_url ?? '');
        copy('wa-c-verify', data?.verify_token ?? '');
        find('[data-wa-not-public]').hidden = !data || data.callback_url.startsWith('https://');
    };
    const wizard = bindWizard(find('[data-wa-wizard]'), signal, {
        onExit: () => sheet.close(),
        onNext: async (step) => {
            if (step !== 0) return true;
            const body = {};
            for (const name of ['name', 'lead_mode', 'app_id', 'waba_id', 'phone_number_id', ...Object.keys(SECRETS), 'pin']) {
                const value = get(name).value.trim();
                if (value) body[name] = value;
            }
            try {
                const { data } = channel ? await api('PUT', `connections/${channel}/credentials`, body) : await api('POST', 'connections', body);
                changed = true;
                fill(data);
                return true;
            } catch (error) {
                showProblem(sheet, error, notify, 'Not connected');
                return false;
            }
        },
        onEnd: () => {
            changed = false;
            goWith(result === 'connected' ? { title: 'Number connected' }
                : { title: 'Number saved', text: 'Finish the setup from its row to start receiving messages.' });
        },
    });

    root.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-dialog-open="wa-connect"]');
        if (opener) {
            result = null;
            drawTests(null);
            const id = opener.dataset.waChannel;
            if (!id) {
                // Text from an earlier number must not end up in a new one.
                if (channel) for (const input of sheet.querySelectorAll('input:not([readonly])')) input.value = '';
                fill(null);
                wizard.show(0, false);
                go('official');
                return;
            }
            go('loading');
            api('GET', `connections/${id}`, null, { signal }).then(({ data }) => {
                if (!sheet.open) return;
                fill(data);
                go('official');
                wizard.show(Number(opener.dataset.waStep));
            }).catch((error) => {
                if (error.name === 'AbortError') return;
                sheet.close();
                notify({ title: 'Could not open this number', text: error.message, tone: 'error' });
            });
        }
        const test = event.target.closest('[data-wa-test]');
        if (test) {
            void working(test, 'Checking…', async () => {
                drawTests([0, 1, 2, 3].map(() => ({ state: 'running' })));
                find('[data-wa-test-result]').textContent = 'Asking Meta. This can take a few seconds.';
                try {
                    const answer = await api('POST', `connections/${channel}/test`);
                    changed = true;
                    result = answer.data.status;
                    drawTests(answer.checks);
                } catch (error) {
                    drawTests(null);
                    find('[data-wa-test-result]').textContent = error.message;
                }
            });
        }
    }, { signal });
    sheet.addEventListener('close', () => {
        for (const input of sheet.querySelectorAll('[data-wa-secret]')) { input.value = ''; input.type = 'password'; }
        for (const reveal of sheet.querySelectorAll('[data-wa-reveal]')) reveal.setAttribute('aria-pressed', 'false');
        // The row of the number behind this dialog is out of date.
        if (changed) goWith({ title: 'Number saved' });
    }, { signal });
}

export const variablesIn = (text) => [...new Set([...text.matchAll(/\{\{(\d+)\}\}/g)].map((match) => match[1]))].sort((a, b) => a - b);

export function field(id, label, attributes = {}, hint = '') {
    return el('div', { class: 'wa-field', 'data-wa-field': true }, el('label', { for: id }, label),
        el('input', { id, type: 'text', autocomplete: 'off', 'aria-describedby': hint ? `${id}-hint` : null, ...attributes }),
        hint ? el('p', { class: 'wa-hint', id: `${id}-hint` }, hint) : null);
}

const ACCEPT = { image: ['image/jpeg,image/png', 'JPG or PNG, up to 5 MB'], video: ['video/mp4', 'MP4, up to 5 MB'], document: ['application/pdf', 'PDF, up to 5 MB'] };

/** Makes a dropzone take the kind of file that a template header needs. */
export function setHeaderZone(zone, type, kept = '') {
    if (zone.dataset.type !== type) zone.waClear?.();
    zone.dataset.type = type;
    if (!ACCEPT[type]) return;
    zone.querySelector('input').accept = ACCEPT[type][0];
    zone.querySelector('[data-wa-drop-hint]').textContent = kept ? `${ACCEPT[type][1]}. Leave empty to use ${kept}.` : ACCEPT[type][1];
}

const zonePicture = (zone) => {
    const image = zone.querySelector('[data-wa-drop-image]');
    return image.hidden ? '' : image.src;
};

export function initializeTemplate(root, signal, notify) {
    const form = root.querySelector('[data-wa-template-form]');
    if (!form) return;
    const saved = JSON.parse(root.querySelector('[data-wa-template-data]').textContent);
    const get = (name) => form.querySelector(`[name="${name}"]`);
    const body = get('body');
    const samples = form.querySelector('[data-wa-samples]');
    const list = form.querySelector('[data-wa-buttons]');
    const screen = form.querySelector('[data-wa-phone-screen]');
    const zone = form.querySelector('[data-wa-header-media] [data-wa-dropzone]');
    let made = 0;
    let dirty = false;

    const render = () => {
        const wanted = variablesIn(body.value);
        for (const item of [...samples.children]) if (!wanted.includes(item.dataset.variable)) item.remove();
        for (const number of wanted) {
            if (samples.querySelector(`[data-variable="${number}"]`)) continue;
            const item = field(`wa-t-sample-${number}`, `Sample for {{${number}}}`, { name: `samples.${number}`, value: saved?.samples[number], 'data-wa-rule': 'required', maxlength: 200 });
            item.dataset.variable = number;
            samples.append(item);
        }
        const header = get('header').value;
        const media = header in ACCEPT;
        form.querySelector('[data-wa-header-text]').hidden = header !== 'text';
        form.querySelector('[data-wa-header-media]').hidden = !media;
        setHeaderZone(zone, media ? header : '', saved?.header === header ? saved.header_file ?? '' : '');
        form.querySelector('[data-wa-body-count]').textContent = `${body.value.length.toLocaleString('en-IN')} / 1,024`;
        for (const add of form.querySelectorAll('[data-wa-add-button]')) add.disabled = list.children.length >= 3;
        renderPhone(screen, {
            header,
            headerText: get('header_text').value,
            image: media ? zonePicture(zone) : '',
            body: body.value,
            footer: get('footer').value,
            buttons: [...list.children].map((row) => ({ type: row.dataset.type, label: row.querySelector('input').value })),
            samples: Object.fromEntries([...samples.children].map((item) => [item.dataset.variable, item.querySelector('input').value])),
        });
    };
    const insert = (before, after = '') => {
        const { selectionStart: start, selectionEnd: end, value } = body;
        const next = value.slice(0, start) + before + value.slice(start, end) + after + value.slice(end);
        if (next.length > body.maxLength) return;
        body.value = next;
        body.focus();
        body.setSelectionRange(start + before.length, end + before.length);
        dirty = true;
        render();
    };
    const addButton = (type, label = '', value = '') => {
        made += 1;
        const row = el('div', { class: 'wa-button-row', 'data-type': type },
            field(`wa-t-button-${made}`, 'Button text', { value: label, maxlength: 25, 'data-wa-rule': 'required', 'data-part': 'label' }),
            type === 'quick_reply' ? null : field(`wa-t-target-${made}`, type === 'url' ? 'Website address' : 'Phone number', { value, type: type === 'url' ? 'url' : 'tel', 'data-wa-rule': type, 'data-part': 'value', placeholder: type === 'url' ? 'https://example.com' : '+91 98765 43210' }),
            button('Remove button', { variant: 'ghost', iconName: 'trash', iconOnly: true, 'data-wa-remove-button': true }));
        list.append(row);
        return row;
    };
    const save = async (submit) => {
        const data = new FormData();
        for (const name of ['channel', 'name', 'language', 'header', 'header_text', 'body', 'footer']) data.append(name, get(name).value.trim());
        data.append('category', form.querySelector('[data-wa-category]:checked').value);
        for (const item of samples.children) data.append(`samples[${item.dataset.variable}]`, item.querySelector('input').value.trim());
        [...list.children].forEach((row, index) => {
            data.append(`buttons[${index}][type]`, row.dataset.type);
            for (const input of row.querySelectorAll('[data-part]')) {
                input.name = `buttons.${index}.${input.dataset.part}`;
                data.append(`buttons[${index}][${input.dataset.part}]`, input.value.trim());
            }
        });
        if (get('header').value in ACCEPT && zone.waFile) data.append('header_file', zone.waFile);
        if (submit) data.append('submit', '1');
        try {
            const answer = await api('POST', saved ? `templates/${saved.public_id}` : 'templates', data);
            dirty = false;
            goWith(answer.data.status === 'draft' ? { title: 'Draft saved' }
                : answer.data.status === 'approved' ? { title: 'Template approved', text: 'You can send it now.' }
                : { title: 'Sent to Meta for review', text: 'The result appears in the list.' }, pageUrl('templates'));
        } catch (error) {
            if (error instanceof ApiError && error.message.startsWith('Saved as a draft')) {
                dirty = false;
                goWith({ title: 'Not sent for review', text: error.message, tone: 'error' }, pageUrl('templates'));
                return;
            }
            showProblem(form, error, notify, submit ? 'Not sent for review' : 'Draft not saved');
        }
    };

    form.addEventListener('input', () => { dirty = true; render(); }, { signal });
    form.addEventListener('wa:file', () => { dirty = true; render(); }, { signal });
    form.addEventListener('click', (event) => {
        const wrap = event.target.closest('[data-wa-wrap]');
        if (wrap) insert(wrap.dataset.waWrap, wrap.dataset.waWrap);
        if (event.target.closest('[data-wa-variable]')) insert(`{{${Math.max(0, ...variablesIn(body.value).map(Number)) + 1}}}`);
        const add = event.target.closest('[data-wa-add-button]');
        if (add && list.children.length < 3) {
            addButton(add.dataset.waAddButton).querySelector('input').focus();
            dirty = true;
            render();
        }
        const remove = event.target.closest('[data-wa-remove-button]');
        if (remove) {
            remove.closest('.wa-button-row').remove();
            dirty = true;
            render();
            form.querySelector('[data-wa-add-button]').focus();
        }
        const draft = event.target.closest('[data-wa-save-draft]');
        // A draft may be half finished. Only its name has to be right.
        if (draft && validate(get('name').closest('[data-wa-field]').parentElement)) void working(draft, 'Saving…', () => save(false));
        const submit = event.target.closest('[data-wa-submit-template]');
        if (submit && validate(form)) void working(submit, 'Sending…', () => save(true));
    }, { signal });
    window.addEventListener('beforeunload', (event) => { if (dirty) event.preventDefault(); }, { signal });
    for (const item of saved?.buttons ?? []) addButton(item.type, item.label, item.value ?? '');
    render();
}

export function initializeCampaign(root, signal, notify) {
    const form = root.querySelector('[data-wa-campaign]');
    if (!form) return;
    const { templates, copy, limit } = JSON.parse(root.querySelector('[data-wa-campaign-data]').textContent);
    const find = (selector) => form.querySelector(selector);
    const chosen = (name) => find(`input[name="${name}"]:checked`);
    const number = (value) => value.toLocaleString('en-IN');
    const variables = find('[data-wa-variables]');
    const people = find('[data-wa-people]');
    const all = find('[data-wa-pick-all]');
    const listZone = find('#wa-m-file').closest('[data-wa-dropzone]');
    const headerZone = find('#wa-m-header').closest('[data-wa-dropzone]');
    const audienceError = find('[data-wa-audience-error]');
    const key = requestKey();
    const picked = new Map();
    let ready = 0;
    let example = '';
    let turn = 0;
    let search = 0;
    let loaded = false;

    const template = () => templates.find((item) => item.public_id === chosen('template')?.value);
    const source = () => find('[data-wa-audience] [role="tab"][aria-selected="true"]').dataset.source;
    const reusable = () => (copy?.file && copy.template === template()?.public_id ? copy.file : template()?.header_file) ?? '';

    const audience = () => {
        const data = new FormData();
        data.append('audience', source());
        if (source() === 'crm') data.append('people', [...picked.keys()].join(','));
        if (source() === 'paste') data.append('numbers', find('[name="numbers"]').value);
        if (source() === 'file') {
            data.append('file', listZone.waFile);
            if (!find('[data-wa-mapping]').hidden) for (const name of ['name_column', 'phone_column']) data.append(name, find(`[name="${name}"]`).value);
        }
        return data;
    };
    const isEmpty = () => ({ file: !listZone.waFile, crm: picked.size === 0, paste: !find('[name="numbers"]').value.trim() })[source()];
    const drawCount = () => {
        find('[data-wa-audience-count]').textContent = number(ready);
        if (ready) audienceError.textContent = '';
    };
    /** The server reads the list, so the count is what will really be sent. */
    const recount = async () => {
        turn += 1;
        const mine = turn;
        ready = 0;
        find('[data-wa-counts]').hidden = true;
        if (isEmpty()) { drawCount(); return; }
        find('[data-wa-audience-count]').textContent = '…';
        try {
            const { data } = await api('POST', 'campaigns/audience', audience(), { signal });
            if (mine !== turn) return;
            ready = data.ready;
            example = data.examples.find((person) => person.name)?.name ?? '';
            if (source() === 'file') {
                const options = (chosenAt, none) => [...(none ? [el('option', { value: -1, selected: chosenAt === null }, 'No names')] : []),
                    ...data.columns.map((title, index) => el('option', { value: index, selected: index === chosenAt }, title))];
                find('[name="name_column"]').replaceChildren(...options(data.name_column, true));
                find('[name="phone_column"]').replaceChildren(...options(data.phone_column, false));
                find('[data-wa-mapping]').hidden = false;
            }
            find('[data-wa-counts]').hidden = false;
            for (const name of ['ready', 'duplicates', 'invalid']) find(`[data-wa-count="${name}"]`).textContent = number(data[name]);
        } catch (error) {
            if (mine !== turn || error.name === 'AbortError') return;
            showProblem(form, error, notify, 'List not read');
        }
        drawCount();
    };
    const recountSoon = wait(() => { void recount(); }, 600);

    const drawPicks = () => {
        const boxes = [...people.querySelectorAll('input')];
        for (const box of boxes) box.checked = picked.has(box.value);
        const on = boxes.filter((box) => box.checked).length;
        all.checked = boxes.length > 0 && on === boxes.length;
        all.indeterminate = on > 0 && on < boxes.length;
        all.disabled = boxes.length === 0;
    };
    const loadPeople = async () => {
        search += 1;
        const mine = search;
        const words = find('#wa-m-search').value.trim();
        people.setAttribute('aria-busy', 'true');
        try {
            const { data } = await api('GET', `campaigns/audience/contacts?${new URLSearchParams({ search: words })}`, null, { signal });
            if (mine !== search) return;
            loaded = true;
            people.replaceChildren(...data.map((person) => el('label', { class: 'wa-check' }, el('input', { type: 'checkbox', value: person.id }),
                el('span', {}, el('strong', {}, person.name), el('span', { class: 'wa-hint' }, `${person.phone}, ${person.kind.toLowerCase()}`)))));
            find('[data-wa-people-note]').textContent = data.length === 0 ? (words ? 'No lead or client matches this search.' : 'No lead or client has a phone number yet.')
                : data.length >= 200 ? 'Showing the newest 200. Search to find others.' : '';
            drawPicks();
        } catch (error) {
            if (error.name !== 'AbortError' && mine === search) find('[data-wa-people-note]').textContent = error.message;
        } finally {
            if (mine === search) people.removeAttribute('aria-busy');
        }
    };
    const loadPeopleSoon = wait(() => { void loadPeople(); }, 300);

    const values = () => Object.fromEntries([...variables.querySelectorAll('input')].map((input) => [input.dataset.variable, input.value.trim()]));
    const preview = () => {
        const current = template();
        if (!current) return;
        const samples = Object.fromEntries(Object.entries(values()).map(([at, value]) => [at, value.replace(/\[name\]/gi, example || 'Contact name')]));
        renderPhone(find('[data-wa-phone-screen]'), { ...current, headerText: current.header_text, image: current.header in ACCEPT ? zonePicture(headerZone) : '', samples });
    };
    const loadTemplate = () => {
        const current = template();
        const typed = values();
        variables.replaceChildren(...(current?.variables ?? []).map((at) => {
            const item = field(`wa-m-var-${at}`, `Text for {{${at}}}`, {
                name: `values.${at}`, value: typed[at] || (copy?.template === current.public_id ? copy.values[at] : ''), maxlength: 500, 'data-variable': at, 'data-wa-rule': 'required',
                placeholder: current.samples[at] ? `Such as ${current.samples[at]}` : null,
            }, 'Every contact gets this text. [name] becomes the name of each contact.');
            const add = button('Insert contact name', { size: 'sm', variant: 'link', 'data-wa-insert-name': `wa-m-var-${at}` });
            item.append(add);
            return item;
        }));
        const media = current?.header in ACCEPT;
        find('[data-wa-header-media]').hidden = !media;
        setHeaderZone(headerZone, media ? current.header : '', media ? reusable() : '');
        preview();
    };
    /** Only templates of the WhatsApp account behind the chosen number can be sent from it. */
    const loadNumber = () => {
        const account = chosen('channel').dataset.waba;
        const inputs = [...form.querySelectorAll('input[name="template"]')];
        for (const input of inputs) {
            input.closest('label').hidden = input.dataset.waba !== account;
            if (input.dataset.waba !== account) input.checked = false;
        }
        if (!chosen('template')) {
            const first = inputs.find((input) => input.dataset.waba === account);
            if (first) first.checked = true;
        }
        find('[data-wa-no-templates]').hidden = Boolean(chosen('template'));
        loadTemplate();
    };
    const message = () => {
        const data = new FormData();
        data.append('channel', chosen('channel').value);
        data.append('template', chosen('template').value);
        for (const [at, value] of Object.entries(values())) data.append(`values[${at}]`, value);
        if (template().header in ACCEPT) {
            if (headerZone.waFile) data.append('header_file', headerZone.waFile);
            else if (copy?.file && copy.template === template().public_id) data.append('copy_file_from', copy.public_id);
        }
        return data;
    };
    const summary = () => {
        const later = chosen('when').value === 'later';
        const when = later ? `${new Date(`${find('[name="scheduled_at"]').value}+05:30`).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' })} IST` : 'As soon as you confirm';
        return { Campaign: find('[name="name"]').value.trim(), 'Send from': chosen('channel').dataset.name, Contacts: number(ready), Template: template().name, 'Send time': when };
    };

    bindWizard(form, signal, {
        onNext: async (step) => {
            if (step === 1) {
                await recount();
                if (ready > limit) audienceError.textContent = `One campaign can have up to ${number(limit)} contacts. This list has ${number(ready)}.`;
                else if (!ready && isEmpty()) audienceError.textContent = 'Choose at least one contact.';
                else if (!ready && !audienceError.textContent && !form.querySelector('[data-wa-step-panel]:not([hidden]) [aria-invalid]')) audienceError.textContent = 'None of these contacts has a phone number that can be used.';
                return ready > 0 && ready <= limit;
            }
            if (step === 2) {
                if (!template()) { notify({ title: 'Choose a template first', text: 'This number has no approved template yet.', tone: 'error' }); return false; }
                if (template().header in ACCEPT && !headerZone.waFile && !reusable()) {
                    headerZone.querySelector('[data-wa-drop-error]').textContent = 'Add the file for the header of this template.';
                    headerZone.querySelector('input').focus();
                    return false;
                }
            }
            return true;
        },
        onShow: (step) => {
            if (step === 2) preview();
            if (step === 4) find('[data-wa-review]').replaceChildren(...Object.entries(summary()).map(([name, value]) => el('div', {}, el('dt', {}, name), el('dd', {}, value))));
        },
        onEnd: () => {
            const details = summary();
            root.querySelector('[data-wa-confirm-text]').textContent = `“${details.Campaign}” goes to ${details.Contacts} ${ready === 1 ? 'contact' : 'contacts'} from ${details['Send from']}. Send time: ${details['Send time'].replace(/^As/, 'as')}.`;
            document.getElementById('wa-m-confirm').showModal();
        },
    });

    form.addEventListener('input', (event) => {
        const { target } = event;
        if (target === all) for (const box of people.querySelectorAll('input')) { box.checked = all.checked; if (all.checked) picked.set(box.value, true); else picked.delete(box.value); }
        if (people.contains(target)) { if (target.checked) picked.set(target.value, true); else picked.delete(target.value); }
        if (target === all || people.contains(target)) {
            drawPicks();
            turn += 1;
            ready = picked.size;
            find('[data-wa-counts]').hidden = true;
            drawCount();
        }
        if (target.id === 'wa-m-search') loadPeopleSoon();
        if (target.name === 'numbers') recountSoon();
        if (target.name === 'name_column' || target.name === 'phone_column') void recount();
        if (target.name === 'channel') loadNumber();
        if (target.name === 'template') loadTemplate();
        if (target.dataset.variable) preview();
        find('[data-wa-later]').hidden = chosen('when').value !== 'later';
    }, { signal });
    form.addEventListener('wa:tab', () => {
        if (source() === 'crm' && !loaded) void loadPeople();
        void recount();
    }, { signal });
    form.addEventListener('wa:file', (event) => {
        if (event.target === listZone) {
            find('[data-wa-mapping]').hidden = true;
            void recount();
        } else preview();
    }, { signal });
    form.addEventListener('click', (event) => {
        const insert = event.target.closest('[data-wa-insert-name]');
        if (insert) {
            const input = document.getElementById(insert.dataset.waInsertName);
            input.setRangeText('[name]', input.selectionStart, input.selectionEnd, 'end');
            input.focus();
            setError(input, '');
            preview();
        }
        const test = event.target.closest('[data-wa-send-test]');
        if (test && validate(test.closest('[data-wa-test-box]'))) {
            void working(test, 'Sending…', async () => {
                const data = message();
                data.append('phone', find('[name="phone"]').value.trim());
                try {
                    await api('POST', 'campaigns/test', data);
                    notify({ title: 'Test sent', text: 'Check WhatsApp on that phone.' });
                } catch (error) {
                    showProblem(form, error, notify, 'Test not sent');
                }
            });
        }
    }, { signal });
    root.querySelector('[data-wa-send-campaign]').addEventListener('click', (event) => {
        void working(event.currentTarget, 'Creating…', async () => {
            const data = message();
            for (const [name, value] of audience()) data.append(name, value);
            data.append('name', find('[name="name"]').value.trim());
            data.append('consent', find('[name="consent"]').checked ? '1' : '0');
            data.append('when', chosen('when').value);
            if (chosen('when').value === 'later') data.append('scheduled_at', find('[name="scheduled_at"]').value);
            data.append('request_key', key);
            try {
                const answer = await api('POST', 'campaigns', data);
                goWith({ title: answer.data.status === 'scheduled' ? 'Campaign scheduled' : 'Campaign started' }, pageUrl(`campaigns/${answer.data.public_id}`));
            } catch (error) {
                document.getElementById('wa-m-confirm').close();
                showProblem(form, error, notify, 'Campaign not created');
            }
        });
    }, { signal });
    loadNumber();
    drawCount();
}
