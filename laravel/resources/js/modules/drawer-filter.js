import { loadDrawerFragment } from './panel-navigation';

/** Filters inside a drawer that came from the server: a new choice loads that drawer again, in place. */
export function initializeDrawerFilters() {
    document.addEventListener('change', async (event) => {
        const form = event.target.closest('form[data-drawer-filter]');
        const dialog = form?.closest('dialog');
        if (!dialog) return;
        const url = new URL(form.action);
        url.search = new URLSearchParams([...new FormData(form)].filter(([, value]) => value !== ''));
        await loadDrawerFragment(dialog, { dataset: { drawerUrl: url.href } }, { keepContent: true });
        // The filter was replaced together with the rows: the keyboard stays on it.
        dialog.querySelector(`form[data-drawer-filter] [name="${CSS.escape(event.target.name)}"]`)?.focus({ preventScroll: true });
    });
}
