function backdropDialog(event) {
    const dialog = event.target;
    if (!(dialog instanceof HTMLDialogElement) || !dialog.matches('.drawer[open]')) return null;

    // Backdrop events are retargeted to the dialog. Exclude its own border and empty space.
    const { left, top, right, bottom } = dialog.getBoundingClientRect();
    const outside = event.clientX < left || event.clientX >= right || event.clientY < top || event.clientY >= bottom;
    return outside ? dialog : null;
}

function isMobileSheetViewport() {
    return window.matchMedia('(width <= 767px)').matches;
}

/**
 * Push a history entry when a dialog/drawer opens on mobile so the Android
 * back button closes the top-most sheet before navigating away.
 */
function initializeBackButtonSheetClose() {
    const stack = [];
    let closingFromPop = false;

    const watch = (dialog) => {
        if (!(dialog instanceof HTMLDialogElement) || dialog.dataset.backBound === '1') return;
        dialog.dataset.backBound = '1';

        const observer = new MutationObserver(() => {
            if (dialog.open && !stack.includes(dialog)) {
                if (isMobileSheetViewport()) {
                    stack.push(dialog);
                    history.pushState({ atelierSheet: true }, '', location.href);
                }
            } else if (!dialog.open) {
                const idx = stack.indexOf(dialog);
                if (idx !== -1) {
                    stack.splice(idx, 1);
                    if (!closingFromPop && history.state?.atelierSheet) {
                        history.back();
                    }
                }
            }
        });
        observer.observe(dialog, { attributes: true, attributeFilter: ['open'] });
    };

    document.querySelectorAll('dialog').forEach(watch);
    const bodyObserver = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            for (const node of mutation.addedNodes) {
                if (!(node instanceof Element)) continue;
                if (node.matches('dialog')) watch(node);
                node.querySelectorAll?.('dialog').forEach(watch);
            }
        }
    });
    bodyObserver.observe(document.body, { childList: true, subtree: true });

    window.addEventListener('popstate', () => {
        if (stack.length === 0) return;
        const top = stack[stack.length - 1];
        if (top?.open) {
            closingFromPop = true;
            top.close();
            closingFromPop = false;
        }
    });
}

export function initializeDrawerDismissal() {
    initializeBackButtonSheetClose();
    if ('closedBy' in HTMLDialogElement.prototype) return;

    let pressedBackdrop = null;
    document.addEventListener('pointerdown', (event) => {
        pressedBackdrop = event.button === 0 ? backdropDialog(event) : null;
    });
    document.addEventListener('pointercancel', () => { pressedBackdrop = null; });
    document.addEventListener('click', (event) => {
        // The same question a browser with closedby asks, so a form can keep its drawer open.
        if (pressedBackdrop && pressedBackdrop === backdropDialog(event)
            && pressedBackdrop.dispatchEvent(new Event('cancel', { cancelable: true }))) pressedBackdrop.close();
        pressedBackdrop = null;
    });
}
