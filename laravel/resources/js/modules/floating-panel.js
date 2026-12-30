// One small panel floating next to the field it belongs to: the option list of a dropdown, the calendar of a date.
//
// It is a popover, so it lies above everything and nothing on the page moves when it opens. Inside an open dialog it
// is placed in that dialog, because the rest of the page cannot be clicked while a dialog is open. On a phone it is a
// sheet at the bottom of the screen. Only one is open at a time.

const GAP = 6;
const EDGE = 8;
const PHONE = '(max-width: 600px)';

let current = null;

/** Whether a panel opened now is a sheet at the bottom of the screen. */
export const opensAsSheet = () => window.matchMedia(PHONE).matches;

function place() {
    const { panel, anchor } = current;
    if (!anchor.isConnected || !anchor.getClientRects().length) return closeFloating();
    const sheet = opensAsSheet();
    panel.classList.toggle('is-sheet', sheet);
    if (sheet) {
        panel.removeAttribute('style');

        return undefined;
    }

    const field = anchor.getBoundingClientRect();
    if (field.bottom < 0 || field.top > window.innerHeight) return closeFloating();
    panel.style.minWidth = `${Math.round(field.width)}px`;
    panel.style.maxHeight = 'none';
    const { offsetWidth: width, offsetHeight: height } = panel;
    const below = window.innerHeight - field.bottom - GAP - EDGE;
    const above = field.top - GAP - EDGE;
    const upwards = height > below && above > below;
    const shown = Math.min(height, upwards ? above : below);
    panel.style.maxHeight = `${Math.floor(Math.max(shown, 160))}px`;
    panel.style.top = `${Math.round(upwards ? field.top - GAP - shown : field.bottom + GAP)}px`;
    panel.style.left = `${Math.round(Math.max(EDGE, Math.min(field.left, window.innerWidth - width - EDGE)))}px`;

    return undefined;
}

let frame = 0;
const follow = event => {
    if (event.type === 'scroll' && current?.panel.contains(event.target)) return;
    cancelAnimationFrame(frame);
    frame = requestAnimationFrame(() => { if (current) place(); });
};

const pressedOutside = event => {
    const { panel, anchor } = current;
    if (panel.contains(event.target) || anchor.contains(event.target)) return;
    // Next to a sheet lies the dimmed page: that tap closes the sheet and does nothing else.
    if (panel.classList.contains('is-sheet')) {
        const swallow = click => { click.preventDefault(); click.stopPropagation(); };
        document.addEventListener('click', swallow, { capture: true, once: true });
        window.setTimeout(() => document.removeEventListener('click', swallow, true), 600);
    }
    closeFloating();
};

const pressedKey = event => {
    if (event.key !== 'Escape') return;
    // Closes this panel only, not the drawer it lies on.
    event.preventDefault();
    event.stopPropagation();
    closeFloating({ returnFocus: true });
};

export const isFloatingOpen = anchor => current?.anchor === anchor;

export function closeFloating({ returnFocus = false } = {}) {
    if (!current) return;
    const { panel, anchor, onClose } = current;
    current = null;
    document.removeEventListener('pointerdown', pressedOutside, true);
    document.removeEventListener('keydown', pressedKey, true);
    window.removeEventListener('scroll', follow, true);
    window.removeEventListener('resize', follow);
    anchor.removeAttribute('data-floating-open');
    if (returnFocus && anchor.isConnected) anchor.focus({ preventScroll: true });
    panel.remove();
    onClose?.();
}

/** Shows the panel at the anchor. onClose runs whichever way it is closed. */
export function openFloating(panel, anchor, onClose) {
    closeFloating();
    current = { panel, anchor, onClose };
    panel.classList.add('floating-panel');
    panel.setAttribute('popover', 'manual');
    (anchor.closest('dialog[open]') ?? document.body).append(panel);
    panel.showPopover?.();
    anchor.setAttribute('data-floating-open', '');
    place();
    document.addEventListener('pointerdown', pressedOutside, true);
    document.addEventListener('keydown', pressedKey, true);
    window.addEventListener('scroll', follow, { capture: true, passive: true });
    window.addEventListener('resize', follow);
}

/** For a panel whose content became taller or shorter while it is open. */
export const placeFloating = () => { if (current) place(); };

// The page was swapped or the dialog was closed under the panel.
document.addEventListener('panel:navigated', () => closeFloating());
document.addEventListener('close', event => { if (current && event.target.contains?.(current.panel)) closeFloating(); }, true);
