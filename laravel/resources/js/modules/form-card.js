// The card with the form of a lead, in the leads list. It is tall and often stands beside the quick icons, so CSS :hover
// alone would lose it on the way. It opens after a moment, so nothing pops up while the pointer passes by, and closes a
// moment after it is left. Only one is open. The keyboard opens it through :focus-visible, in lead-detail.css.
// On a phone there is no hover: a tap on the source opens the same card as a sheet at the bottom of the screen.

import { closeFloating, isFloatingOpen, openFloating, opensAsSheet } from './floating-panel';

const OPEN_AFTER = 140;
const CLOSE_AFTER = 250;

/** @param {(tipWrap: Element) => void} place puts the card of a source chip where it fits on the screen */
export function initializeFormCards(place) {
    let open = null;
    let gap = 0;
    let timer = 0;

    const show = (tipWrap, wait) => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() => {
            if (open === tipWrap) return;
            open?.classList.remove('is-open');
            open = tipWrap;
            if (!open) return;
            place(open);
            open.classList.add('is-open');
        }, wait);
    };

    document.addEventListener('pointerenter', (event) => {
        if (event.target.matches?.('.ld-form-tip-wrap') && !opensAsSheet()) show(event.target, OPEN_AFTER);
    }, true);

    document.addEventListener('pointerleave', (event) => {
        if (event.pointerType !== 'touch' && event.target.matches?.('.ld-form-tip-wrap')) show(null, CLOSE_AFTER);
    }, true);

    // On its way to the card the pointer may take its time: every step towards it starts the wait again.
    document.addEventListener('pointermove', (event) => {
        if (!open || event.pointerType === 'touch' || open.contains(event.target)) return;
        const card = open.querySelector('.ld-form-card').getBoundingClientRect();
        const now = Math.hypot(
            Math.max(card.left - event.clientX, 0, event.clientX - card.right),
            Math.max(card.top - event.clientY, 0, event.clientY - card.bottom),
        );
        if (now < gap) show(null, CLOSE_AFTER);
        gap = now;
    }, { passive: true });

    document.addEventListener('click', (event) => {
        const source = event.target.closest?.('.ld-form-tip-wrap > button');
        if (!source || !opensAsSheet()) return;
        if (isFloatingOpen(source)) {
            closeFloating({ returnFocus: true });
            return;
        }
        const sheet = source.nextElementSibling.cloneNode(true);
        sheet.className = 'ld-form-card ld-form-sheet';
        sheet.setAttribute('role', 'dialog');
        sheet.tabIndex = -1;
        openFloating(sheet, source);
        sheet.focus({ preventScroll: true });
    });

    // On a tablet the card stays until the next tap beside it.
    document.addEventListener('pointerdown', (event) => {
        if (open && event.pointerType === 'touch' && !event.target.closest('.ld-form-tip-wrap')) show(null, 0);
    });
}
