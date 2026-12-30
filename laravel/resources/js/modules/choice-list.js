// In a side drawer a short dropdown shows its choices at once, as radio buttons. The native <select> stays in the form:
// its name, its value, its "required" rule and its change events are what they were, so no form and no script that uses
// it has to know. A longer list stays a dropdown, and data-native keeps any single one as it is.

import { titleOf } from './select-menu';

const MOST_CHOICES = 10;
const MOST_LETTERS = 340;
const LEFT_ALONE = '[multiple], [size], [data-native], table select, form[data-drawer-filter] select, [data-field-builder-rows] select, .directory-pager select';
const PROMPT = /^\s*(select|choose|pick|—|--)/i;

const drawn = new WeakMap();

const isPrompt = (select, option) => option.value === '' && (select.required || PROMPT.test(option.label));
const choicesOf = select => [...select.options].filter(option => !option.hidden && !isPrompt(select, option));

function fits(select, choices) {
    return choices.length > 1 && choices.length <= MOST_CHOICES && !select.querySelector('optgroup')
        && choices.reduce((sum, option) => sum + option.label.length, 0) <= MOST_LETTERS;
}

function choose(select, option) {
    if (option.selected) {
        // A second click takes an optional answer back.
        const none = select.required ? null : [...select.options].find(entry => entry.value === '');
        if (!none || none === option) return;
        none.selected = true;
    } else {
        option.selected = true;
    }
    select.dispatchEvent(new Event('input', { bubbles: true }));
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

function radio(select, option) {
    const button = document.createElement('button');
    const dot = document.createElement('span');
    const words = document.createElement('span');
    button.type = 'button';
    button.className = 'choice';
    button.setAttribute('role', 'radio');
    dot.className = 'choice-dot';
    words.textContent = option.label.trim();
    button.append(dot, words);
    button.addEventListener('click', event => {
        event.preventDefault();
        choose(select, option);
    });

    return button;
}

/** Shows the choices of one dropdown, and keeps the two the same whoever changes either of them. */
function drawChoices(select) {
    const list = document.createElement('div');
    const field = select.parentElement;
    let signature = '';
    let entries = [];

    list.className = 'choice-list';
    list.setAttribute('role', 'radiogroup');
    list.setAttribute('aria-label', titleOf(select) || 'Choices');
    select.after(list);

    const draw = () => {
        const choices = choicesOf(select);
        const shown = fits(select, choices);
        select.classList.toggle('is-choices', shown);
        select.tabIndex = shown ? -1 : 0;
        select.toggleAttribute('aria-hidden', shown);
        if (shown) select.setAttribute('aria-hidden', 'true');
        list.hidden = !shown;
        field.classList.toggle('has-choices', shown);
        field.classList.toggle('has-many-choices', shown && (choices.length > 3 || choices.reduce((sum, option) => sum + option.label.length, 0) > 34));
        if (!shown) return;

        const now = JSON.stringify(choices.map(option => [option.value, option.label]));
        if (now !== signature || entries.some(entry => !entry.option.isConnected)) {
            signature = now;
            entries = choices.map(option => ({ option, node: radio(select, option) }));
            list.replaceChildren(...entries.map(entry => entry.node));
        }
        const chosen = entries.find(entry => entry.option.selected && !entry.option.disabled);
        const stop = chosen ?? entries.find(entry => !entry.option.disabled);
        entries.forEach(entry => {
            entry.node.setAttribute('aria-checked', String(entry.option.selected));
            entry.node.disabled = select.disabled || entry.option.disabled;
            entry.node.tabIndex = entry === stop ? 0 : -1;
        });
        list.classList.toggle('is-invalid', select.getAttribute('aria-invalid') === 'true');
    };

    list.addEventListener('keydown', event => {
        const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
        if (!step) return;
        event.preventDefault();
        const open = entries.filter(entry => !entry.node.disabled);
        const next = open[(open.findIndex(entry => entry.node === document.activeElement) + step + open.length) % open.length];
        if (!next.option.selected) choose(select, next.option);
        next.node.focus();
    });
    select.addEventListener('change', draw);
    select.addEventListener('invalid', () => list.classList.add('is-invalid'));
    select.form?.addEventListener('reset', () => setTimeout(draw));
    // Scripts that fill a form set the value without an event.
    ['value', 'selectedIndex'].forEach(name => {
        const native = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, name);
        Object.defineProperty(select, name, {
            configurable: true,
            get() { return native.get.call(this); },
            set(next) { native.set.call(this, next); draw(); },
        });
    });

    drawn.set(select, draw);
    draw();
}

function drawAll(drawer) {
    drawer.querySelectorAll('select').forEach(select => {
        const draw = drawn.get(select);
        if (draw) return void draw();
        if (select.matches(LEFT_ALONE)) return undefined;
        if (select.classList.contains('is-choices')) {
            // A row copied from one that was already drawn brings buttons nobody listens to.
            select.classList.remove('is-choices');
            if (select.nextElementSibling?.matches('.choice-list')) select.nextElementSibling.remove();
        }
        if (fits(select, choicesOf(select))) drawChoices(select);

        return undefined;
    });
}

/** Rows and forms that arrive while the drawer is open are drawn as well; a closed drawer costs nothing. */
const watcher = new MutationObserver(changes => {
    const touched = changes.filter(({ target }) => !(target.nodeType === 1 && target.closest('.choice-list')));
    new Set(touched.map(({ target }) => (target.nodeType === 1 ? target : target.parentElement)?.closest('dialog.drawer')).filter(Boolean)).forEach(drawAll);
});

function follow() {
    watcher.disconnect();
    document.querySelectorAll('dialog.drawer[open]').forEach(drawer => {
        watcher.observe(drawer, { subtree: true, childList: true, attributes: true, attributeFilter: ['disabled', 'hidden', 'required', 'aria-invalid'] });
        drawAll(drawer);
    });
}

export function initializeChoiceLists() {
    follow();
    new MutationObserver(changes => {
        if (changes.some(({ target }) => target.matches('dialog.drawer'))) follow();
    }).observe(document.body, { subtree: true, attributes: true, attributeFilter: ['open'] });
}
