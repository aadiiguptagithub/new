function backdropDialog(event) {
    const dialog = event.target;
    if (!(dialog instanceof HTMLDialogElement) || !dialog.matches('.drawer[open]')) return null;

    // Backdrop events are retargeted to the dialog. Exclude its own border and empty space.
    const { left, top, right, bottom } = dialog.getBoundingClientRect();
    const outside = event.clientX < left || event.clientX >= right || event.clientY < top || event.clientY >= bottom;
    return outside ? dialog : null;
}

export function initializeDrawerDismissal() {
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
