import { drawSkeleton } from './page-skeleton';

/*
 * A row of tabs whose sections have addresses of their own (data-page-tabs: a lead, a lead in the BOQ module).
 * Choosing one changes only what stands below the row: the tab is marked with the click, and the row and everything
 * above it stay where they are. panel-navigation.js fetches the section, as it does for every page.
 */
const OUTLINE = 'data-page-tabs-outline';
const row = () => document.querySelector('main#main [data-page-tabs]');
const pathOf = (url) => new URL(url, window.location.origin).pathname;

/** The tab of the page on screen that opens this address, if there is one. */
export const tabFor = (url) => [...(row()?.querySelectorAll('a[href]') ?? [])].find((tab) => pathOf(tab.href) === pathOf(url)) ?? null;

const mark = (tab) => {
    const marked = tab.closest('[data-page-tabs]').querySelector('[aria-current]');
    if (marked === tab) return;
    marked?.removeAttribute('aria-current');
    tab.setAttribute('aria-current', 'page');
};

/** Marks the chosen tab before its section is here. */
export function chooseTab(tab) {
    const tabs = tab.closest('[data-page-tabs]');
    if (!tabs.querySelector('[data-tab-shown]')) tabs.querySelector('[aria-current]')?.setAttribute('data-tab-shown', '');
    mark(tab);
}

/** The section did not come: the mark goes back to the one that is still on screen. */
export function restoreTab() {
    const shown = row()?.querySelector('[data-tab-shown]');
    if (shown) mark(shown);
}

export const hasSectionOutline = () => Boolean(row()?.hasAttribute('aria-busy'));

/** The grey outline in the place of the section only. The page keeps its height, so it cannot slide meanwhile. */
export function showSectionOutline(url) {
    const tabs = row();
    if (!tabs) return;
    const body = tabs.closest('[data-panel-body]');
    let outline = body.querySelector(`[${OUTLINE}]`);
    if (!outline) {
        body.style.minHeight = `${body.offsetHeight}px`;
        outline = document.createElement('div');
        outline.className = 'panel-skeleton';
        outline.setAttribute(OUTLINE, '');
        outline.setAttribute('aria-hidden', 'true');
        tabs.after(outline);
        tabs.setAttribute('aria-busy', 'true');
    }
    drawSkeleton(outline, url, { belowTabs: true });
}

export function hideSectionOutline() {
    const tabs = row();
    if (!tabs?.hasAttribute('aria-busy')) return;
    tabs.removeAttribute('aria-busy');
    const body = tabs.closest('[data-panel-body]');
    body.querySelector(`[${OUTLINE}]`)?.remove();
    body.style.minHeight = '';
}

/** Brings the row to the upper half of the screen, under the header, unless it is there already. */
export function showTabs() {
    const top = row().getBoundingClientRect().top;
    const header = document.querySelector('.workspace-header')?.getBoundingClientRect().bottom ?? 0;
    if (top < header || top > window.innerHeight / 2) window.scrollBy({ top: top - header - 16, behavior: 'instant' });
}

/** Where the row stands now, to give to keepTabs() once the new page is in. */
export function tabsPlace() {
    const tabs = row();
    return tabs && { top: tabs.getBoundingClientRect().top, left: tabs.scrollLeft, focused: tabs.contains(document.activeElement) };
}

/** Scrolls to a place, also when the page that came is too short to scroll that far. */
export function holdScroll(top) {
    const missing = top + window.innerHeight - document.documentElement.scrollHeight;
    if (missing > 0) {
        const body = document.querySelector('main#main [data-panel-body]');
        body.style.minHeight = `${body.offsetHeight + missing}px`;
    }
    window.scrollTo({ top, behavior: 'instant' });
}

/** Puts the row of the new page where the old one stood. */
export function keepTabs(place) {
    const tabs = row();
    if (!tabs || !place) return;
    holdScroll(window.scrollY + tabs.getBoundingClientRect().top - place.top);

    const current = tabs.querySelector('[aria-current]');
    if (place.focused) current?.focus({ preventScroll: true });
    // On a phone the row slides sideways: it stays, and the chosen tab is seen in full.
    tabs.scrollLeft = place.left;
    if (current) showInRow(tabs, current);
}

/** Slides the row no further than needed. It rests only where a tab starts (scroll-snap), so it is sent to such a place. */
function showInRow(tabs, tab) {
    const seen = tabs.getBoundingClientRect();
    const padding = Number.parseFloat(getComputedStyle(tabs).scrollPaddingInlineStart) || 0;
    const startOf = (el) => tabs.scrollLeft + el.getBoundingClientRect().left - seen.left - padding;
    const { left, right } = tab.getBoundingClientRect();
    if (left < seen.left) tabs.scrollLeft = startOf(tab);
    else if (right > seen.right) {
        const needed = tabs.scrollLeft + right - seen.right;
        tabs.scrollLeft = [...tabs.children].map(startOf).find((start) => start >= needed) ?? tabs.scrollWidth;
    }
}
