import { PAGE_SHAPES } from './page-shapes';

/*
 * The grey outline shown while a page loads. It is drawn from the shape of the page that is coming,
 * so nothing appears that the page does not have. After a page was open once, the browser remembers
 * its shape (counts and sizes only, never content); a page opened for the first time uses its line in
 * page-shapes.js, and a page known to neither gets a heading and one plain box.
 *
 * A shape lists the parts of a page from top to bottom, each written "kind:count:height":
 *   head:2:80       heading with 2 buttons       cards:4        number cards
 *   tabs:5          row of tabs or chips         bar:3          row of filters or buttons
 *   table:8:520     table with 8 rows            cols:66+33:400 boxes next to each other, widths in %
 *   form:6:380      box with 6 fields            panel:1:240    any other box
 */

const STORE = `atelier:page-shapes:${document.body.dataset.panel}`;
const STORED_PAGES = 80;
const UNKNOWN_PAGE = 'head:0 panel:1:320';
const UNKNOWN_SECTION = 'panel:1:320';
const MOST_PARTS = 8;
const TALLEST = 900;

const LEFT_OUT = 'dialog, template, script, .sr-only, [hidden], [popover], .floating-panel';
const FIELDS = 'select, textarea, input:not([type=hidden], [type=checkbox], [type=radio], .dtp-native), .dtp-trigger';
const ACTIONS = 'a, button, summary, label';

const isShown = (el) => el instanceof HTMLElement && !el.matches(LEFT_OUT) && el.offsetHeight > 10 && el.offsetWidth > 40;
const shownIn = (el, selector) => [...el.querySelectorAll(selector)].filter(isShown).length;
const between = (low, value, high) => Math.max(low, Math.min(value, high));

function isBox(el) {
    const look = getComputedStyle(el);
    return look.borderTopWidth !== '0px' || look.boxShadow !== 'none' || !['rgba(0, 0, 0, 0)', 'transparent'].includes(look.backgroundColor);
}

/** Children that stand next to each other, row by row. */
function rowsOf(children) {
    const rows = [];
    for (const child of children) {
        const { top, bottom } = child.getBoundingClientRect();
        const row = rows.at(-1);
        if (row && top < row.bottom - 8) {
            row.items.push(child);
            row.bottom = Math.max(row.bottom, bottom);
        } else {
            rows.push({ items: [child], top, bottom });
        }
    }
    return rows;
}

function shapeOf(elements) {
    const shown = elements.filter(isShown);
    if (!shown.length) return '';
    const pageTop = shown[0].getBoundingClientRect().top;
    const parts = [];
    const add = (kind, count, height) => parts.push(height ? `${kind}:${count}:${between(24, Math.round(height), TALLEST)}` : `${kind}:${count}`);

    const visit = (el) => {
        const { top, height, width } = el.getBoundingClientRect();
        // What starts below the screen is not seen while loading.
        if (parts.length >= MOST_PARTS || top - pageTop > window.innerHeight) return;
        if (el.matches('.kpi-cards')) return add('cards', [...el.children].filter(isShown).length);
        if (el.matches('.page-heading') || (height < 170 && el.querySelector('h1'))) {
            return add('head', between(0, shownIn(el, 'a.button, button'), 3), height);
        }
        const hasTable = el.matches('table') || shownIn(el, 'table') > 0;
        if (!hasTable && height < 120) {
            const fields = shownIn(el, FIELDS);
            const actions = shownIn(el, ACTIONS);
            if (fields) return add('bar', between(1, fields, 6));
            if (actions > 1) return add('tabs', between(2, actions, 8));
            return add('panel', 0, height);
        }
        const children = [...el.children].filter(isShown);
        // A box is drawn as one box, unless it only wraps a whole page: number cards, a title, or a table and much more.
        const isWhole = !children.length || el.matches('table') || (isBox(el) && !el.querySelector('.kpi-cards, h1')
            && !(hasTable && height > 500 && el.querySelector('table').offsetHeight < height * 0.4));
        const rows = rowsOf(children);
        const sideBySide = rows.some((row) => row.items.length > 1 && row.bottom - row.top > 90);
        if (sideBySide && !(isWhole && hasTable)) {
            for (const row of rows) {
                if (parts.length >= MOST_PARTS || row.top - pageTop > window.innerHeight) return;
                if (row.items.length === 1) visit(row.items[0]);
                else add('cols', row.items.slice(0, 6).map((item) => Math.round(item.offsetWidth / width * 100)).join('+'), row.bottom - row.top);
            }
            return;
        }
        if (isWhole && hasTable) {
            return add('table', between(1, el.querySelectorAll('tbody tr').length, 12), height);
        }
        if (isWhole) {
            const fields = shownIn(el, FIELDS);
            return fields > 2 ? add('form', between(3, fields, 10), height) : add('panel', 1, height);
        }
        children.forEach(visit);
    };

    shown.forEach(visit);
    return parts.join(' ');
}

/** The page a shape belongs to: every lead shares one, written with a star in place of the lead's name. */
export function shapeKey(url) {
    const path = new URL(url, window.location.origin).pathname.replace(/^\/(app|saas-admin)(?=\/|$)/, '').replace(/\/+$/, '') || '/';
    const known = PAGE_SHAPES[document.body.dataset.panel] ?? {};
    if (path in known) return path;
    const parts = path.split('/');
    const pattern = Object.keys(known).find((key) => {
        const keyParts = key.split('/');
        return keyParts.length === parts.length && keyParts.every((part, index) => part === '*' || part === parts[index]);
    });
    // Names and references of records are not kept.
    return pattern ?? parts.slice(0, 2).concat(parts.length > 2 ? '*' : []).join('/');
}

const sectionKey = (key) => `${key} below tabs`;
const release = () => document.querySelector('main#main')?.dataset.assetVersion ?? '';

/** What this browser has learned. A new release may look different, so it starts again from there. */
function learnedShapes() {
    try {
        const stored = JSON.parse(localStorage.getItem(STORE));
        return stored?.release === release() ? stored.pages : {};
    } catch {
        return {};
    }
}

/** Keeps the shape of the page on screen for the next time it loads, and that of its section below a row of tabs. */
export function rememberShape(body, url) {
    const key = shapeKey(url);
    keepShape(key, shapeOf([...body.children]));
    const tabs = body.querySelector('[data-page-tabs]');
    if (!tabs) return;
    const parts = [...tabs.parentElement.children];
    keepShape(sectionKey(key), shapeOf(parts.slice(parts.indexOf(tabs) + 1)));
}

function keepShape(key, shape) {
    if (!shape) return;
    const { [key]: known, ...others } = learnedShapes();
    // A page with number cards at one time and none at another (Quotations, before a lead is chosen) is drawn without.
    if (known && known.includes('cards:') !== shape.includes('cards:')) shape = shape.replace(/cards:\d+ ?/g, '').trim();
    if (known === shape) return;
    const pages = { ...Object.fromEntries(Object.entries(others).slice(1 - STORED_PAGES)), [key]: shape };
    try {
        localStorage.setItem(STORE, JSON.stringify({ release: release(), pages }));
    } catch {
        // Without browser storage the shapes of page-shapes.js are used.
    }
}

const part = (className, children = []) => {
    const el = document.createElement('div');
    el.className = className;
    el.append(...children);
    return el;
};
// A tall box gets more lines, so it does not look empty.
const linesFor = (height) => between(3, Math.round(height / 60), 9);
const bars = (count, className = 'sk-bar') => Array.from({ length: count }, () => part(className));

const DRAWN = {
    head: (count) => part('sk-head', [part('sk-copy', [part('sk-bar sk-title'), part('sk-bar sk-sub')]), part('sk-row', bars(Number(count), 'sk-pill'))]),
    cards: (count) => part('kpi-cards', Array.from({ length: Number(count) }, () => part('kpi-card sk-card', [part('sk-bar sk-sm'), part('sk-bar sk-lg'), part('sk-bar sk-md')]))),
    tabs: (count) => part('sk-row', bars(Number(count), 'sk-tab')),
    bar: (count) => part('sk-row', bars(Number(count), 'sk-field')),
    table: (count) => part('card sk-box sk-table', [part('sk-bar sk-name'), ...bars(Number(count))]),
    form: (count) => part('card sk-box sk-form', [part('sk-bar sk-name'), ...bars(Number(count), 'sk-field')]),
    panel: (count, height) => (Number(count) ? part('card sk-box', [part('sk-bar sk-name'), ...bars(linesFor(height))]) : part('sk-bar')),
    cols: (widths, height) => part('sk-cols', widths.split('+').map((share) => {
        const box = part('card sk-box', [part('sk-bar sk-name'), ...bars(linesFor(height))]);
        box.style.flexGrow = share;
        box.style.flexBasis = `${share * 0.9}%`;
        return box;
    })),
};

export function drawSkeleton(target, url, { belowTabs = false } = {}) {
    const key = shapeKey(url);
    const known = PAGE_SHAPES[document.body.dataset.panel]?.[key];
    const shape = belowTabs
        ? learnedShapes()[sectionKey(key)] ?? (known?.split(/tabs:\S+ /).at(-1) || UNKNOWN_SECTION)
        : learnedShapes()[key] ?? known ?? UNKNOWN_PAGE;
    target.replaceChildren(...shape.split(' ').map((entry) => {
        const [kind, count, height] = entry.split(':');
        const drawn = (DRAWN[kind] ?? DRAWN.panel)(count, Number(height ?? 0));
        if (height) drawn.style.height = `${height}px`;
        return drawn;
    }));
}
