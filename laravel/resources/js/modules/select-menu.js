// Every dropdown of both panels. The native <select> stays what it is, on the page and in the form: its value, its
// "required" rule and its change events are the browser's own. Only the list it opens is ours, so nothing has to be
// set up per field and a dropdown that arrives later (a new row, a loaded drawer, the next page) simply works.
//
// openOptionList() shows the same list for something that is not a <select>, such as the owner chip of the leads table.

import { closeFloating, isFloatingOpen, openFloating, placeFloating } from './floating-panel';

const SELECT = 'select:not([multiple], [size], [data-native], .is-choices)';
const SEARCH_FROM = 11;
const CHECK = 'm5 12.5 4.5 4.5L19 7.5';

// Fields that hold a state show its colour in front of the name; fields that hold a person show who is set and who is not.
const STATE_FIELD = /status|state|stage/;
const PERSON_FIELD = /assignee|owner|maker|member|visitor|^rep$|^user$/;
const NOBODY = /unassigned|not assigned|nobody/i;
const TONES = {
    green: 'active enabled approved completed paid published sent accepted delivered verified live resolved won converted connected success succeeded available',
    amber: 'pending trial trialing draft scheduled invited in_progress on_hold due past_due grace queued waiting paused processing requested coming_soon submitted',
    rose: 'suspended rejected failed cancelled canceled expired overdue lost blocked disabled declined unpaid deleted',
};
const toneOfState = Object.fromEntries(Object.entries(TONES).flatMap(([tone, words]) => words.split(' ').map(word => [word, tone])));

let lists = 0;

function element(tag, className, text = '') {
    const node = document.createElement(tag);
    node.className = className;
    if (text) node.textContent = text;

    return node;
}

function checkMark() {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('option-check');
    path.setAttribute('d', CHECK);
    svg.append(path);

    return svg;
}

/**
 * Shows a list of options at the anchor.
 *
 * rows: { label, tone?, chosen?, disabled?, group? } in the order they are shown; onPick gets the row that was chosen.
 */
export function openOptionList(anchor, { title = '', rows, onPick }) {
    const id = `options-${++lists}`;
    const panel = element('div', 'option-panel');
    const list = element('div', 'option-list');
    const entries = [];
    let search = null;
    let none = null;
    let active = null;
    let typed = '';
    let typedAt = 0;

    list.id = id;
    list.tabIndex = -1;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', title || 'Options');
    if (title) panel.append(element('div', 'option-title', title));
    if (rows.length >= SEARCH_FROM) {
        search = element('input', 'option-search');
        Object.assign(search, { type: 'search', placeholder: 'Search…', autocomplete: 'off', spellcheck: false });
        Object.entries({ role: 'combobox', 'aria-label': `Search ${title}`.trim(), 'aria-expanded': 'true', 'aria-controls': id, 'aria-autocomplete': 'list' })
            .forEach(([name, value]) => search.setAttribute(name, value));
        none = element('p', 'option-none', 'Nothing found');
        none.hidden = true;
        panel.append(search);
    }

    let group;
    let heading = null;
    rows.forEach((row, index) => {
        if (row.group !== group) {
            group = row.group;
            heading = group ? element('div', 'option-group', group) : null;
            if (heading) list.append(heading);
        }
        const node = element('div', 'option-row');
        node.id = `${id}-${index}`;
        node.setAttribute('role', 'option');
        node.setAttribute('aria-selected', String(Boolean(row.chosen)));
        if (row.disabled) node.setAttribute('aria-disabled', 'true');
        if (row.tone) node.append(element('span', `option-dot is-${row.tone}`));
        node.append(element('span', 'option-label', row.label));
        if (row.chosen) node.append(checkMark());
        list.append(node);
        entries.push({ row, node, heading, words: row.label.toLowerCase() });
    });
    panel.append(list);
    if (none) panel.append(none);

    const holder = () => (search && document.activeElement === search ? search : list);
    const usable = () => entries.filter(({ row, node }) => !row.disabled && !node.hidden);
    const show = (entry, scroll = true) => {
        active?.node.classList.remove('is-active');
        active = entry ?? null;
        active?.node.classList.add('is-active');
        [search, list].forEach(node => (active ? node?.setAttribute('aria-activedescendant', active.node.id) : node?.removeAttribute('aria-activedescendant')));
        if (scroll) active?.node.scrollIntoView({ block: 'nearest' });
    };
    const pick = entry => {
        if (!entry || entry.row.disabled) return;
        closeFloating({ returnFocus: true });
        onPick(entry.row);
    };
    const move = to => {
        const open = usable();
        const at = open.indexOf(active);
        const next = { first: 0, last: open.length - 1, down: Math.min(at + 1, open.length - 1), up: Math.max(at - 1, 0) }[to];
        show(open[next]);
    };

    panel.addEventListener('keydown', event => {
        const step = { ArrowDown: 'down', ArrowUp: 'up', PageDown: 'last', PageUp: 'first' }[event.key]
            ?? (holder() === list ? { Home: 'first', End: 'last' }[event.key] : undefined);
        if (step) {
            event.preventDefault();
            move(step);
        } else if (event.key === 'Enter' || (event.key === ' ' && holder() === list && !typed)) {
            event.preventDefault();
            pick(active);
        } else if (event.key === 'Tab') {
            // The browser moves on from the field itself, as it does with its own list.
            closeFloating({ returnFocus: true });
        } else if (holder() === list && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
            if (search) return void search.focus();
            event.preventDefault();
            typed = Date.now() - typedAt > 700 ? event.key.toLowerCase() : typed + event.key.toLowerCase();
            typedAt = Date.now();
            const open = usable();
            const from = open.indexOf(active) + (typed.length === 1 ? 1 : 0);
            show([...open.slice(from), ...open.slice(0, from)].find(({ words }) => words.startsWith(typed)) ?? active);
        }

        return undefined;
    });
    search?.addEventListener('input', () => {
        const words = search.value.trim().toLowerCase();
        entries.forEach(entry => { entry.node.hidden = !entry.words.includes(words); });
        new Set(entries.map(entry => entry.heading).filter(Boolean))
            .forEach(node => { node.hidden = !entries.some(entry => entry.heading === node && !entry.node.hidden); });
        none.hidden = entries.some(entry => !entry.node.hidden);
        show(usable()[0]);
        placeFloating();
    });
    // Without this the press would take the focus out of the search box.
    list.addEventListener('mousedown', event => event.preventDefault());
    list.addEventListener('click', event => pick(entries.find(({ node }) => node === event.target.closest('.option-row'))));
    list.addEventListener('pointermove', event => {
        const entry = entries.find(({ node }) => node === event.target.closest('.option-row'));
        if (entry && entry !== active && !entry.row.disabled) show(entry, false);
    });

    openFloating(panel, anchor);
    // On a touch screen the keyboard would cover half of the list, so the search waits until it is tapped.
    (search && window.matchMedia('(hover: hover)').matches ? search : list).focus({ preventScroll: true });
    show(entries.find(({ row }) => row.chosen && !row.disabled) ?? usable()[0]);
}

/** The words of the field's label; a label that holds the field also holds its options, which do not count. */
export function titleOf(select) {
    const given = select.dataset.menuTitle ?? select.getAttribute('aria-label');
    if (given) return given;
    const words = [...(select.labels?.[0]?.childNodes ?? [])].filter(node => !node.contains(select)).map(node => node.textContent.trim());

    return (words.find(Boolean) ?? '').replace(/\s*\*$/, '');
}

function toneOf(select, option) {
    if (option.dataset.tone) return option.dataset.tone;
    const field = (select.name || '').replace(/\[|\]/g, '');
    if (PERSON_FIELD.test(field)) return option.value ? 'green' : NOBODY.test(option.label) ? 'rose' : 'slate';
    if (STATE_FIELD.test(field)) return toneOfState[option.value.toLowerCase()] ?? 'slate';

    return '';
}

function openSelect(select) {
    const rows = [...select.options].filter(option => !option.hidden && !option.parentElement.hidden).map(option => ({
        option,
        label: option.label.trim(),
        tone: toneOf(select, option),
        chosen: option.selected,
        disabled: option.disabled || option.parentElement.disabled === true,
        group: option.parentElement instanceof HTMLOptGroupElement ? option.parentElement.label : '',
    }));
    openOptionList(select, {
        title: titleOf(select),
        rows,
        onPick: ({ option }) => {
            if (option.selected) return;
            option.selected = true;
            select.dispatchEvent(new Event('input', { bubbles: true }));
            select.dispatchEvent(new Event('change', { bubbles: true }));
        },
    });
}

const selectAt = event => {
    const select = event.target instanceof Element ? event.target.closest(SELECT) : null;

    return select && !select.matches(':disabled') ? select : null;
};

function toggle(select) {
    if (isFloatingOpen(select)) return closeFloating({ returnFocus: true });
    select.focus({ preventScroll: true });

    return openSelect(select);
}

export function initializeSelectMenus() {
    document.addEventListener('mousedown', event => {
        const select = event.button === 0 ? selectAt(event) : null;
        if (!select) return;
        event.preventDefault();
        toggle(select);
    }, true);

    // A click on the label would make the browser open its own list. The press itself already closes an open one, so
    // window hears it first and remembers it.
    let openBefore = null;
    window.addEventListener('pointerdown', event => {
        const field = event.target instanceof Element ? event.target.closest('label')?.control : null;
        openBefore = field && isFloatingOpen(field) ? field : null;
    }, true);
    document.addEventListener('click', event => {
        const field = event.target instanceof Element && !event.target.closest('select, input, button, a, textarea') ? event.target.closest('label')?.control : null;
        if (!(field instanceof HTMLSelectElement)) return;
        if (field.matches('.is-choices')) {
            event.preventDefault();
            field.nextElementSibling?.querySelector('[tabindex="0"]')?.focus();
        } else if (field.matches(SELECT)) {
            event.preventDefault();
            if (!field.matches(':disabled') && openBefore !== field) toggle(field);
        }
    });

    // On a touch screen the browser opens its own list after the finger is lifted.
    let start = null;
    document.addEventListener('touchstart', event => {
        const { clientX: x, clientY: y } = event.touches[0];
        start = event.touches.length === 1 && selectAt(event) ? { x, y } : null;
    }, { capture: true, passive: true });
    document.addEventListener('touchend', event => {
        const select = start ? selectAt(event) : null;
        const { clientX: x, clientY: y } = event.changedTouches[0];
        if (!select || Math.hypot(x - start.x, y - start.y) > 10) return;
        event.preventDefault();
        toggle(select);
    }, { capture: true, passive: false });

    document.addEventListener('keydown', event => {
        const select = [' ', 'ArrowDown', 'ArrowUp', 'F4'].includes(event.key) && !event.ctrlKey && !event.metaKey ? selectAt(event) : null;
        if (!select) return;
        event.preventDefault();
        toggle(select);
    });
}
