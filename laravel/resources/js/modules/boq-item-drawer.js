// The drawer around the BOQ item form: it opens over the BOQ page without loading the page again, keeps what was
// typed when it is closed by mistake or a save fails, and says what went wrong next to the Save button.
import { initializeItemEditor } from './boq-item-editor';
import { pricesSaved } from './boq-builder';

const EXIT_MS = 300;
const ITEM_ADDRESS = /\/items\/[^/]+\/(?:edit|duplicate)$/;

let page = new AbortController();
// The page's own Add drawer, while an Edit or Duplicate drawer stands in its place.
let parked = null;
// What each open form contained when it was opened. A drawer without an entry can be closed without asking.
const startedWith = new WeakMap();
const bindings = new WeakMap();

const drawerNow = () => document.getElementById('boq-item');
const formOf = dialog => dialog?.querySelector('[data-boq-item-editor]') ?? null;
const newKey = () => {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
};

function element(tag, className, text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    node.textContent = text;
    return node;
}

function button(label, work, primary = false) {
    const node = element('button', primary ? 'button button-primary' : 'button', label);
    node.type = 'button';
    node.addEventListener('click', work);
    return node;
}

/** Everything typed in the form, to tell whether something would be lost. */
function typed(form) {
    const values = [];
    for (const [name, value] of new FormData(form)) {
        if (['_token', 'request_key', 'revision', 'line_stamp'].includes(name)) continue;
        values.push(`${name}=${typeof value === 'string' ? value.trim() : `${value.name}:${value.size}`}`);
    }
    return values.join('\n');
}

/** Shows a message with its choices right above the Save buttons. */
function showBar(dialog, kind, lines, actions = []) {
    const bar = dialog.querySelector('[data-boq-item-bar]');
    if (!bar) return;
    const text = element('div', 'boq-item-bar-text');
    text.append(...lines.map((line, index) => element(index === 0 ? 'strong' : 'span', '', line)));
    const choices = element('div', 'boq-item-bar-actions');
    choices.append(...actions);
    bar.dataset.kind = kind;
    bar.replaceChildren(text, ...(actions.length ? [choices] : []));
    bar.hidden = false;
}

function hideBar(dialog, kind = null) {
    const bar = dialog.querySelector('[data-boq-item-bar]');
    if (bar && (kind === null || bar.dataset.kind === kind)) bar.hidden = true;
}

// ---------------------------------------------------------------- problems with a field

const labelOf = input => (input.closest('.field')?.querySelector('[data-boq-size-label], label')?.textContent ?? input.name).replace(/\s*(\*|\(optional\))/g, '').trim();

function clearProblems(form) {
    for (const input of form.querySelectorAll('[data-boq-problem]')) {
        input.removeAttribute('aria-invalid');
        input.removeAttribute('data-boq-problem');
    }
    for (const note of form.querySelectorAll('.boq-field-problem')) note.remove();
}

/** measurement.rows.0.L names the box measurement[rows][0][L]; the work group is shown to the member as the room. */
function inputNamed(form, key) {
    const [first, ...rest] = key.split('.');
    const name = first + rest.map(step => `[${step}]`).join('');
    const found = form.elements.namedItem(key === 'group' ? 'room_display' : name);
    const input = found instanceof RadioNodeList ? found[0] : found;
    return input && input.type !== 'hidden' ? input : null;
}

function markProblem(input, message) {
    const host = input.closest('.field') ?? input.parentElement;
    input.setAttribute('aria-invalid', 'true');
    input.dataset.boqProblem = '';
    host.querySelector('.boq-field-problem')?.remove();
    host.append(element('p', 'field-error boq-field-problem', message));
}

function showProblems(dialog, form, problems) {
    clearProblems(form);
    let first = null;
    for (const { input, message } of problems) {
        if (!input) continue;
        const details = input.closest('details');
        if (details) details.open = true;
        markProblem(input, message);
        first ??= input;
    }
    showBar(dialog, 'problem', ['Not saved yet.', ...new Set(problems.map(({ message }) => message))].slice(0, 5));
    if (first) {
        first.scrollIntoView({ block: 'center' });
        first.focus({ preventScroll: true });
    }
}

/** What the browser itself can see is missing, before anything is sent. */
function emptyFields(form) {
    return [...form.elements].filter(input => input.name && input.willValidate && !input.checkValidity()).map(input => {
        const shown = input.name === 'group' ? form.elements.namedItem('room_display') : input;
        const choice = shown.tagName === 'SELECT';
        return {
            input: shown,
            message: `${labelOf(shown)}: ${input.validity.valueMissing ? (choice ? 'choose one.' : 'fill this in.') : input.validationMessage}`,
        };
    });
}

// ---------------------------------------------------------------- a save that did not go through

/** A page left open for long, or signed in again in another tab, needs the present security token. */
async function refreshToken() {
    const response = await fetch(document.querySelector('[data-boq-item-drawer]').dataset.boqItemDrawer, { headers: { Accept: 'text/html' }, cache: 'no-store' });
    if (!response.ok || response.redirected) return false;
    const token = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('input[name="_token"]')?.value;
    if (!token) return false;
    for (const input of document.querySelectorAll('input[name="_token"]')) input.value = token;
    return true;
}

async function explainFailure(dialog, form, { status, data, signedOut, retryAfter, savedAt, submitter }) {
    if (savedAt) {
        startedWith.delete(dialog);
        // Reloaded, not assigned: an address that differs only after the # would stay on this page.
        history.replaceState(null, '', savedAt);
        window.location.reload();
        return;
    }
    const again = () => form.requestSubmit(submitter?.isConnected ? submitter : undefined);
    const conflict = data?.conflict;
    const useCurrent = values => {
        for (const [name, value] of Object.entries(values)) {
            const input = form.elements.namedItem(name);
            if (input) input.value = value;
        }
        form.elements.namedItem('request_key').value = newKey();
        hideBar(dialog);
    };
    const showBoq = () => {
        startedWith.delete(dialog);
        window.location.assign(form.dataset.boqUrl);
    };
    if (status === 419 && !form.dataset.boqTokenRetried) {
        form.dataset.boqTokenRetried = '1';
        if (await refreshToken().catch(() => false)) {
            again();
            return;
        }
        signedOut = true;
    }
    delete form.dataset.boqTokenRetried;

    if (signedOut || status === 401 || status === 419) {
        const signIn = element('a', 'button', 'Sign in');
        signIn.href = '/login';
        signIn.target = '_blank';
        signIn.rel = 'noopener';
        showBar(dialog, 'failure', ['Not saved: you are signed out.', 'Sign in in the new tab, then come back and press Save again. What you typed stays here.'], [signIn]);
    } else if (status === 422 && data?.errors) {
        showProblems(dialog, form, Object.entries(data.errors).map(([key, messages]) => ({ input: inputNamed(form, key), message: [messages].flat()[0] })));
    } else if (conflict?.reason === 'item_changed') {
        showBar(dialog, 'failure', ['Not saved: this item was changed meanwhile.', 'It was changed in another tab or by another member after you opened it.'], [
            button('Show their version', () => {
                startedWith.delete(dialog);
                const url = new URL(document.querySelector('[data-boq-item-drawer]').dataset.boqItemDrawer, window.location.href);
                url.searchParams.set('line', form.elements.namedItem('line').value);
                void openItemDrawer(url.href);
            }),
            button('Save mine instead', () => { useCurrent({ revision: conflict.revision, line_stamp: conflict.line_stamp }); again(); }, true),
        ]);
    } else if (conflict?.reason === 'item_removed') {
        showBar(dialog, 'failure', ['Not saved: this item was removed from the BOQ.', 'It was removed in another tab or by another member after you opened it.'], [
            button('Show the BOQ', showBoq),
            button('Add it as a new item', () => {
                useCurrent({ revision: conflict.revision, line_stamp: 'new', code: '' });
                form.elements.namedItem('line').remove();
                again();
            }, true),
        ]);
    } else if (conflict?.reason === 'already_saved') {
        showBar(dialog, 'failure', ['Your first Save had already gone through.', 'The answer was lost on the way. Open the BOQ again to see the item; later changes were not saved.'], [button('Show the BOQ', showBoq, true)]);
    } else if (status === 429) {
        showBar(dialog, 'failure', ['Not saved: too many saves in one minute.', `Press Save again in ${retryAfter || 60} seconds. What you typed stays here.`]);
    } else if (status === 413) {
        showBar(dialog, 'failure', ['Not saved: the picture is too large for the server.', 'Choose a smaller picture, then press Save again.']);
    } else if (status === 404) {
        showBar(dialog, 'failure', ['Not saved: this BOQ or item is not there any more.'], [button('Show the BOQ', showBoq)]);
    } else if (status === 403 || status === 409 || status === 422) {
        showBar(dialog, 'failure', [`Not saved. ${data?.message ?? 'The server did not accept this change.'}`]);
    } else {
        showBar(dialog, 'failure', [status === 0 ? 'Not saved: no connection.' : 'Not saved: the server could not finish.', 'Press Save again. The item is never added twice.']);
    }
}

// ---------------------------------------------------------------- one drawer with its form

const isTyped = (dialog, form) => dialog.open && startedWith.has(dialog) && typed(form) !== startedWith.get(dialog);
const canBeSeen = box => (box.checkVisibility ? box.checkVisibility() : box.getClientRects().length > 0);

/** Closes the drawer now, or asks first when something typed would be lost. */
function leave(dialog, form, then = () => dialog.close()) {
    const go = () => {
        startedWith.delete(dialog);
        hideBar(dialog);
        then();
    };
    if (!isTyped(dialog, form)) {
        go();
        return;
    }
    const typingIn = dialog.contains(document.activeElement) ? document.activeElement : form.elements.namedItem('name');
    const keep = button('Keep editing', () => {
        hideBar(dialog, 'leave');
        typingIn.focus({ preventScroll: true });
    });
    keep.dataset.boqKeepEditing = '';
    showBar(dialog, 'leave', ['Discard what you typed?', 'This item is not saved yet.'], [button('Discard', go), keep]);
    keep.focus();
}

/** An address that opens the drawer goes back to the BOQ's own, so a refresh shows the BOQ. */
function restoreAddress(form) {
    const address = new URL(window.location.href);
    if (ITEM_ADDRESS.test(address.pathname) || address.searchParams.has('add_item_group')) {
        history.replaceState(history.state, '', form.dataset.boqUrl);
    }
}

/** Puts another drawer in the place of a closed one, which leaves once it has slid out. */
function replaceClosed(dialog, next) {
    for (const node of [dialog, ...dialog.querySelectorAll('[id]')]) node.removeAttribute('id');
    if (next) dialog.after(next);
    setTimeout(() => dialog.remove(), EXIT_MS);
}

function bindDrawer(dialog, form) {
    bindings.get(dialog)?.abort();
    const binding = new AbortController();
    const { signal } = binding;
    bindings.set(dialog, binding);
    page.signal.addEventListener('abort', () => binding.abort(), { once: true });
    // The Add drawer is used again after it is closed, so an untouched copy replaces one that was typed in.
    const untouched = form.dataset.boqItemEditor === 'add' ? dialog.cloneNode(true) : null;
    form.noValidate = true;
    initializeItemEditor(form, signal);

    let start = null;
    const remember = () => {
        start = typed(form);
        startedWith.set(dialog, start);
    };
    const opened = new MutationObserver(() => { if (dialog.open) remember(); });
    opened.observe(dialog, { attributes: true, attributeFilter: ['open'] });
    signal.addEventListener('abort', () => opened.disconnect(), { once: true });
    if (dialog.open) remember();
    window.addEventListener('beforeunload', event => {
        if (dialog.isConnected && !form.dataset.panelSubmitting && isTyped(dialog, form)) event.preventDefault();
    }, { signal });

    dialog.addEventListener('cancel', event => {
        if (event.target !== dialog || !isTyped(dialog, form)) return;
        event.preventDefault();
        leave(dialog, form);
    }, { signal });
    // Escape counts wherever the focus is, also after a click on an empty part of the form.
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !isTyped(dialog, form)) return;
        event.preventDefault();
        const bar = dialog.querySelector('[data-boq-item-bar]');
        if (!bar.hidden && bar.dataset.kind === 'leave') bar.querySelector('[data-boq-keep-editing]').click();
        else leave(dialog, form);
    }, { capture: true, signal });
    dialog.addEventListener('keydown', event => {
        // Enter goes to the next box, as in a sheet. Only the Save buttons save.
        const input = event.target;
        if (event.key !== 'Enter' || !(input instanceof HTMLInputElement) || input.closest('[data-ai-autofill]') || input.type === 'file') return;
        event.preventDefault();
        const boxes = [...form.querySelectorAll('input:not([type="hidden"], [type="file"]), select, textarea')]
            .filter(box => !box.disabled && canBeSeen(box) && !box.closest('[data-ai-autofill]'));
        const next = boxes[boxes.indexOf(input) + 1] ?? dialog.querySelector('.drawer-footer .button-primary');
        next.focus();
        if (next instanceof HTMLInputElement && !['checkbox', 'radio'].includes(next.type)) next.select();
    }, { signal });
    dialog.addEventListener('click', event => {
        const closing = event.target.closest('[data-dialog-close]');
        const link = event.target.closest('a[href]');
        if (closing) {
            event.stopPropagation();
            leave(dialog, form);
        } else if (link && !link.target && !event.ctrlKey && !event.metaKey && !event.shiftKey && isTyped(dialog, form)) {
            event.preventDefault();
            event.stopPropagation();
            leave(dialog, form, () => link.click());
        }
    }, { capture: true, signal });
    dialog.addEventListener('close', () => {
        if (!dialog.isConnected) return;
        restoreAddress(form);
        if (untouched && typed(form) !== start) {
            untouched.removeAttribute('open');
            untouched.removeAttribute('data-initial-dialog');
            untouched.querySelector('[name="revision"]').value = form.elements.namedItem('revision').value;
            binding.abort();
            replaceClosed(dialog, untouched);
            bindDrawer(untouched, formOf(untouched));
        }
    }, { signal });

    let submitter = null;
    form.addEventListener('submit', event => {
        submitter = event.submitter;
        if (form.pictureReady) {
            // The picture is still being made smaller; the save follows by itself.
            event.preventDefault();
            void form.pictureReady.then(() => form.requestSubmit(submitter));
            return;
        }
        const problems = emptyFields(form);
        if (problems.length) {
            event.preventDefault();
            showProblems(dialog, form, problems);
            return;
        }
        clearProblems(form);
        hideBar(dialog);
        if (submitter && !submitter.dataset.boqLabel) {
            submitter.dataset.boqLabel = submitter.textContent.trim();
            submitter.lastChild.textContent = 'Saving…';
        }
    });
    form.addEventListener('panel:submit-failed', event => {
        if (submitter?.dataset.boqLabel) {
            submitter.lastChild.textContent = submitter.dataset.boqLabel;
            delete submitter.dataset.boqLabel;
        }
        void explainFailure(dialog, form, { ...event.detail, submitter });
    });
    form.addEventListener('input', ({ target }) => {
        if (target.dataset?.boqProblem === undefined) return;
        target.removeAttribute('aria-invalid');
        delete target.dataset.boqProblem;
        (target.closest('.field') ?? target.parentElement).querySelector('.boq-field-problem')?.remove();
    });
}

// ---------------------------------------------------------------- opening

function fillDrawer(dialog, markup) {
    const next = new DOMParser().parseFromString(markup, 'text/html').querySelector('dialog');
    if (!next || !formOf(next)) throw new Error('Unexpected drawer');
    for (const { name, value } of [...next.attributes]) {
        if (!['open', 'data-initial-dialog'].includes(name)) dialog.setAttribute(name, value);
    }
    dialog.removeAttribute('aria-busy');
    dialog.removeAttribute('aria-label');
    dialog.replaceChildren(...[...next.childNodes].map(node => document.importNode(node, true)));
    bindDrawer(dialog, formOf(dialog));
    // On a phone the keyboard stays away until a box is tapped.
    const first = window.matchMedia('(pointer: fine)').matches ? '[name="name"]' : '.drawer-heading button';
    dialog.querySelector(first).focus({ preventScroll: true });
}

function waitingDrawer() {
    const dialog = element('dialog', 'drawer sales-form-drawer boq-item-editor');
    dialog.id = 'boq-item';
    dialog.setAttribute('closedby', 'any');
    dialog.setAttribute('aria-busy', 'true');
    dialog.setAttribute('aria-label', 'BOQ item');
    return dialog;
}

function showWaiting(dialog, message, actions = []) {
    const content = element('div', 'drawer-content');
    const heading = element('header', 'drawer-heading');
    const close = button('Close', () => dialog.close());
    heading.append(element('h2', '', 'BOQ item'), close);
    const body = element('div', 'drawer-body stack');
    const text = element('p', 'muted', message);
    text.setAttribute('role', 'status');
    body.append(text, ...actions);
    content.append(heading, body);
    dialog.replaceChildren(content);
}

let opening = null;

/** Opens the form of one line, or of a new item, over the BOQ page. The address of the page does not change. */
export async function openItemDrawer(url) {
    opening?.abort();
    const request = new AbortController();
    opening = request;
    const current = drawerNow();
    let dialog = current;
    if (parked?.standIn !== current && formOf(current)?.dataset.boqItemEditor === 'add') {
        const standIn = waitingDrawer();
        dialog = standIn;
        parked = { home: current, standIn };
        current.replaceWith(standIn);
        standIn.addEventListener('close', () => {
            if (parked?.standIn !== standIn || !standIn.isConnected) return;
            replaceClosed(standIn, parked.home);
            parked = null;
        });
    } else if (!current) {
        dialog = waitingDrawer();
        document.querySelector('main [data-panel-body]').append(dialog);
    }
    startedWith.delete(dialog);
    bindings.get(dialog)?.abort();
    showWaiting(dialog, 'Loading the item…');
    dialog.addEventListener('close', () => request.abort(), { once: true });
    if (!dialog.open) dialog.showModal();
    try {
        // A price typed in the table a moment ago is saved first, so the form shows it.
        await pricesSaved();
        const response = await fetch(url, { headers: { Accept: 'text/html', 'X-Panel-Errors': 'json' }, cache: 'no-store', signal: request.signal });
        if (request.signal.aborted) return;
        if (response.status === 401 || (response.redirected && new URL(response.url).pathname.endsWith('/login'))) {
            window.location.assign(window.location.href);
            return;
        }
        if (!response.ok) {
            const { message } = await response.json().catch(() => ({}));
            showWaiting(dialog, message || 'This item could not be opened.', [button('Load the BOQ again', () => window.location.reload())]);
            return;
        }
        fillDrawer(dialog, await response.text());
    } catch (error) {
        if (error?.name === 'AbortError' || request.signal.aborted) return;
        showWaiting(dialog, 'No connection. The item could not be opened.', [button('Try again', () => { void openItemDrawer(url); }, true)]);
    } finally {
        if (opening === request) opening = null;
    }
}

/** Binds the item drawer that came with the page. */
export function initializeItemDrawer(signal) {
    page.abort();
    page = new AbortController();
    signal?.addEventListener('abort', () => page.abort(), { once: true });
    parked = null;
    const dialog = drawerNow();
    const form = formOf(dialog);
    if (form) bindDrawer(dialog, form);
}
