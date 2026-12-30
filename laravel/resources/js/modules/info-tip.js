// The small "i" beside a word: hover, focus or tap shows its text in a dark bubble.
//
// The whole page shares one bubble. It is a popover, so no card or table cuts it off and nothing on the page moves.

const TIP = '.info-tip, .sv-info-button';
const GAP = 8;
const EDGE = 8;

let bubble = null;
let current = null;

function textOf(tip) {
    const id = tip.getAttribute('aria-describedby');
    const help = (id && document.getElementById(id)) || tip.parentElement?.querySelector('.sv-info-tooltip');

    return (help?.textContent || tip.getAttribute('aria-label') || '').trim();
}

function place() {
    if (!current?.isConnected || !current.getClientRects().length) return hide();
    const mark = current.getBoundingClientRect();
    const { offsetWidth: width, offsetHeight: height } = bubble;
    const middle = mark.left + mark.width / 2;
    const left = Math.min(Math.max(EDGE, middle - width / 2), window.innerWidth - width - EDGE);
    const below = mark.top - height - GAP < EDGE;
    bubble.classList.toggle('is-below', below);
    bubble.style.left = `${left}px`;
    bubble.style.top = `${below ? mark.bottom + GAP : mark.top - height - GAP}px`;
    bubble.style.setProperty('--arrow', `${middle - left}px`);
}

function show(tip) {
    const text = textOf(tip);
    if (!text || tip === current) return;
    if (!bubble?.isConnected) {
        bubble = document.createElement('div');
        bubble.className = 'info-bubble';
        bubble.setAttribute('popover', 'manual');
        bubble.setAttribute('aria-hidden', 'true');
        document.body.append(bubble);
    }
    current = tip;
    bubble.textContent = text;
    // Opened again, it lies above a dialog that opened in the meantime.
    if (bubble.matches(':popover-open')) bubble.hidePopover();
    bubble.showPopover();
    place();
}

function hide() {
    current = null;
    if (bubble?.matches(':popover-open')) bubble.hidePopover();
}

export function initializeInfoTips() {
    if (!('showPopover' in HTMLElement.prototype)) return;
    const over = (event) => {
        const tip = event.target.closest?.(TIP);
        if (tip) show(tip);
        else if (current && document.activeElement !== current) hide();
    };
    document.addEventListener('pointerover', over);
    document.addEventListener('focusin', over);
    document.addEventListener('focusout', hide);
    document.addEventListener('scroll', () => current && place(), { capture: true, passive: true });
    window.addEventListener('resize', hide);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') hide();
    });
    // Inside a label or a folding title a tap on the "i" only explains; it does not move to the field.
    document.addEventListener('click', (event) => {
        const tip = event.target.closest?.(TIP);
        if (!tip) return;
        event.preventDefault();
        show(tip);
    });
}
