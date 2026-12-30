import { icon } from './wa-dom';

const STATUS_MS = 5000;

/**
 * One region for every message. An open dialog lives in the browser's top layer and makes the rest
 * of the page inert, so a message left in the page would sit unseen behind it. The region therefore
 * moves into the open dialog, and back to the page when that dialog closes.
 */
function toastRegion() {
    let region = document.querySelector('[data-toast-root]');
    if (region) return region;
    region = document.createElement('div');
    region.className = 'toast-region';
    region.dataset.toastRoot = '';
    if ('showPopover' in region) region.setAttribute('popover', 'manual');
    region.addEventListener('click', (event) => {
        const button = event.target.closest('[data-toast-close]');
        if (!button) return;
        event.preventDefault();
        removeToast(button.closest('[data-toast]'));
    });
    document.body.append(region);
    return region;
}

function removeToast(toast) {
    const region = toast?.closest('[data-toast-root]');
    toast?.remove();
    if (region && !region.childElementCount && region.matches(':popover-open')) region.hidePopover();
}

export function liftToasts() {
    const region = document.querySelector('[data-toast-root]');
    if (!region?.childElementCount) return;
    const dialog = [...document.querySelectorAll('dialog[open]')].filter((item) => item.matches(':modal')).at(-1);
    const host = dialog ?? document.body;
    if (region.parentElement !== host) {
        host.append(region);
        dialog?.addEventListener('close', () => {
            // A dialog that left with its page takes that page's messages with it: they must not come back on the next page.
            if (region.parentElement !== dialog || !dialog.isConnected) return;
            document.body.append(region);
            liftToasts();
        }, { once: true });
    }
    if (!region.hasAttribute('popover')) return;
    // Shown again, so it is above a dialog that opened after it.
    if (region.matches(':popover-open')) region.hidePopover();
    region.showPopover();
}

export function showToast({ title, text = '', href = '', action = 'Open', duration = STATUS_MS }) {
    const toast = document.createElement('div');
    toast.className = 'toast';
    toast.dataset.toast = 'status';
    toast.setAttribute('role', 'status');
    const copy = document.createElement('span');
    copy.className = 'toast-copy';
    const heading = document.createElement('strong');
    heading.textContent = title;
    copy.append(heading);
    if (text) {
        const detail = document.createElement('span');
        detail.textContent = text;
        copy.append(detail);
    }
    if (href) {
        const link = document.createElement('a');
        link.className = 'toast-link';
        link.href = href;
        link.textContent = action;
        copy.append(link);
    }
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'toast-close';
    close.dataset.toastClose = '';
    close.setAttribute('aria-label', 'Dismiss notification');
    close.append(icon('close'));
    toast.append(copy, close);
    toastRegion().append(toast);
    liftToasts();
    window.setTimeout(() => removeToast(toast), duration);
}

/** Take over the messages the server put in the page. */
export function initializeToasts() {
    // An error message does not time out and belongs to the page it came with: it goes when the next page is shown.
    document.querySelectorAll('[data-toast-root] [data-toast="error"]').forEach(removeToast);
    for (const region of document.querySelectorAll('[data-toast-region]')) {
        for (const toast of region.querySelectorAll('[data-toast]')) {
            toastRegion().append(toast);
            if (toast.dataset.toast === 'status') window.setTimeout(() => removeToast(toast), STATUS_MS);
        }
        region.remove();
    }
    liftToasts();
}
