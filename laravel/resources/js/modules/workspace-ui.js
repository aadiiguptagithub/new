let globalsBound = false;

export function initializeWorkspaceUiGlobals() {
    if (globalsBound || !document.body.dataset.panel) return;
    globalsBound = true;

    document.addEventListener('input', event => {
        const filterInput = event.target.closest('[data-context-boq-filter]');
        if (!filterInput) return;
        const query = filterInput.value.trim().toLowerCase();
        const container = filterInput.parentElement?.querySelector('[data-context-boq-list]');
        if (!container) return;
        for (const card of container.querySelectorAll('[data-context-boq-item]')) {
            card.hidden = query !== '' && !(card.dataset.contextBoqItem || '').includes(query);
        }
    });

    document.addEventListener('change', event => {
        const clientSelect = event.target.closest('[data-context-client]');
        if (clientSelect) {
            const form = clientSelect.closest('[data-project-context-form]');
            const projectSelect = form?.querySelector('[data-context-project]');
            if (!projectSelect) return;
            const selectedClient = clientSelect.value;
            let firstMatch = '';
            for (const option of projectSelect.options) {
                if (!option.value) continue;
                const match = !selectedClient || option.dataset.client === selectedClient;
                option.hidden = !match;
                if (match && !firstMatch) firstMatch = option.value;
            }
            const currentOption = projectSelect.selectedOptions[0];
            if (!selectedClient) {
                projectSelect.value = '';
            } else if (!currentOption?.value || currentOption.dataset.client !== selectedClient) {
                projectSelect.value = firstMatch;
            }
            return;
        }
        const projectSelect = event.target.closest('[data-context-project]');
        if (projectSelect) {
            const form = projectSelect.closest('[data-project-context-form]');
            const ownerClient = projectSelect.selectedOptions[0]?.dataset.client;
            const cSelect = form?.querySelector('[data-context-client]');
            if (ownerClient && cSelect && cSelect.value !== ownerClient) {
                cSelect.value = ownerClient;
                for (const option of projectSelect.options) {
                    if (option.value) option.hidden = option.dataset.client !== ownerClient;
                }
            }
        }
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented) {
            // The one on top, when a drawer is open over a popup.
            const dialog = document.activeElement?.closest('dialog[open]') ?? [...document.querySelectorAll('dialog[open]')].at(-1);
            if (dialog) {
                event.preventDefault();
                dialog.close();
                return;
            }
        }
        const search = document.querySelector('[data-dialog-open="screen-search"]');
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k' && search) {
            event.preventDefault();
            search.click();
        }
        const account = document.querySelector('[data-workspace-account]');
        if (event.key === 'Escape' && account?.open) {
            account.open = false;
            account.querySelector('summary')?.focus();
        }
        const notify = document.querySelector('[data-topbar-notifications]');
        if (event.key === 'Escape' && notify?.open) {
            notify.open = false;
            notify.querySelector('summary')?.focus();
        }
    });

    document.addEventListener('click', event => {
        const clearFilters = event.target.closest('[data-filter-clear]');
        if (clearFilters?.form) {
            for (const input of clearFilters.form.querySelectorAll('input[type="search"]')) input.value = '';
        }
        const opening = event.target.closest('[data-dialog-open]');
        const parentDialog = opening?.closest('dialog');
        // The visit workspace and a popup of the dashboard stay open under the drawer.
        if (parentDialog && parentDialog.id !== opening.dataset.dialogOpen && !parentDialog.matches('#sv-workspace-modal, .wd-popup')) parentDialog.close();
        const account = document.querySelector('[data-workspace-account]');
        if (account?.open && (!account.contains(event.target) || opening || event.target.closest('.account-menu-popover a[href]'))) {
            const fromAccount = opening && account.contains(opening);
            account.open = false;
            if (fromAccount) account.querySelector('summary')?.focus();
        }
        const notify = document.querySelector('[data-topbar-notifications]');
        if (notify?.open && (!notify.contains(event.target) || opening || event.target.closest('.notify-menu-popover a[href]'))) {
            notify.open = false;
        }
    });
}

export function initializeWorkspaceUi() {
    if (document.body.dataset.panel !== 'workspace') return;
    initializeWorkspaceUiGlobals();

    const customDate = document.querySelector('[data-analytics-custom]');
    if (customDate && !customDate.dataset.analyticsBound) {
        customDate.dataset.analyticsBound = '1';
        customDate.addEventListener('click', () => {
            const period = document.querySelector('#analytics-filter-form select[name="period"]');
            if (period) period.value = 'custom';
        });
    }

    document.querySelectorAll('[data-analytics-chart]').forEach((section) => {
        if (section.dataset.chartBound) return;
        section.dataset.chartBound = '1';
        import('./revenue-chart').then(({ initializeAnalyticsChart }) => initializeAnalyticsChart(section)).catch(() => {
            const plot = section.querySelector('.analytics-chart');
            if (plot) plot.hidden = true;
        });
    });

    document.querySelectorAll('.analytics-export-options').forEach((menu) => {
        if (menu.dataset.exportBound) return;
        menu.dataset.exportBound = '1';
        menu.addEventListener('click', event => {
            if (event.target.closest('a[href]')) menu.hidePopover();
        });
    });

    const analyticsRule = document.querySelector('[data-analytics-rule]');
    if (analyticsRule && !analyticsRule.dataset.analyticsBound) {
        analyticsRule.dataset.analyticsBound = '1';
        analyticsRule.addEventListener('click', () => window.setTimeout(() => document.getElementById('analytics-rule-value')?.focus(), 0));
    }

    document.querySelectorAll('[data-analytics-table-search]').forEach((input) => {
        if (input.dataset.analyticsBound) return;
        input.dataset.analyticsBound = '1';
        const table = document.getElementById(input.dataset.analyticsTableSearch);
        input.addEventListener('input', () => {
            const term = input.value.trim().toLowerCase();
            table?.querySelectorAll('tbody tr').forEach((row) => {
                row.hidden = !row.textContent.toLowerCase().includes(term);
            });
        });
    });

    const printBtn = document.querySelector('[data-quotation-print]');
    if (printBtn && printBtn.dataset.printBound !== '1') {
        printBtn.dataset.printBound = '1';
        printBtn.addEventListener('click', () => window.print());
    }

    const versionPanel = document.querySelector('[data-quote-version-panel]');
    const versionSelect = versionPanel?.querySelector('[data-quote-version-select]');
    if (versionPanel && versionSelect && versionSelect.dataset.versionBound !== '1') {
        versionSelect.dataset.versionBound = '1';
        versionSelect.addEventListener('change', () => {
            const option = versionSelect.selectedOptions[0];
            if (!option) return;
            const itemsEl = versionPanel.querySelector('[data-quote-version-items]');
            const totalEl = versionPanel.querySelector('[data-quote-version-total]');
            const noteEl = versionPanel.querySelector('[data-quote-version-note]');
            const previewLink = versionPanel.querySelector('[data-quote-preview-link]');
            const prepareBtn = versionPanel.querySelector('[data-quote-prepare-btn]');
            if (itemsEl) itemsEl.textContent = option.dataset.items ?? '0';
            if (totalEl) totalEl.textContent = option.dataset.total ?? '—';
            if (noteEl) noteEl.textContent = option.dataset.note ?? '';
            const quoteUrl = option.dataset.quoteUrl ?? '';
            if (previewLink && prepareBtn) {
                if (quoteUrl) {
                    previewLink.href = quoteUrl;
                    previewLink.hidden = false;
                    prepareBtn.hidden = true;
                } else {
                    previewLink.hidden = true;
                    prepareBtn.hidden = false;
                }
            }
        });
    }

    for (const dialog of document.querySelectorAll('dialog.drawer')) {
        if (dialog.querySelector('.drawer-footer')) continue;
        const form = dialog.querySelector('.drawer-body > form');
        if (form?.matches('[data-v61-call-form]')) continue;
        const submit = form?.querySelector('button.button-primary[type="submit"]');
        if (!submit) continue;
        if (!form.id) form.id = `${dialog.id}-primary-form`;
        const footer = document.createElement('footer');
        footer.className = 'drawer-footer';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'button';
        cancel.dataset.dialogClose = '';
        cancel.textContent = 'Cancel';
        submit.setAttribute('form', form.id);
        const row = submit.parentElement;
        footer.append(cancel, submit);
        // A Cancel that sat beside the submit would be left alone in the body: the footer already has one.
        if (row && row !== form && [...row.children].every((el) => el.matches('[data-dialog-close]'))) row.remove();
        dialog.querySelector('.drawer-content').append(footer);
    }
}
