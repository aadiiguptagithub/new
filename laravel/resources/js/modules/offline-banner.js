/**
 * Displays a slim, non-blocking offline banner when the device loses network access.
 */
export function initializeOfflineBanner() {
    const id = 'mobile-offline-banner';

    const sync = () => {
        let banner = document.getElementById(id);
        if (navigator.onLine) {
            banner?.remove();
            return;
        }
        if (!banner) {
            banner = document.createElement('div');
            banner.id = id;
            banner.className = 'mobile-offline-banner';
            banner.setAttribute('role', 'status');
            banner.setAttribute('aria-live', 'polite');
            banner.textContent = 'You are offline. Changes cannot be saved until you reconnect.';
            document.body.prepend(banner);
        }
    };

    window.addEventListener('online', sync);
    window.addEventListener('offline', sync);
    sync();
}
