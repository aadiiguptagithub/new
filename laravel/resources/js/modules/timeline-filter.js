/**
 * Filters the mobile unified lead timeline (All / Calls / Notes) without changing stored data.
 */
export function initializeTimelineFilter() {
    document.addEventListener('click', (event) => {
        const chip = event.target.closest('[data-timeline-filter]');
        if (!chip) return;
        const container = chip.closest('[data-unified-timeline]');
        if (!container) return;
        const mode = chip.getAttribute('data-timeline-filter') || 'all';
        container.querySelectorAll('[data-timeline-filter]').forEach((btn) => {
            btn.classList.toggle('is-active', btn === chip);
            btn.setAttribute('aria-pressed', String(btn === chip));
        });
        container.querySelectorAll('[data-timeline-kind]').forEach((item) => {
            const kind = item.getAttribute('data-timeline-kind');
            item.hidden = mode !== 'all' && kind !== mode;
        });
    });
}
