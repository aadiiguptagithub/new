import { initializeDrawerFilters } from './modules/drawer-filter';
import { initializeDrawerDismissal } from './modules/drawers';
import { initializeBoqTemplateOrder } from './modules/boq-template-order';
import { initializeWorkspaceUi, initializeWorkspaceUiGlobals } from './modules/workspace-ui';
import { initializeManualPayments } from './modules/manual-payments';
import { initializePanelLoading, initializeSidebarScroll, loadDrawerFragment, preparePanelNavigation } from './modules/panel-navigation';
import { initializeToasts, liftToasts } from './modules/toast';
import { initializeNotifications } from './modules/notifications';
import { initializeSupportUpdates } from './modules/support-updates';
import { initializeFilters } from './modules/filters';
import { initializePreview } from './modules/preview';
import { initializeAiAssistant } from './modules/ai-assistant';
import { initializeAuraBot } from './modules/aura-bot';
import { initializeIntegrations } from './modules/integrations';
import { initializeLeadDistribution } from './modules/lead-distribution';
import { initializeLeaderboard } from './modules/leaderboard';
import { initializeRepeatRows } from './modules/repeat-rows';
import { closeFloating, isFloatingOpen } from './modules/floating-panel';
import { initializeFormCards } from './modules/form-card';
import { initializeChoiceLists } from './modules/choice-list';
import { initializePhoneTables } from './modules/phone-tables';
import { initializeSelectMenus, openOptionList } from './modules/select-menu';
import { watchDateTimeFields } from './modules/date-time-picker';
import { initializeInfoTips } from './modules/info-tip';
import { icon } from './modules/wa-dom';
import { initializeVisitBoqAnswer, syncVisitBoqAnswers } from './modules/visit-boq-answer';
import { requestLiveGpsCoords } from './modules/gps';
import { initializeVisitReachCheck } from './modules/visit-reach-check';
import { initializePhotoShrink } from './modules/photo-shrink';
import { initializeVisitLiveTrack } from './modules/visit-live-track';
import { initializeOfflineBanner } from './modules/offline-banner';
import { initializeTimelineFilter } from './modules/timeline-filter';
import { initializeCallDrafts } from './modules/call-draft';

initializeSelectMenus();
initializeChoiceLists();
initializePhoneTables();
initializeVisitBoqAnswer();
initializeVisitReachCheck();
initializePhotoShrink();
initializeVisitLiveTrack();
initializeOfflineBanner();
initializeTimelineFilter();
initializeCallDrafts(loadDrawerFragment);

document.querySelectorAll('.password-eye').forEach((button) => {
    const input = button.previousElementSibling;
    const mask = () => {
        input.type = 'password';
        button.setAttribute('aria-label', 'Show password');
    };

    button.hidden = false;
    button.addEventListener('click', () => {
        if (input.type === 'text') return mask();
        input.type = 'text';
        button.setAttribute('aria-label', 'Hide password');
    });
    input.form.addEventListener('submit', mask);
    input.form.addEventListener('reset', mask);
    window.addEventListener('pagehide', mask);
});

async function copyTextToClipboard(text, anchor) {
    if (window.isSecureContext && navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            // Fall through to execCommand fallback below.
        }
    }
    const helper = document.createElement('textarea');
    helper.value = text;
    helper.setAttribute('readonly', '');
    helper.style.position = 'fixed';
    helper.style.top = '-9999px';
    helper.style.left = '-9999px';
    helper.style.opacity = '0';
    const host = anchor?.closest('dialog[open]') ?? document.body;
    host.append(helper);
    helper.focus({ preventScroll: true });
    helper.select();
    helper.setSelectionRange(0, text.length);
    let copied = false;
    try {
        copied = document.execCommand('copy');
    } catch {
        copied = false;
    }
    helper.remove();
    return copied;
}

let pageAbortController = new AbortController();
let pageReady = false;

function openInitialDialog() {
    const initialDialog = document.querySelector('dialog[data-initial-dialog]');
    if (!initialDialog || initialDialog.dataset.initialOpened === '1') return;
    initialDialog.dataset.initialOpened = '1';
    if (initialDialog.dataset.libraryUrl) {
        const trigger = Array.from(document.querySelectorAll('[data-template-link]')).find(link => link.href === location.href);
        initialDialog.addEventListener('close', () => {
            if (!initialDialog.isConnected) return;
            history.replaceState(history.state, '', initialDialog.dataset.libraryUrl);
            initialDialog.remove();
            (trigger?.isConnected ? trigger : document.querySelector('[data-template-link]'))?.focus({ preventScroll: true });
        });
    }
    initialDialog.removeAttribute('open');
    // The page was drawn with this drawer open already. Sliding in once more would look like a second drawer.
    initialDialog.classList.toggle('drawer-in-place', !pageReady);
    initialDialog.showModal();
    requestAnimationFrame(() => requestAnimationFrame(() => initialDialog.classList.remove('drawer-in-place')));
}

let templateRequest;
document.addEventListener('click', async event => {
    const link = event.target.closest('a[data-template-link]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    if (link.origin !== location.origin || link.pathname !== location.pathname) return;
    event.preventDefault();
    templateRequest?.abort();
    const request = new AbortController();
    templateRequest = request;
    const library = document.querySelector('.email-template-library');
    const previous = link.closest('dialog');
    const source = location.href;
    link.setAttribute('aria-busy', 'true');
    document.querySelector('[data-template-error]')?.remove();
    try {
        const response = await fetch(link.href, {
            headers: { Accept: 'text/html', 'X-Template-Drawer': '1' },
            signal: request.signal,
            cache: 'no-store',
        });
        if (response.redirected && new URL(response.url).pathname.endsWith('/login')) {
            location.assign(response.url);
            return;
        }
        if (!response.ok) throw new Error('Template unavailable');
        const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
        const dialog = parsed.querySelector('dialog#email-template-drawer[data-initial-dialog]');
        if (!dialog) throw new Error('Missing template drawer');
        if (request.signal.aborted || !link.isConnected || !library?.isConnected || source !== location.href || (previous && !previous.open)) return;
        previous?.remove();
        library.after(dialog);
        history.replaceState(history.state, '', link.href);
        openInitialDialog();
    } catch {
        if (request.signal.aborted || !link.isConnected) return;
        const error = document.createElement('p');
        error.className = 'field-error';
        error.dataset.templateError = '';
        error.setAttribute('role', 'alert');
        error.textContent = 'Could not load the template. Please try again.';
        link.after(error);
    } finally {
        if (templateRequest === request) templateRequest = null;
        link.removeAttribute('aria-busy');
    }
});

function syncCatalogueSubcategorySelect(form) {
    const catSelect = form?.querySelector('[data-catalogue-category-select]');
    const subSelect = form?.querySelector('[data-catalogue-subcategory-select]');
    if (!catSelect || !subSelect) return;
    const selectedCategory = catSelect.value;
    for (const opt of subSelect.options) {
        if (!opt.value) continue;
        const match = !selectedCategory || opt.dataset.parentCategory === selectedCategory;
        opt.hidden = !match;
        opt.disabled = !match;
    }
    const activeOpt = subSelect.selectedOptions[0];
    if (activeOpt && activeOpt.value && activeOpt.disabled) {
        subSelect.value = '';
    }
}

function initializeDynamicWidgets() {
    const signal = pageAbortController.signal;
    initializeWorkspaceUi();
    initializeManualPayments();
    initializeToasts();
    initializeSupportUpdates(signal);
    initializeFilters();
    initializePreview();
    initializeIntegrations();
    initializeLeadDistribution();
    initializeRepeatRows();
    initializeLeaderboard(signal);
    openInitialDialog();
    liftToasts();
    initializeNotifications();
    document.querySelectorAll('[data-catalogue-item-form]').forEach(syncCatalogueSubcategorySelect);

    const trendCard = document.querySelector('[data-trend-card]');
    if (trendCard && trendCard.dataset.trendBound !== '1') {
        trendCard.dataset.trendBound = '1';
        const monthEl = trendCard.querySelector('[data-trend-month]');
        const enqEl = trendCard.querySelector('[data-trend-enq]');
        const convEl = trendCard.querySelector('[data-trend-conv]');
        const nodes = [...trendCard.querySelectorAll('[data-trend-point]')];
        const activateNode = (node) => {
            nodes.forEach((n) => n.classList.toggle('is-selected', n === node));
            if (monthEl) monthEl.textContent = node.dataset.month || '';
            if (enqEl) enqEl.textContent = node.dataset.enquiries || '0';
            if (convEl) convEl.textContent = node.dataset.conversions || '0';
        };
        nodes.forEach((node) => {
            node.addEventListener('mouseenter', () => activateNode(node), { signal });
            node.addEventListener('focus', () => activateNode(node), { signal });
        });
    }

    document.querySelectorAll('select[data-auto-submit-select]').forEach((sel) => {
        if (sel.dataset.autoSubmitBound === '1') return;
        sel.dataset.autoSubmitBound = '1';
        sel.addEventListener('change', () => {
            sel.form?.requestSubmit();
        }, { signal });
    });

    const appearanceForm = document.querySelector('[data-appearance-form]');
    if (appearanceForm && appearanceForm.dataset.appearanceBound !== '1') {
        appearanceForm.dataset.appearanceBound = '1';
        const savedTheme = appearanceForm.dataset.savedTheme || document.body.dataset.clientTheme || 'ivory';
        const savedColor = appearanceForm.dataset.savedColor || '';
        const colorInput = appearanceForm.querySelector('[data-custom-color]');
        const colorHex = appearanceForm.querySelector('[data-custom-color-hex]');
        let saving = false;

        // White text sits on the custom colour, so a very light pick is darkened until it is
        // readable (WCAG AA, 4.5:1). The server applies the same rule when the theme is saved.
        const readableColor = hex => {
            let rgb = [1, 3, 5].map(at => parseInt(hex.slice(at, at + 2), 16));
            const contrast = () => {
                const [r, g, b] = rgb.map(channel => {
                    const c = channel / 255;
                    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
                });
                return 1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05);
            };
            for (let step = 0; step < 40 && contrast() < 4.5; step++) rgb = rgb.map(channel => Math.floor(channel * 0.94));
            return `#${rgb.map(channel => channel.toString(16).padStart(2, '0')).join('')}`;
        };
        const showCustomColor = hex => {
            if (!/^#[0-9a-f]{6}$/i.test(hex)) return;
            document.body.style.setProperty('--theme-custom', readableColor(hex.toLowerCase()));
            if (colorHex) colorHex.textContent = hex.toUpperCase();
        };
        const restoreSaved = () => {
            document.body.dataset.clientTheme = savedTheme;
            if (savedColor) showCustomColor(savedColor);
            else document.body.style.removeProperty('--theme-custom');
            if (colorInput && savedColor) colorInput.value = savedColor;
        };

        appearanceForm.addEventListener('change', () => {
            const pickedTheme = appearanceForm.querySelector('input[name="theme"]:checked')?.value;
            if (pickedTheme) document.body.dataset.clientTheme = pickedTheme;
        }, { signal });
        colorInput?.addEventListener('input', () => {
            // Picking a colour also chooses the Custom card.
            const customRadio = appearanceForm.querySelector('input[name="theme"][value="custom"]');
            if (customRadio) customRadio.checked = true;
            document.body.dataset.clientTheme = 'custom';
            showCustomColor(colorInput.value);
        }, { signal });
        appearanceForm.addEventListener('submit', () => {
            saving = true;
        }, { signal });
        appearanceForm.querySelector('[data-appearance-reset]')?.addEventListener('click', () => {
            const themeRadio = appearanceForm.querySelector(`input[name="theme"][value="${CSS.escape(savedTheme)}"]`);
            if (themeRadio) themeRadio.checked = true;
            restoreSaved();
        }, { signal });
        signal.addEventListener('abort', () => {
            if (!saving) restoreSaved();
        }, { once: true });
    }

    syncVisitBoqAnswers(document);
    if (document.querySelector('.boq-builder')) {
        void import('./modules/boq-builder').then(({ initializeBoqBuilder }) => {
            if (!signal.aborted) initializeBoqBuilder(signal);
        });
    }
    if (document.querySelector('[data-wa-page]')) {
        void import('./modules/wa-ui').then(({ initializeWhatsAppUi }) => {
            if (!signal.aborted) initializeWhatsAppUi(signal);
        });
    }
    if (document.querySelector('[data-measurement-form]')) {
        void import('./modules/boq-measurement').then(({ initializeBoqMeasurement }) => {
            if (!signal.aborted) initializeBoqMeasurement();
        });
    }
    if (document.querySelector('[data-form-field-builder]')) {
        void import('./modules/form-field-builder').then(({ initializeFormFieldBuilders }) => {
            if (!signal.aborted) initializeFormFieldBuilders();
        });
    }
    if (document.querySelector('[data-razorpay-checkout]')) {
        void import('./modules/billing-checkout').then(({ initializeBillingCheckout }) => {
            if (!signal.aborted) initializeBillingCheckout();
        });
    }
    const leadQ = document.querySelector('[data-lead-questionnaire]');
    if (leadQ || document.querySelector('[data-v61-call-form]')) {
        void import('./modules/call-questionnaire').then(({ initializeCallQuestionnaire, initializeLeadQuestionnairePreview }) => {
            if (signal.aborted) return;
            initializeCallQuestionnaire(document);
            initializeLeadQuestionnairePreview(leadQ);
        });
    }
    if (document.querySelector('[data-public-quotation]')) {
        void import('./modules/public-quotation').then(({ initializePublicQuotation }) => initializePublicQuotation());
    }
    if (document.querySelector('[data-questionnaire]')) {
        void import('./modules/questionnaire').then(({ initializeQuestionnaire }) => {
            void initializeQuestionnaire();
        });
    }
    if (document.querySelector('[data-recaptcha-v3]')) {
        void import('./modules/login-captcha').then(({ initializeLoginCaptcha }) => initializeLoginCaptcha());
    }

    const revenueChart = document.querySelector('[data-revenue-chart]');
    if (revenueChart && revenueChart.dataset.chartBound !== '1') {
        revenueChart.dataset.chartBound = '1';
        import('./modules/revenue-chart')
            .then(({ initializeRevenueChart }) => initializeRevenueChart(revenueChart))
            .catch(() => {
                revenueChart.querySelector('.platform-revenue-chart').hidden = true;
                revenueChart.querySelector('details').open = true;
            });
    }

    document.querySelectorAll('[data-charges-builder]').forEach((builder) => {
        if (builder.dataset.chargesBound === '1') return;
        builder.dataset.chargesBound = '1';
        const form = builder.closest('form');
        const rows = builder.querySelector('[data-charge-rows]');
        const template = builder.querySelector('[data-charge-row-template]');
        const labelInput = form?.querySelector('[data-charge-summary-label]');
        const totalInput = form?.querySelector('[data-charge-summary-total]');
        if (!rows || !template || !labelInput || !totalInput) return;

        const syncCharges = () => {
            const items = [...rows.querySelectorAll('[data-charge-row]')];
            if (items.length === 0) return;
            let sum = 0;
            const labels = [];
            items.forEach((row) => {
                const label = row.querySelector('[data-charge-item-label]')?.value.trim() ?? '';
                const amt = Number.parseFloat(row.querySelector('[data-charge-item-amount]')?.value ?? '0');
                if (label) labels.push(label);
                if (Number.isFinite(amt) && amt >= 0) sum += amt;
            });
            if (labels.length > 0) labelInput.value = labels.join(' + ').slice(0, 100);
            totalInput.value = sum.toFixed(2);
        };

        builder.querySelector('[data-add-charge-row]')?.addEventListener('click', () => {
            rows.append(template.content.cloneNode(true));
        });

        rows.addEventListener('input', syncCharges);
        rows.addEventListener('click', (event) => {
            const remove = event.target.closest('[data-remove-charge-row]');
            if (!remove) return;
            remove.closest('[data-charge-row]')?.remove();
            syncCharges();
        });
    });

    document.querySelectorAll('[data-installments-builder]').forEach((builder) => {
        if (builder.dataset.installmentsBound === '1') return;
        builder.dataset.installmentsBound = '1';
        const rows = builder.querySelector('[data-installment-rows]');
        const template = builder.querySelector('[data-installment-row-template]');
        const totalBadge = builder.querySelector('[data-installments-total]');
        if (!rows || !template || !totalBadge) return;

        const syncInstallments = () => {
            const items = [...rows.querySelectorAll('[data-installment-row]')];
            let sum = 0;
            let activeCount = 0;
            items.forEach((row, index) => {
                const labelInput = row.querySelector('[data-installment-label]');
                const pctInput = row.querySelector('[data-installment-percent]');
                if (labelInput) labelInput.name = `installments[${index}][label]`;
                if (pctInput) pctInput.name = `installments[${index}][percent]`;
                const label = labelInput?.value.trim() ?? '';
                const pct = Number.parseFloat(pctInput?.value ?? '');
                if (label !== '' || Number.isFinite(pct)) {
                    activeCount++;
                    if (Number.isFinite(pct) && pct > 0) sum += pct;
                }
            });
            if (activeCount === 0) {
                totalBadge.textContent = 'No stages';
                delete totalBadge.dataset.state;
                return;
            }
            const rounded = Math.round(sum * 100) / 100;
            const valid = Math.abs(rounded - 100) <= 0.01;
            totalBadge.textContent = `Total: ${rounded}%`;
            totalBadge.dataset.state = valid ? 'valid' : 'invalid';
        };

        const appendRow = (label = '', percent = '') => {
            if (rows.querySelectorAll('[data-installment-row]').length >= 12) return;
            const frag = template.content.cloneNode(true);
            const labelEl = frag.querySelector('[data-installment-label]');
            const pctEl = frag.querySelector('[data-installment-percent]');
            if (labelEl) labelEl.value = label;
            if (pctEl) pctEl.value = percent;
            rows.append(frag);
            syncInstallments();
        };

        builder.querySelector('[data-add-installment-row]')?.addEventListener('click', () => appendRow());
        builder.querySelector('[data-preset-installments]')?.addEventListener('click', () => {
            rows.replaceChildren();
            [
                ['Booking Advance', '10'],
                ['Material Dispatch & Production', '45'],
                ['On-Site Installation & Joinery', '35'],
                ['Final Handover & Snag Sign-Off', '10'],
            ].forEach(([label, pct]) => appendRow(label, pct));
        });

        rows.addEventListener('input', syncInstallments);
        rows.addEventListener('click', (event) => {
            const remove = event.target.closest('[data-remove-installment-row]');
            if (!remove) return;
            remove.closest('[data-installment-row]')?.remove();
            syncInstallments();
        });
        syncInstallments();
    });

    document.querySelectorAll('[data-terms-builder]').forEach((box) => {
        if (box.dataset.termsBound === '1') return;
        box.dataset.termsBound = '1';
        const textarea = box.querySelector('textarea[name="terms_conditions"]');
        box.querySelector('[data-preset-terms]')?.addEventListener('click', () => {
            if (!textarea) return;
            textarea.value = [
                'All rates are in INR as per approved 2D/3D drawings, selected finishes, and site measurements.',
                'Production and material dispatch start after design sign-off and stage payment realization.',
                'Any extra civil, electrical, or scope additions requested on site will be billed via a revised quotation.',
                'Standard manufacturer warranty applies on hardware, electricals, and engineered boards.',
            ].join('\n');
        });
    });

    if (document.querySelector('[data-ws-studio]')) {
        void import('./modules/widget-preview').then(({ initializeWidgetStudio }) => initializeWidgetStudio());
    }

    document.querySelectorAll('[data-slug-form]').forEach((form) => {
        if (form.dataset.slugBound === '1') return;
        form.dataset.slugBound = '1';
        const nameInput = form.querySelector('input[name="name"]');
        const slugInput = form.querySelector('input[name="slug"], input[name="code"]');
        if (!nameInput || !slugInput) return;
        let touched = slugInput.value.trim() !== '';
        slugInput.addEventListener('input', () => {
            touched = slugInput.value.trim() !== '';
        }, { signal });
        nameInput.addEventListener('input', () => {
            if (touched) return;
            slugInput.value = nameInput.value
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '')
                .slice(0, slugInput.maxLength > 0 ? slugInput.maxLength : 48);
        }, { signal });
    });

    initializeAiAssistant();
}

initializeDrawerDismissal();

initializeDrawerFilters();
initializeWorkspaceUiGlobals();
initializeBoqTemplateOrder();
initializePanelLoading();
initializeSidebarScroll();
initializeAuraBot();
initializeDynamicWidgets();
watchDateTimeFields();
initializeInfoTips();
pageReady = true;

document.addEventListener('panel:navigated', () => {
    pageAbortController.abort();
    pageAbortController = new AbortController();
    initializeDynamicWidgets();
});

document.addEventListener('change', (event) => {
    const master = event.target.closest('[data-select-all]');
    if (master) {
        const formId = master.dataset.selectAll;
        document.querySelectorAll(`input[type="checkbox"][form="${formId}"]`).forEach((box) => {
            box.checked = master.checked;
        });
    }
    const rowBox = event.target.closest('input[type="checkbox"][form]');
    const formId = master?.dataset.selectAll ?? rowBox?.getAttribute('form');
    if (!formId) return;
    const bar = document.querySelector(`[data-bulk-bar="${formId}"]`);
    if (!bar) return;
    const boxes = [...document.querySelectorAll(`input[type="checkbox"][form="${formId}"]`)];
    const checked = boxes.filter((b) => b.checked).length;
    const countEl = bar.querySelector('[data-bulk-count]');
    const submitBtn = bar.querySelector('[data-bulk-submit]');
    const selectAll = document.querySelector(`[data-select-all="${formId}"]`);
    if (selectAll) {
        selectAll.checked = boxes.length > 0 && checked === boxes.length;
        selectAll.indeterminate = checked > 0 && checked < boxes.length;
    }
    if (countEl) {
        countEl.textContent = checked > 0 ? `${checked} ${checked === 1 ? 'form' : 'forms'} selected` : 'Select rows for bulk action';
    }
    if (submitBtn) {
        submitBtn.disabled = checked === 0;
    }
});

const copyButtonState = new WeakMap();

function createGoogleCopyFeedbackIcon(ok) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('class', 'icon copy-check-icon');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const path = document.createElementNS(ns, 'path');
    path.setAttribute('fill', 'currentColor');
    path.setAttribute('stroke', 'none');
    path.setAttribute(
        'd',
        ok
            ? 'M9.55 17.65 4.22 12.32a1 1 0 0 1 1.42-1.42l3.91 3.92 8.81-8.82a1 1 0 0 1 1.42 1.42l-9.52 9.53a1 1 0 0 1-.71.29.99.99 0 0 1-.71-.29Z'
            : 'M12 3a9 9 0 1 0 9 9 9 9 0 0 0-9-9Zm0 13.5a1 1 0 1 1 1-1 1 1 0 0 1-1 1Zm1-4.5a1 1 0 0 1-2 0V8a1 1 0 0 1 2 0Z',
    );
    svg.appendChild(path);
    return svg;
}

document.addEventListener('click', (event) => {
    if (event.target.closest('[data-print-page]')) {
        event.preventDefault();
        window.print();
        return;
    }
    const button = event.target.closest('[data-copy-text]');
    if (!button) return;
    const text = button.getAttribute('data-copy-text') ?? '';
    if (!text) return;
    event.preventDefault();
    const isIconCopy = button.getAttribute('data-copy-icon') === '1';
    let state = copyButtonState.get(button);
    if (!state) {
        state = {
            children: Array.from(button.childNodes, node => node.cloneNode(true)),
            timer: 0,
        };
        copyButtonState.set(button, state);
    }
    if (state.timer) window.clearTimeout(state.timer);
    void copyTextToClipboard(text, button).then((ok) => {
        if (isIconCopy) {
            button.classList.toggle('is-copied', ok);
            button.replaceChildren(createGoogleCopyFeedbackIcon(ok));
        } else {
            button.textContent = ok ? 'Copied!' : 'Copy failed';
        }
        state.timer = window.setTimeout(() => {
            button.classList.remove('is-copied');
            button.replaceChildren(...state.children.map(node => node.cloneNode(true)));
            state.timer = 0;
        }, 1600);
    });
});

function applyQuotationTemplate(picker, templateKey) {
    document.querySelectorAll('.sales-quote-document, .sales-quote-document [data-quote-template]').forEach((paper) => {
        paper.dataset.quoteTemplate = templateKey;
    });
    const select = picker.querySelector('[data-quote-template-select]');
    if (select && select.value !== templateKey) select.value = templateKey;
    picker.querySelectorAll('[data-quote-template-choice]').forEach((btn) => {
        const active = btn.dataset.quoteTemplateChoice === templateKey;
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', String(active));
    });
    const endpoint = picker.dataset.templateEndpoint;
    const csrf = picker.dataset.csrfToken;
    const statusEl = picker.querySelector('[data-quote-template-status]');
    if (endpoint && csrf) {
        if (statusEl) statusEl.textContent = 'Saving design…';
        void fetch(endpoint, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ template: templateKey }),
        }).then((res) => {
            if (statusEl) statusEl.textContent = res.ok ? 'Saved — applies to PDF & client web link' : 'Preview updated';
        }).catch(() => {
            if (statusEl) statusEl.textContent = 'Preview updated';
        });
    }
}

document.addEventListener('click', (event) => {
    const choice = event.target.closest('[data-quote-template-choice]');
    if (!choice) return;
    const templateKey = choice.dataset.quoteTemplateChoice;
    const picker = choice.closest('[data-quote-template-picker]');
    if (!templateKey || !picker) return;
    applyQuotationTemplate(picker, templateKey);
});

document.addEventListener('change', (event) => {
    const crScope = event.target.closest('[data-cr-scope-select]');
    if (crScope && crScope.form) {
        const qSel = crScope.form.querySelector('[data-cr-quote-select]');
        if (qSel) qSel.value = '';
        crScope.form.requestSubmit();
        return;
    }
    const crQuote = event.target.closest('[data-cr-quote-select]');
    if (crQuote && crQuote.form) {
        const sSel = crQuote.form.querySelector('[data-cr-scope-select]');
        if (sSel) sSel.value = '';
        crQuote.form.requestSubmit();
        return;
    }
    const autoSubmit = event.target.closest('[data-auto-submit-select]');
    if (autoSubmit && autoSubmit.form) {
        autoSubmit.form.requestSubmit();
        return;
    }
    const select = event.target.closest('[data-quote-template-select]');
    if (!select) return;
    const picker = select.closest('[data-quote-template-picker]');
    if (!select.value || !picker) return;
    applyQuotationTemplate(picker, select.value);
});

// The × inside a search field empties it; the list then shows everything again.
document.addEventListener('search', (event) => {
    const field = event.target.closest?.('[data-submit-when-cleared]');
    if (field && field.value === '' && field.defaultValue !== '') field.form.requestSubmit();
});

document.addEventListener('submit', (event) => {
    const waForm = event.target.closest('[data-whatsapp-share-form]');
    if (!waForm) return;
    event.preventDefault();
    const statusEl = waForm.querySelector('[data-whatsapp-share-status]');
    const submitBtn = document.querySelector('[data-whatsapp-share-submit]');
    const waWin = window.open('about:blank', '_blank');
    if (submitBtn) submitBtn.disabled = true;
    if (statusEl) {
        statusEl.hidden = false;
        statusEl.textContent = 'Preparing quotation for WhatsApp…';
    }
    void fetch(waForm.action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        body: new FormData(waForm),
    })
        .then(async (res) => {
            const payload = await res.json();
            if (!res.ok) throw new Error(payload.message ?? 'Could not prepare WhatsApp share.');
            if (payload.pdf_download_url) {
                const dl = document.createElement('a');
                dl.href = payload.pdf_download_url;
                dl.download = payload.pdf_filename || 'quotation.pdf';
                document.body.append(dl);
                dl.click();
                dl.remove();
            }
            if (payload.whatsapp_url) {
                if (waWin) waWin.location.href = payload.whatsapp_url;
                else window.open(payload.whatsapp_url, '_blank', 'noopener');
            } else if (waWin) {
                waWin.close();
            }
            waForm.closest('dialog')?.close();
            window.setTimeout(() => window.location.reload(), 650);
        })
        .catch((err) => {
            if (waWin) waWin.close();
            if (statusEl) {
                statusEl.hidden = false;
                statusEl.textContent = err instanceof Error ? err.message : 'Could not prepare WhatsApp share.';
            }
        })
        .finally(() => {
            if (submitBtn) submitBtn.disabled = false;
        });
});

const invitation = document.querySelector('[data-invitation-form]');
if (invitation) {
    // The token arrives in the link's fragment and is taken out of the address at once. A refused password
    // (too short, confirmation mismatch) reloads this page without it, so this tab keeps it until it is
    // closed: the person corrects the password instead of going back to the e-mail for the link.
    const tokenKey = 'invitation-token:' + location.pathname;
    const fromLink = location.hash.slice(1);
    let token = /^[a-f0-9]{64}$/.test(fromLink) ? fromLink : '';
    try {
        if (token) sessionStorage.setItem(tokenKey, token);
        else token = sessionStorage.getItem(tokenKey) || '';
    } catch {
        // No tab storage (private mode): the link still works, only a retry needs the e-mail again.
    }
    if (/^[a-f0-9]{64}$/.test(token)) {
        invitation.elements.invitation_token.value = token;
        history.replaceState(null, '', location.pathname + location.search);
        invitation.querySelector('button[type="submit"]').disabled = false;
        invitation.querySelector('[data-invitation-hint]').hidden = true;
    }
}

function populateSharedDrawer(dialog, trigger) {
    if (!dialog || !trigger) return;

    if (dialog.id === 'quick-remark-drawer') {
        const form = dialog.querySelector('#quick-remark-form');
        if (form && trigger.dataset.remarkAction) {
            form.action = trigger.dataset.remarkAction;
            const textarea = form.querySelector('textarea[name="notes"]');
            if (textarea) textarea.value = '';
            const keyInput = form.querySelector('[data-remark-key]');
            if (keyInput && window.crypto?.randomUUID) {
                keyInput.value = window.crypto.randomUUID();
            }
        }
        const label = dialog.querySelector('[data-remark-lead-label]');
        if (label) {
            label.textContent = trigger.dataset.remarkLead ? `Enquiry: ${trigger.dataset.remarkLead}` : '';
        }
        const openDetails = trigger.closest('details.ld-more-menu');
        if (openDetails) openDetails.open = false;
    }

    if (dialog.id === 'shared-embed-form') {
        const title = trigger.dataset.embedTitle ?? 'Form';
        const url = trigger.dataset.embedUrl ?? '';
        const popupJs = trigger.dataset.embedPopupJs ?? (url ? `${url}/popup.js` : '');
        const formKey = trigger.dataset.embedFormKey ?? '';
        const btnLabel = trigger.dataset.embedButton ?? 'Book Free Consultation';
        const heading = dialog.querySelector('.drawer-heading h2');
        if (heading) heading.textContent = `Website Header Popup · ${title}`;
        const safeBtn = btnLabel.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        const scriptCode = `<script src="${popupJs}" defer></script>`;
        const buttonCode = `<button type="button" data-atelier-popup="${formKey}">${safeBtn}</button>`;

        const scriptEl = dialog.querySelector('[data-shared-embed-script]');
        const scriptCopy = dialog.querySelector('[data-shared-embed-script-copy]');
        if (scriptEl) scriptEl.textContent = scriptCode;
        if (scriptCopy) scriptCopy.setAttribute('data-copy-text', scriptCode);

        const btnEl = dialog.querySelector('[data-shared-embed-button]');
        const btnCopy = dialog.querySelector('[data-shared-embed-button-copy]');
        if (btnEl) btnEl.textContent = buttonCode;
        if (btnCopy) btnCopy.setAttribute('data-copy-text', buttonCode);

        const urlEl = dialog.querySelector('[data-shared-embed-url]');
        const urlCopy = dialog.querySelector('[data-shared-embed-url-copy]');
        if (urlEl) urlEl.textContent = url;
        if (urlCopy) urlCopy.setAttribute('data-copy-text', url);
    }

    if (dialog.id === 'shared-preview-form') {
        const heading = dialog.querySelector('.drawer-heading h2');
        if (heading && trigger.dataset.previewTitle) heading.textContent = trigger.dataset.previewTitle;
        if (trigger.dataset.previewForm) {
            const widget = JSON.parse(trigger.dataset.previewForm);
            void import('./modules/widget-preview').then(({ showFormPreview }) => showFormPreview(dialog, widget));
        }
        const openLink = dialog.querySelector('[data-shared-preview-open]');
        if (openLink) {
            const liveUrl = trigger.dataset.previewUrl || '';
            if (liveUrl) {
                openLink.href = liveUrl;
                openLink.hidden = false;
            } else {
                openLink.hidden = true;
            }
        }
        const fieldsWrap = dialog.querySelector('[data-shared-preview-fields]');
        if (fieldsWrap) {
            let fields = [];
            try {
                fields = JSON.parse(trigger.dataset.previewFields || '[]');
            } catch {
                fields = [];
            }
            const nodes = fields.map((f) => {
                const label = document.createElement('label');
                label.className = 'field';
                label.textContent = `${f.label || 'Field'}${f.required ? ' *' : ''}`;
                if (f.type === 'textarea') {
                    const ta = document.createElement('textarea');
                    ta.rows = 2;
                    ta.placeholder = 'Tell us what you need';
                    ta.disabled = true;
                    label.append(ta);
                } else if (f.type === 'select') {
                    const sel = document.createElement('select');
                    sel.disabled = true;
                    const defOpt = document.createElement('option');
                    defOpt.textContent = f.options?.[0] ?? 'Choose an option';
                    sel.append(defOpt);
                    label.append(sel);
                } else {
                    const inp = document.createElement('input');
                    inp.type = 'text';
                    inp.placeholder = String(f.label || '');
                    inp.disabled = true;
                    label.append(inp);
                }
                return label;
            });
            fieldsWrap.replaceChildren(...nodes);
        }
    }

    if (dialog.id === 'shared-work-reschedule') {
        const heading = dialog.querySelector('.drawer-heading h2');
        if (heading && trigger.dataset.rescheduleTitle) heading.textContent = trigger.dataset.rescheduleTitle;
        const form = dialog.querySelector('#shared-work-reschedule-form');
        if (form && trigger.dataset.rescheduleAction) form.action = trigger.dataset.rescheduleAction;
        const startsInput = dialog.querySelector('#shared-reschedule-starts');
        if (startsInput) startsInput.value = trigger.dataset.rescheduleStarts || '';
        const assigneeSelect = dialog.querySelector('#shared-reschedule-assignee');
        if (assigneeSelect && trigger.dataset.rescheduleAssignee) assigneeSelect.value = trigger.dataset.rescheduleAssignee;
        const locWrap = dialog.querySelector('[data-shared-reschedule-location-wrap]');
        const locInput = dialog.querySelector('#shared-reschedule-location');
        const isVisit = trigger.dataset.rescheduleKind === 'site_visit';
        if (locWrap) locWrap.hidden = !isVisit;
        if (locInput) {
            locInput.required = isVisit;
            locInput.value = trigger.dataset.rescheduleLocation || '';
        }
        const notesInput = dialog.querySelector('#shared-reschedule-notes');
        if (notesInput) notesInput.value = trigger.dataset.rescheduleNotes || '';
    }

    if (dialog.id === 'new-subcategory') {
        const parentSelect = dialog.querySelector('#new-subcategory-parent');
        if (parentSelect && trigger.dataset.presetCategory !== undefined) {
            parentSelect.value = trigger.dataset.presetCategory;
        }
    }

    if (dialog.id === 'member-access-drawer') {
        const form = dialog.querySelector('[data-member-access-form]');
        if (form && trigger.dataset.memberAction) form.action = trigger.dataset.memberAction;
        const nameEl = dialog.querySelector('[data-member-access-name]');
        if (nameEl) nameEl.textContent = trigger.dataset.memberName || '—';
        const roleEl = dialog.querySelector('[data-member-access-role]');
        if (roleEl && trigger.dataset.memberRole) roleEl.value = trigger.dataset.memberRole;
        const statusEl = dialog.querySelector('[data-member-access-status]');
        if (statusEl && trigger.dataset.memberStatus) statusEl.value = trigger.dataset.memberStatus;
    }

    if (dialog.id === 'subscription-action-drawer') {
        const form = dialog.querySelector('[data-sub-action-form]');
        if (form && trigger.dataset.subActionUrl) form.action = trigger.dataset.subActionUrl;
        const revInput = dialog.querySelector('[data-sub-revision-input]');
        if (revInput && trigger.dataset.subRevision) revInput.value = trigger.dataset.subRevision;
        const actInput = dialog.querySelector('[data-sub-action-input]');
        if (actInput && trigger.dataset.subAction) actInput.value = trigger.dataset.subAction;
        const compEl = dialog.querySelector('[data-sub-company-label]');
        if (compEl) compEl.textContent = trigger.dataset.subCompany || '—';
        const planEl = dialog.querySelector('[data-sub-plan-label]');
        if (planEl) planEl.textContent = trigger.dataset.subPlan || '—';
        const actEl = dialog.querySelector('[data-sub-action-label]');
        if (actEl) actEl.textContent = trigger.dataset.subLabel || 'Update access';
        const submitBtn = dialog.querySelector('[data-sub-submit-btn]');
        if (submitBtn) submitBtn.textContent = trigger.dataset.subLabel || 'Confirm update';
    }

    if (dialog.id === 'manual-payment-review-drawer') {
        const form = dialog.querySelector('[data-mp-review-form]');
        if (form && trigger.dataset.mpAction) form.action = trigger.dataset.mpAction;
        const decision = trigger.dataset.mpDecision === 'reject' ? 'reject' : 'approve';
        const decInput = dialog.querySelector('[data-mp-decision-input]');
        if (decInput) decInput.value = decision;
        const setTxt = (sel, val) => {
            const el = dialog.querySelector(sel);
            if (el) el.textContent = val || '—';
        };
        const returnInput = dialog.querySelector('[data-mp-return-input]');
        if (returnInput) returnInput.value = trigger.dataset.mpReturn || '';
        const noteInput = dialog.querySelector('[data-mp-note-input]');
        if (noteInput) {
            noteInput.value = '';
            noteInput.placeholder = decision === 'reject' ? 'e.g. We did not find this transaction ID in our account' : '';
        }
        // What approving does to the days the company already paid for on another plan.
        const change = dialog.querySelector('[data-mp-change]');
        if (change) {
            change.textContent = trigger.dataset.mpChange || '';
            change.hidden = !trigger.dataset.mpChange;
        }
        setTxt('[data-mp-note-label]', decision === 'reject' ? 'Reason shown to the customer' : 'Note for the customer (optional)');
        setTxt('[data-mp-company-label]', trigger.dataset.mpCompany);
        setTxt('[data-mp-ref-label]', trigger.dataset.mpRef);
        setTxt('[data-mp-amount-label]', trigger.dataset.mpAmount);
        setTxt('[data-mp-txn-label]', trigger.dataset.mpTxn);
        setTxt('[data-mp-decision-label]', decision === 'reject' ? 'Reject payment' : 'Approve & apply payment');
        const submitBtn = dialog.querySelector('[data-mp-submit-btn]');
        if (submitBtn) {
            submitBtn.textContent = decision === 'reject' ? 'Confirm rejection' : 'Confirm approval';
            submitBtn.classList.toggle('plan-delete-confirm-btn', decision === 'reject');
            submitBtn.classList.toggle('button-primary', decision !== 'reject');
        }
    }

    if (dialog.id === 'quick-edit-plan') {
        const form = dialog.querySelector('[data-quick-edit-plan-form]');
        if (form && trigger.dataset.planAction) form.action = trigger.dataset.planAction;
        const setVal = (sel, val) => {
            const el = dialog.querySelector(sel);
            if (el) el.value = val ?? '';
        };
        setVal('[data-qe-revision]', trigger.dataset.planRevision || '1');
        setVal('#qe-name', trigger.dataset.planName || '');
        setVal('#qe-description', trigger.dataset.planDescription || '');
        setVal('#qe-monthly', trigger.dataset.planMonthly || '0.00');
        setVal('#qe-annual', trigger.dataset.planAnnual || '0.00');
        setVal('#qe-quarterly', trigger.dataset.planQuarterly || '');
        setVal('#qe-half-yearly', trigger.dataset.planHalfYearly || '');
        setVal('#qe-automation', trigger.dataset.planAutomation || 'none');
        let planFlags = {};
        try {
            planFlags = JSON.parse(trigger.dataset.planFlags || '{}');
        } catch {
            planFlags = {};
        }
        dialog.querySelectorAll('[data-qe-flag]').forEach((box) => {
            box.checked = Boolean(planFlags[box.dataset.qeFlag]);
        });
        setVal('#qe-seats', trigger.dataset.planSeats || '1');
        setVal('#qe-projects', trigger.dataset.planProjects || '0');
        setVal('#qe-boqs', trigger.dataset.planBoqs || '0');
        setVal('#qe-quotations', trigger.dataset.planQuotations || '0');
        setVal('#qe-widgets', trigger.dataset.planWidgets || '0');
        setVal('#qe-leads', trigger.dataset.planLeads || '0');
        setVal('#qe-ai', trigger.dataset.planAi || '');
        setVal('#qe-qr-numbers', trigger.dataset.planQrNumbers || '0');
        setVal('#qe-api-numbers', trigger.dataset.planApiNumbers || '0');
        setVal('#qe-storage', trigger.dataset.planStorage || '1');
        const metaBox = dialog.querySelector('#qe-meta');
        if (metaBox) metaBox.checked = trigger.dataset.planMeta === '1';
        const googleBox = dialog.querySelector('#qe-google');
        if (googleBox) googleBox.checked = trigger.dataset.planGoogle === '1';
        const pubBox = dialog.querySelector('#qe-publish-now');
        if (pubBox) pubBox.checked = trigger.dataset.planPublished === '1';
    }

    if (dialog.id === 'quick-delete-plan') {
        const form = dialog.querySelector('[data-quick-delete-plan-form]');
        if (form && trigger.dataset.planDeleteAction) form.action = trigger.dataset.planDeleteAction;
        const revEl = dialog.querySelector('[data-qd-revision]');
        if (revEl) revEl.value = trigger.dataset.planRevision || '1';
        const nameEl = dialog.querySelector('[data-qd-name]');
        if (nameEl) nameEl.textContent = trigger.dataset.planName || '—';
        const codeEl = dialog.querySelector('[data-qd-code]');
        if (codeEl) codeEl.textContent = trigger.dataset.planCode || '—';
        const deletable = trigger.dataset.planDeletable === '1';
        const allowedBox = dialog.querySelector('[data-qd-allowed-box]');
        const blockedBox = dialog.querySelector('[data-qd-blocked-box]');
        const passWrap = dialog.querySelector('[data-qd-password-wrap]');
        const submitBtn = dialog.querySelector('[data-qd-submit]');
        const archiveLink = dialog.querySelector('[data-qd-archive-link]');
        if (allowedBox) allowedBox.hidden = !deletable;
        if (blockedBox) blockedBox.hidden = deletable;
        if (passWrap) passWrap.hidden = !deletable;
        if (submitBtn) submitBtn.hidden = !deletable;
        if (archiveLink) {
            archiveLink.hidden = deletable;
            archiveLink.href = trigger.dataset.planShowUrl || '#';
        }
    }

    if (dialog.id === 'shared-edit-category') {
        const heading = dialog.querySelector('.drawer-heading h2');
        if (heading) heading.textContent = `Edit ${trigger.dataset.editName || 'category'}`;
        const form = dialog.querySelector('#shared-edit-category-form');
        if (form && trigger.dataset.editAction) form.action = trigger.dataset.editAction;
        const rev = dialog.querySelector('#shared-edit-category-revision');
        if (rev) rev.value = trigger.dataset.editRevision || '1';
        const name = dialog.querySelector('#shared-edit-category-name');
        if (name) name.value = trigger.dataset.editName || '';
        const trade = dialog.querySelector('#shared-edit-category-trade');
        if (trade) trade.value = trigger.dataset.editTrade || '';
        const desc = dialog.querySelector('#shared-edit-category-description');
        if (desc) desc.value = trigger.dataset.editDescription || '';
        const status = dialog.querySelector('#shared-edit-category-status');
        if (status) status.value = trigger.dataset.editStatus || 'active';
    }

    if (dialog.id === 'shared-edit-subcategory') {
        const heading = dialog.querySelector('.drawer-heading h2');
        if (heading) heading.textContent = `Edit ${trigger.dataset.editName || 'subcategory'}`;
        const form = dialog.querySelector('#shared-edit-subcategory-form');
        if (form && trigger.dataset.editAction) form.action = trigger.dataset.editAction;
        const rev = dialog.querySelector('#shared-edit-subcategory-revision');
        if (rev) rev.value = trigger.dataset.editRevision || '1';
        const parent = dialog.querySelector('#shared-edit-subcategory-parent');
        if (parent) parent.value = trigger.dataset.editCategory || '';
        const name = dialog.querySelector('#shared-edit-subcategory-name');
        if (name) name.value = trigger.dataset.editName || '';
        const desc = dialog.querySelector('#shared-edit-subcategory-description');
        if (desc) desc.value = trigger.dataset.editDescription || '';
        const status = dialog.querySelector('#shared-edit-subcategory-status');
        if (status) status.value = trigger.dataset.editStatus || 'active';
    }

    if (dialog.id === 'delete-taxonomy-confirm') {
        const kind = trigger.dataset.deleteKind === 'subcategory' ? 'subcategory' : 'category';
        const name = trigger.dataset.deleteName || 'Selected record';
        const itemsCount = Number(trigger.dataset.deleteItems || '0');
        const subsCount = Number(trigger.dataset.deleteSubcategories || '0');
        const deleteId = trigger.dataset.deleteId || '';
        const parentName = trigger.dataset.deleteParent || '';

        const form = dialog.querySelector('#delete-taxonomy-form');
        if (form && trigger.dataset.deleteAction) form.action = trigger.dataset.deleteAction;
        const heading = dialog.querySelector('[data-delete-taxonomy-heading]');
        if (heading) heading.textContent = kind === 'subcategory' ? 'Delete subcategory?' : 'Delete category?';
        const nameEl = dialog.querySelector('[data-delete-taxonomy-name]');
        if (nameEl) nameEl.textContent = parentName ? `${name} (${parentName})` : name;

        const summaryEl = dialog.querySelector('[data-delete-taxonomy-summary]');
        const reassignWrap = dialog.querySelector('[data-delete-reassign-wrap]');
        const reassignSelect = dialog.querySelector('#delete-taxonomy-reassign');
        const submitBtn = dialog.querySelector('[data-delete-taxonomy-submit]');

        if (kind === 'category') {
            let availableTargets = 0;
            if (reassignSelect) {
                for (const opt of reassignSelect.options) {
                    if (!opt.value) continue;
                    const same = opt.value === deleteId;
                    opt.hidden = same;
                    opt.disabled = same;
                    if (!same) availableTargets++;
                }
                reassignSelect.value = '';
            }
            const needsReassign = itemsCount > 0;
            if (reassignWrap && reassignSelect) {
                reassignWrap.hidden = !needsReassign || availableTargets === 0;
                reassignSelect.disabled = !needsReassign || availableTargets === 0;
                reassignSelect.required = needsReassign;
            }
            if (submitBtn) {
                submitBtn.disabled = needsReassign && availableTargets === 0;
            }
            if (summaryEl) {
                if (needsReassign && availableTargets === 0) {
                    summaryEl.textContent = `This category has ${itemsCount} catalogue ${itemsCount === 1 ? 'item' : 'items'} and no other category exists yet. Create another category first or archive this category.`;
                } else if (needsReassign) {
                    summaryEl.textContent = `This category has ${itemsCount} catalogue ${itemsCount === 1 ? 'item' : 'items'}${subsCount > 0 ? ` and ${subsCount} ${subsCount === 1 ? 'subcategory' : 'subcategories'}` : ''}. Choose a destination category below to move those items before deleting.`;
                } else if (subsCount > 0) {
                    summaryEl.textContent = `This will permanently delete this category along with its ${subsCount} dependent ${subsCount === 1 ? 'subcategory' : 'subcategories'}.`;
                } else {
                    summaryEl.textContent = 'This unused work category will be permanently deleted from your workspace.';
                }
            }
        } else {
            if (reassignWrap && reassignSelect) {
                reassignWrap.hidden = true;
                reassignSelect.disabled = true;
                reassignSelect.required = false;
                reassignSelect.value = '';
            }
            if (submitBtn) submitBtn.disabled = false;
            if (summaryEl) {
                summaryEl.textContent = itemsCount > 0
                    ? `This subcategory is assigned to ${itemsCount} catalogue ${itemsCount === 1 ? 'item' : 'items'}. Those items will stay safely in their parent category without a subcategory.`
                    : 'This subcategory will be permanently deleted from your workspace.';
            }
        }
    }

    if (dialog.id === 'shared-duplicate-template') {
        const form = dialog.querySelector('#shared-duplicate-template-form');
        if (form && trigger.dataset.duplicateAction) form.action = trigger.dataset.duplicateAction;
        const rev = dialog.querySelector('#shared-duplicate-template-revision');
        if (rev) rev.value = trigger.dataset.duplicateRevision || '1';
        const nameInput = dialog.querySelector('#shared-duplicate-template-name');
        if (nameInput) nameInput.value = `${trigger.dataset.duplicateName || 'Template'} copy`;
    }

    if (dialog.id === 'delete-template-confirm') {
        const form = dialog.querySelector('#delete-template-form');
        if (form && trigger.dataset.deleteAction) form.action = trigger.dataset.deleteAction;
        const rev = dialog.querySelector('#delete-template-revision');
        if (rev) rev.value = trigger.dataset.deleteRevision || '1';
        const nameInput = dialog.querySelector('#delete-template-name-input');
        const label = dialog.querySelector('[data-delete-template-label]');
        const name = trigger.dataset.deleteName || 'Selected template';
        if (nameInput) nameInput.value = name;
        if (label) label.textContent = name;
    }

    if (dialog.id === 'delete-boq-room-confirm') {
        const idInput = dialog.querySelector('#delete-boq-room-id');
        if (idInput) idInput.value = trigger.dataset.deleteRoomId || '';
        const nameEl = dialog.querySelector('[data-delete-boq-room-name]');
        if (nameEl) nameEl.textContent = trigger.dataset.deleteRoomName || 'Selected room';
        const summaryEl = dialog.querySelector('[data-delete-boq-room-summary]');
        const itemsCount = Number(trigger.dataset.deleteRoomItems || '0');
        if (summaryEl) {
            summaryEl.textContent = itemsCount > 0
                ? `This room currently contains ${itemsCount} BOQ ${itemsCount === 1 ? 'item' : 'items'}. Deleting this room will also remove those items from your working BOQ.`
                : 'This empty room will be removed from your working BOQ.';
        }
    }

    if (dialog.id === 'boq-item' && trigger.dataset.presetBoqRoom) {
        const roomSelect = dialog.querySelector('#boq-editor-room');
        if (roomSelect) {
            roomSelect.value = trigger.dataset.presetBoqRoom;
            roomSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    if (dialog.id === 'visit-lead-picker') {
        const leadSelect = dialog.querySelector('[data-visit-lead-select]');
        const locInput = dialog.querySelector('[data-visit-location]');
        const assigneeSelect = dialog.querySelector('#new-visit-assignee');
        if (leadSelect && trigger.dataset.scheduleVisitLead) {
            leadSelect.value = trigger.dataset.scheduleVisitLead;
        }
        const selectedOpt = leadSelect?.selectedOptions?.[0];
        if (assigneeSelect && selectedOpt?.dataset?.ownerPublicId) {
            assigneeSelect.value = selectedOpt.dataset.ownerPublicId;
        }
        if (locInput) {
            const presetLoc = trigger.dataset.scheduleVisitLocation
                || selectedOpt?.dataset?.defaultLocation
                || '';
            if (presetLoc || trigger.dataset.scheduleVisitLead) {
                locInput.value = presetLoc;
            }
        }
    }

    if (dialog.id === 'quick-visit-drawer') {
        const leadInput = dialog.querySelector('[data-quick-visit-lead-input]');
        const leadLabel = dialog.querySelector('[data-quick-visit-lead-label]');
        const locInput = dialog.querySelector('[data-quick-visit-location-input]');
        const assigneeSelect = dialog.querySelector('#quick-visit-assignee');
        const keyInput = dialog.querySelector('[data-quick-visit-key]');
        if (leadInput) leadInput.value = trigger.dataset.quickVisitLead || '';
        if (leadLabel) leadLabel.textContent = trigger.dataset.quickVisitName ? `Lead: ${trigger.dataset.quickVisitName}` : '';
        if (assigneeSelect && trigger.dataset.quickVisitOwner) {
            assigneeSelect.value = trigger.dataset.quickVisitOwner;
        }
        if (locInput) {
            locInput.value = trigger.dataset.quickVisitLocation || '';
        }
        if (keyInput && window.crypto?.randomUUID) keyInput.value = window.crypto.randomUUID();
    }
}

function computeIstPresetValue(preset) {
    const now = new Date();
    const istOffsetMs = 5.5 * 60 * 60 * 1000;
    const istNow = new Date(now.getTime() + now.getTimezoneOffset() * 60000 + istOffsetMs);
    let addDays = 1;
    if (preset === 'plus2') {
        addDays = 2;
    } else if (preset === 'saturday') {
        const day = istNow.getDay();
        addDays = day === 6 ? 7 : (6 - day);
    } else if (preset === 'nextweek') {
        addDays = 7;
    }
    istNow.setDate(istNow.getDate() + addDays);
    const yyyy = istNow.getFullYear();
    const mm = String(istNow.getMonth() + 1).padStart(2, '0');
    const dd = String(istNow.getDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}T11:00`;
}

document.addEventListener('change', (event) => {
    const leadSelect = event.target.closest('[data-visit-lead-select]');
    if (!leadSelect) return;
    const form = leadSelect.closest('[data-visit-schedule-form]');
    const selectedOpt = leadSelect.selectedOptions?.[0];
    const assigneeSelect = form?.querySelector('select[name="assignee"]');
    if (assigneeSelect && selectedOpt?.dataset?.ownerPublicId) {
        assigneeSelect.value = selectedOpt.dataset.ownerPublicId;
    }
    const locInput = form?.querySelector('[data-visit-location]');
    const defLoc = selectedOpt?.dataset?.defaultLocation || '';
    if (locInput) {
        locInput.value = defLoc;
    }
});

document.addEventListener('click', (event) => {
    const followUpPreset = event.target.closest('[data-follow-up-preset]');
    if (followUpPreset) {
        const form = followUpPreset.closest('form');
        const preset = followUpPreset.dataset.followUpPreset;
        const ist = new Date(Date.now() + (preset === '2h' ? 450 : 330) * 60000);
        if (preset !== '2h') {
            const days = preset === 'monday' ? (8 - ist.getUTCDay()) % 7 || 7 : 1;
            ist.setUTCDate(ist.getUTCDate() + days);
            ist.setUTCHours(preset === 'tomorrow16' ? 16 : 10, 0, 0, 0);
        }
        const [date, time] = ist.toISOString().slice(0, 16).split('T');
        if (form.elements.starts_at) {
            form.elements.starts_at.value = date + 'T' + time;
        } else {
            form.elements.work_date.value = date;
            form.elements.work_time.value = time;
        }
        return;
    }
    const visitPresetBtn = event.target.closest('[data-visit-preset]');
    if (visitPresetBtn) {
        const form = visitPresetBtn.closest('[data-visit-schedule-form]');
        const dtInput = form?.querySelector('[data-visit-datetime]');
        if (dtInput) {
            dtInput.value = computeIstPresetValue(visitPresetBtn.dataset.visitPreset || 'tomorrow');
            dtInput.focus();
        }
        return;
    }
    const presetChip = event.target.closest('[data-room-preset]');
    if (presetChip) {
        const nameInput = document.getElementById('boq-room-name');
        if (nameInput) {
            nameInput.value = presetChip.dataset.roomPreset || '';
            nameInput.focus();
        }
        return;
    }
    const tokenChip = event.target.closest('[data-insert-placeholder]');
    if (tokenChip) {
        const targetField = document.getElementById(tokenChip.dataset.insertTarget || '');
        const token = tokenChip.dataset.insertPlaceholder || '';
        if (targetField && token) {
            const start = targetField.selectionStart ?? targetField.value.length;
            const end = targetField.selectionEnd ?? start;
            targetField.value = targetField.value.slice(0, start) + token + targetField.value.slice(end);
            targetField.focus();
            const pos = start + token.length;
            targetField.setSelectionRange?.(pos, pos);
        }
        return;
    }
    const target = event.target.closest('[data-dialog-open], [data-dialog-close], [data-menu-toggle]');
    if (!target) return;
    if (target.dataset.dialogOpen) {
        if (target.matches('a[href]')) {
            // The link of the full page: a new tab still gets it.
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
        }
        if (target.dataset.dialPhone) {
            const rawPhone = target.dataset.dialPhone.trim();
            const digits = rawPhone.replace(/\D+/g, '');
            if (digits.length >= 7 && digits.length <= 15 && !/^0+$/.test(digits.slice(-6))) {
                const dialLink = document.createElement('a');
                dialLink.href = 'tel:' + (rawPhone.startsWith('+') ? '+' : '') + digits;
                document.body.append(dialLink);
                dialLink.click();
                dialLink.remove();
            }
        }
        if (target.dataset.dialogOpen === 'boq-item' && !document.querySelector('#boq-item [data-boq-item-editor="add"]')) {
            // This page came with the form of one line, so the form of a new item is fetched.
            openBoqItem({ group: target.dataset.presetBoqRoom ?? '' });
            return;
        }
        const modalScope = target.closest('#sv-workspace-modal');
        const dialog = modalScope?.querySelector(`[id="${CSS.escape(target.dataset.dialogOpen)}"]`)
            || document.getElementById(target.dataset.dialogOpen);
        if (dialog) {
            preparePanelNavigation(dialog);
            populateSharedDrawer(dialog, target);
            dialog.showModal();
            void loadDrawerFragment(dialog, target);
        }
    }
    if (target.hasAttribute('data-dialog-close')) target.closest('dialog')?.close();
    if (target.hasAttribute('data-menu-toggle')) {
        const menu = document.getElementById(target.getAttribute('aria-controls'));
        const expanded = target.getAttribute('aria-expanded') !== 'true';
        target.setAttribute('aria-expanded', String(expanded));
        menu.dataset.collapsed = String(!expanded);
    }
});

function openBoqItem(choice, fallback = null) {
    const url = new URL(document.querySelector('[data-boq-item-drawer]').dataset.boqItemDrawer, location.href);
    url.search = new URLSearchParams(choice);
    import('./modules/boq-item-drawer').then(({ openItemDrawer }) => openItemDrawer(url.href), () => {
        if (fallback) location.assign(fallback);
    });
}

// Edit and Duplicate of a BOQ line open their form over the page. A new tab still gets the page of the line.
document.addEventListener('click', event => {
    const link = event.target.closest('a[data-boq-item-open]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    openBoqItem({ line: link.dataset.boqItemOpen, copy: link.hasAttribute('data-boq-item-copy') ? '1' : '0' }, link.href);
});

document.addEventListener('drawer:loaded', (event) => {
    const scope = event.target;
    if (scope?.querySelector?.('[data-v61-call-form]') || scope?.matches?.('[data-v61-call-form]')) {
        void import('./modules/call-questionnaire').then(({ initializeCallQuestionnaire }) => {
            initializeCallQuestionnaire(scope);
        });
    }
    if (scope?.querySelector?.('[data-form-field-builder]')) {
        void import('./modules/form-field-builder').then(({ initializeFormFieldBuilders }) => {
            initializeFormFieldBuilders();
        });
    }
    scope?.querySelectorAll?.('[data-catalogue-item-form]').forEach(syncCatalogueSubcategorySelect);
});

document.addEventListener('change', (event) => {
    const catSelect = event.target.closest('[data-catalogue-category-select]');
    if (catSelect) {
        syncCatalogueSubcategorySelect(catSelect.closest('[data-catalogue-item-form]'));
    }
});

function floatTableOverlay(anchor, panel, alignRight = false) {
    if (!anchor || !panel) return;
    panel.style.position = 'fixed';
    panel.style.zIndex = '999';
    panel.style.right = 'auto';
    panel.style.bottom = 'auto';
    const r = anchor.getBoundingClientRect();
    const w = Math.max(panel.offsetWidth || 190, r.width);
    const h = panel.offsetHeight || 220;
    let left = alignRight ? r.right - w : r.left;
    left = Math.max(8, Math.min(left, window.innerWidth - w - 8));
    const openUp = r.bottom + h + 14 > window.innerHeight && r.top > h + 14;
    const top = openUp ? Math.max(8, r.top - h - 6) : Math.min(r.bottom + 6, window.innerHeight - h - 8);
    panel.style.left = `${Math.round(left)}px`;
    panel.style.top = `${Math.round(top)}px`;
}

// A hover card of the leads list (calls, visits, remarks) opens below its chip, above it, or beside it, wherever it fits.
// It never goes under the top bar and never covers its chip; only a card taller than the screen scrolls inside.
function placeHoverCard(tipWrap) {
    const card = tipWrap.querySelector('.ld-visit-tooltip');
    if (!card) return;
    const gap = 6;
    const edge = 8;
    const chip = (tipWrap.firstElementChild || tipWrap).getBoundingClientRect();
    const roof = Math.max(0, document.querySelector('.topbar')?.getBoundingClientRect().bottom ?? 0) + edge;
    card.style.position = 'fixed';
    card.style.zIndex = '999';
    card.style.right = 'auto';
    card.style.maxHeight = 'none';
    card.style.bottom = 'auto';
    const width = card.offsetWidth;
    const height = card.offsetHeight;
    const floor = window.innerHeight - edge;
    const below = floor - chip.bottom - gap;
    const above = chip.top - gap - roof;
    const beside = chip.right + gap + width <= window.innerWidth - edge ? chip.right + gap : chip.left - gap - width;

    // Too tall for the room above and below: open next to the chip, where the whole screen height is free.
    if (height > Math.max(above, below) && beside >= edge) {
        card.style.maxHeight = `${Math.floor(floor - roof)}px`;
        card.style.top = `${Math.round(Math.max(roof, Math.min(chip.top, floor - height)))}px`;
        card.style.left = `${Math.round(beside)}px`;
        return;
    }

    const openUp = height > below && above > below;
    card.style.maxHeight = `${Math.max(160, Math.floor(openUp ? above : below))}px`;
    card.style.top = openUp ? 'auto' : `${Math.round(chip.bottom + gap)}px`;
    if (openUp) card.style.bottom = `${Math.round(window.innerHeight - chip.top + gap)}px`;
    card.style.left = `${Math.round(Math.max(edge, Math.min(chip.left, window.innerWidth - width - edge)))}px`;
}

document.addEventListener('pointerenter', (event) => {
    if (event.target?.matches?.('.ld-visit-tip-wrap')) placeHoverCard(event.target);
}, true);

initializeFormCards(placeHoverCard);

document.addEventListener('focusin', (event) => {
    const tipWrap = event.target?.closest?.('.ld-visit-tip-wrap, .ld-form-tip-wrap');
    if (tipWrap && !event.target.closest('.ld-visit-tooltip')) placeHoverCard(tipWrap);
});

window.addEventListener('scroll', () => {
    document.querySelectorAll('details.ld-more-menu[open]').forEach((m) => {
        m.open = false;
    });
}, true);

// The owner and stage chips of a leads table, and the BOQ Maker of a BOQ request: one list for the whole table, saved as soon as an
// entry is chosen.
document.addEventListener('click', (event) => {
    const chip = event.target.closest('[data-ld-cselect-btn]');
    const wrap = chip?.closest('[data-ld-cselect]');
    const isMaker = wrap?.dataset.ldCselect === 'maker';
    const table = wrap?.closest(isMaker ? '[data-maker-picks]' : '[data-owner-picks]');
    if (!table || chip.disabled) return;
    if (isFloatingOpen(chip)) {
        closeFloating({ returnFocus: true });
        return;
    }
    if (isMaker) {
        openOptionList(chip, {
            title: 'BOQ Maker',
            rows: JSON.parse(table.dataset.makerPicks).map((pick) => ({ ...pick, chosen: pick.value === wrap.dataset.currentValue })),
            onPick: ({ value, chosen }) => {
                const form = chip.closest('form');
                if (chosen || !form) return;
                form.elements.maker.value = value;
                form.requestSubmit();
            },
        });
        return;
    }
    const isOwner = wrap.dataset.ldCselect === 'owner';
    const picks = JSON.parse(isOwner ? table.dataset.ownerPicks : table.dataset.stagePicks);
    openOptionList(chip, {
        title: isOwner ? 'Assign owner' : 'Lead stage',
        rows: picks.map((pick) => ({ ...pick, mark: pick.tone, tone: { red: 'rose', amber: 'blue' }[pick.tone] ?? pick.tone, chosen: pick.value === wrap.dataset.currentValue })),
        onPick: (pick) => saveLeadChip(wrap, chip, pick, isOwner),
    });
});

async function saveLeadChip(wrap, chip, { value, label, mark, chosen }, isOwner) {
    const csrf = wrap.closest('[data-assign-csrf]')?.dataset.assignCsrf;
    const url = isOwner ? wrap.dataset.leadAssignUrl : wrap.dataset.leadStatusUrl;
    if (chosen || !csrf || !url) return;
    chip.disabled = true;
    try {
        const response = await fetch(url, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ ...(isOwner ? { assignee: value || null } : { status: value }), from_list: true }),
        });
        if (!response.ok) throw new Error('Update failed');
        wrap.dataset.currentValue = value;
        wrap.querySelector('[data-ld-cselect-label]').textContent = label;
        if (isOwner) {
            chip.classList.toggle('is-unassigned', !value);
            chip.classList.toggle('is-assigned', Boolean(value));
        } else {
            chip.classList.remove('ld-tone-amber', 'ld-tone-green', 'ld-tone-red');
            chip.classList.add(`ld-tone-${mark}`);
        }
        document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
    } catch {
        // Nothing was saved: the chip keeps what it showed.
    } finally {
        chip.disabled = false;
    }
}

document.addEventListener('toggle', (event) => {
    const opened = event.target;
    if (!(opened instanceof HTMLDetailsElement) || !opened.open) return;
    if (opened.classList.contains('ld-more-menu')) {
        document.querySelectorAll('details.ld-more-menu[open], details[data-ltb-menu][open]').forEach((other) => {
            if (other !== opened) other.open = false;
        });
        const pop = opened.querySelector('.ld-more-popover');
        const trig = opened.querySelector('.ld-more-trigger') || opened;
        if (pop) floatTableOverlay(trig, pop, true);
        return;
    }
    if (!opened.hasAttribute('data-ltb-menu')) return;
    document.querySelectorAll('details[data-ltb-menu][open], details.ld-more-menu[open]').forEach((other) => {
        if (other !== opened) other.open = false;
    });
}, true);

document.addEventListener('click', (event) => {
    document.querySelectorAll('details.ld-more-menu[open], details[data-ltb-menu][open]').forEach((menu) => {
        if (!menu.contains(event.target)) {
            menu.open = false;
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        document.querySelectorAll('details[data-ltb-menu][open], details.ld-more-menu[open]').forEach((menu) => {
            menu.open = false;
        });
        return;
    }
    if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey) {
        const activeTag = document.activeElement?.tagName ?? '';
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(activeTag) || document.activeElement?.isContentEditable) return;
        const quickSearch = document.querySelector('[data-lead-quick-search]');
        if (quickSearch) {
            event.preventDefault();
            quickSearch.focus();
            quickSearch.select?.();
        }
    }
});

(() => {
    const STORAGE_KEY = 'atelier_lead_cols_v3';
    const DEFAULT_ORDER = ['owner', 'stage', 'followup', 'visit', 'worked', 'remark'];

    function readLeadColPrefs() {
        try {
            window.localStorage.removeItem('atelier_lead_cols_v1');
            window.localStorage.removeItem('atelier_lead_cols_v2');
            const raw = window.localStorage.getItem(STORAGE_KEY);
            if (!raw) return { order: [...DEFAULT_ORDER], hidden: [] };
            const parsed = JSON.parse(raw);
            const validOrder = Array.isArray(parsed?.order)
                ? parsed.order.filter(k => DEFAULT_ORDER.includes(k))
                : [];
            for (const key of DEFAULT_ORDER) {
                if (!validOrder.includes(key)) validOrder.push(key);
            }
            const validHidden = Array.isArray(parsed?.hidden)
                ? parsed.hidden.filter(k => DEFAULT_ORDER.includes(k))
                : [];
            return { order: validOrder, hidden: validHidden };
        } catch {
            return { order: [...DEFAULT_ORDER], hidden: [] };
        }
    }

    function writeLeadColPrefs(prefs) {
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(prefs));
        } catch {
            // Storage unavailable
        }
    }

    function applyLeadColumnsDom(prefs) {
        const table = document.querySelector('[data-lead-directory-table]');
        const menu = document.querySelector('[data-lead-cols-menu]');
        if (!table) return;

        const hiddenSet = new Set(prefs.hidden);
        const fullOrder = ['lead', ...prefs.order, 'actions'];

        const headRow = table.querySelector('thead tr');
        if (headRow) {
            const thByCol = new Map();
            headRow.querySelectorAll('[data-lead-col]').forEach((th) => {
                thByCol.set(th.dataset.leadCol, th);
            });
            for (const colKey of fullOrder) {
                const th = thByCol.get(colKey);
                if (th) {
                    const isFixed = colKey === 'lead' || colKey === 'actions';
                    th.hidden = !isFixed && hiddenSet.has(colKey);
                    headRow.appendChild(th);
                }
            }
        }

        table.querySelectorAll('tbody tr.ld-row').forEach((row) => {
            const cellByCol = new Map();
            row.querySelectorAll('[data-lead-col]').forEach((cell) => {
                cellByCol.set(cell.dataset.leadCol, cell);
            });
            for (const colKey of fullOrder) {
                const cell = cellByCol.get(colKey);
                if (cell) {
                    const isFixed = colKey === 'lead' || colKey === 'actions';
                    cell.hidden = !isFixed && hiddenSet.has(colKey);
                    row.appendChild(cell);
                }
            }
        });

        const visibleCount = 2 + DEFAULT_ORDER.filter(k => !hiddenSet.has(k)).length;
        const totalCount = 2 + DEFAULT_ORDER.length;

        table.querySelectorAll('[data-lead-empty-colspan]').forEach((td) => {
            td.setAttribute('colspan', String(visibleCount));
        });

        document.querySelectorAll('[data-lead-cols-badge]').forEach((badge) => {
            badge.textContent = `${visibleCount}/${totalCount}`;
        });

        if (menu) {
            const sortable = menu.querySelector('[data-lead-cols-sortable]');
            if (sortable) {
                const itemMap = new Map();
                sortable.querySelectorAll('[data-lead-col-item]').forEach((el) => {
                    itemMap.set(el.dataset.leadColItem, el);
                });
                for (const key of prefs.order) {
                    const rowEl = itemMap.get(key);
                    if (rowEl) {
                        const cb = rowEl.querySelector('[data-lead-col-toggle]');
                        if (cb) cb.checked = !hiddenSet.has(key);
                        sortable.appendChild(rowEl);
                    }
                }
            }
        }
    }

    function collectCurrentPrefsFromMenu(menu) {
        const sortable = menu.querySelector('[data-lead-cols-sortable]');
        if (!sortable) return readLeadColPrefs();
        const order = [];
        const hidden = [];
        sortable.querySelectorAll('[data-lead-col-item]').forEach((rowEl) => {
            const key = rowEl.dataset.leadColItem;
            if (!key) return;
            order.push(key);
            const cb = rowEl.querySelector('[data-lead-col-toggle]');
            if (cb && !cb.checked) hidden.push(key);
        });
        return { order, hidden };
    }

    document.addEventListener('change', (event) => {
        const toggle = event.target.closest('[data-lead-col-toggle]');
        if (!toggle) return;
        const menu = toggle.closest('[data-lead-cols-menu]');
        if (!menu) return;
        const prefs = collectCurrentPrefsFromMenu(menu);
        writeLeadColPrefs(prefs);
        applyLeadColumnsDom(prefs);
    });

    document.addEventListener('input', (event) => {
        const filterInput = event.target.closest('[data-lead-cols-filter]');
        if (!filterInput) return;
        const menu = filterInput.closest('[data-lead-cols-menu]');
        if (!menu) return;
        const term = filterInput.value.trim().toLowerCase();
        menu.querySelectorAll('[data-col-filter-text]').forEach((rowEl) => {
            const hay = rowEl.dataset.colFilterText || '';
            rowEl.hidden = term !== '' && !hay.includes(term);
        });
    });

    document.addEventListener('click', (event) => {
        const resetBtn = event.target.closest('[data-lead-cols-reset]');
        const allBtn = event.target.closest('[data-lead-cols-all]');
        const clearBtn = event.target.closest('[data-lead-cols-clear]');
        if (!resetBtn && !allBtn && !clearBtn) return;
        const menu = event.target.closest('[data-lead-cols-menu]');
        if (!menu) return;

        let prefs = collectCurrentPrefsFromMenu(menu);
        if (resetBtn) {
            prefs = { order: [...DEFAULT_ORDER], hidden: [] };
            const filterInput = menu.querySelector('[data-lead-cols-filter]');
            if (filterInput) {
                filterInput.value = '';
                menu.querySelectorAll('[data-col-filter-text]').forEach((el) => {
                    el.hidden = false;
                });
            }
        } else if (allBtn) {
            prefs = { order: prefs.order, hidden: [] };
        } else if (clearBtn) {
            prefs = { order: prefs.order, hidden: [...DEFAULT_ORDER] };
        }
        writeLeadColPrefs(prefs);
        applyLeadColumnsDom(prefs);
    });

    let draggedColItem = null;

    document.addEventListener('dragstart', (event) => {
        const item = event.target.closest('[data-lead-col-item]');
        if (!item) return;
        draggedColItem = item;
        item.classList.add('is-dragging');
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', item.dataset.leadColItem || '');
        }
    });

    document.addEventListener('dragover', (event) => {
        if (!draggedColItem) return;
        const targetItem = event.target.closest('[data-lead-col-item]');
        const sortable = event.target.closest('[data-lead-cols-sortable]');
        if (!sortable) return;
        event.preventDefault();
        sortable.querySelectorAll('.is-drop-target').forEach(el => el.classList.remove('is-drop-target'));
        if (targetItem && targetItem !== draggedColItem) {
            targetItem.classList.add('is-drop-target');
        }
    });

    document.addEventListener('drop', (event) => {
        if (!draggedColItem) return;
        const sortable = event.target.closest('[data-lead-cols-sortable]');
        if (!sortable) return;
        event.preventDefault();
        const targetItem = event.target.closest('[data-lead-col-item]');
        sortable.querySelectorAll('.is-drop-target').forEach(el => el.classList.remove('is-drop-target'));
        if (targetItem && targetItem !== draggedColItem) {
            const rect = targetItem.getBoundingClientRect();
            const insertAfter = event.clientY > rect.top + rect.height / 2;
            sortable.insertBefore(draggedColItem, insertAfter ? targetItem.nextSibling : targetItem);
        } else if (!targetItem) {
            sortable.appendChild(draggedColItem);
        }
        const menu = sortable.closest('[data-lead-cols-menu]');
        if (menu) {
            const prefs = collectCurrentPrefsFromMenu(menu);
            writeLeadColPrefs(prefs);
            applyLeadColumnsDom(prefs);
        }
    });

    document.addEventListener('dragend', () => {
        if (draggedColItem) {
            draggedColItem.classList.remove('is-dragging');
            draggedColItem = null;
        }
        document.querySelectorAll('.ltb-col-row.is-drop-target').forEach(el => el.classList.remove('is-drop-target'));
    });

    function stampLeadPaginationLinks() {
        document.querySelectorAll('[data-lead-ajax-pagination] a[href]').forEach((link) => {
            link.setAttribute('data-no-soft-nav', '');
        });
    }

    let leadAjaxAbort = null;
    let leadSearchTimer = 0;
    let leadAjaxSeq = 0;

    function buildLeadsUrl(mutator) {
        const toolbar = document.querySelector('[data-lead-ajax-toolbar]');
        const baseHref = toolbar?.dataset.baseUrl || window.location.pathname;
        const baseObj = new URL(baseHref, window.location.origin);
        const url = new URL(window.location.href);
        url.pathname = baseObj.pathname;
        url.hash = '';
        const viewInput = toolbar?.querySelector('[data-lead-view-input]');
        if (viewInput && !viewInput.disabled && viewInput.value && !url.searchParams.has('view')) {
            url.searchParams.set('view', viewInput.value);
        }
        mutator(url.searchParams);
        if (url.pathname.endsWith('/archive')) {
            if (url.searchParams.get('view') === 'archived') {
                url.searchParams.delete('view');
            } else {
                url.pathname = '/leads';
            }
        }
        for (const [k, v] of [...url.searchParams.entries()]) {
            if (!v) url.searchParams.delete(k);
        }
        return url.toString();
    }

    function syncLeadExportCurrentHref(urlString) {
        const toolbar = document.querySelector('[data-lead-ajax-toolbar]');
        const exportLink = toolbar?.querySelector('[data-lead-export-current]');
        const exportBase = toolbar?.dataset.exportUrl;
        if (!exportLink || !exportBase) return;
        try {
            const src = new URL(urlString, window.location.origin);
            const dest = new URL(exportBase, window.location.origin);
            src.searchParams.forEach((val, key) => {
                if (key !== 'page' && val) dest.searchParams.set(key, val);
            });
            exportLink.href = dest.toString();
        } catch {
            // Keep existing href
        }
    }

    function syncFilterDrawerWithUrl(urlString) {
        const filterForm = document.querySelector('#lead-filters form');
        if (!filterForm) return;
        let parsed;
        try {
            parsed = new URL(urlString, window.location.origin);
        } catch {
            return;
        }
        const params = parsed.searchParams;
        const badge = document.querySelector('[data-advanced-count]');
        if (badge) {
            const count = [...params].filter(([name, value]) =>
                value && name !== 'search' && filterForm.elements.namedItem(name)).length;
            badge.textContent = String(count);
            badge.hidden = !count;
        }
        filterForm.querySelectorAll('select').forEach(select => {
            const value = params.get(select.name) ?? '';
            for (const option of select.options) option.defaultSelected = option.value === value;
            select.value = value;
        });
        filterForm.querySelectorAll('input[type="radio"]').forEach((radio) => {
            const val = params.get(radio.name) ?? '';
            const shouldCheck = radio.value === val;
            radio.checked = shouldCheck;
            radio.defaultChecked = shouldCheck;
        });
        filterForm.querySelectorAll('input:not([type="radio"]):not([type="checkbox"]):not([type="hidden"])').forEach((inp) => {
            if (!inp.name) return;
            const nextVal = params.get(inp.name) ?? '';
            inp.value = nextVal;
            inp.defaultValue = nextVal;
        });
    }

    function optimisticSelectSavedView(viewKey, labelText, countText) {
        document.querySelectorAll('details[data-ltb-menu][open]').forEach((menu) => {
            menu.open = false;
        });
        const trigger = document.querySelector('[data-lead-view-trigger]');
        if (trigger) {
            trigger.classList.toggle('is-active', viewKey !== 'all' && viewKey !== 'archived');
        }
        const labelEl = document.querySelector('[data-lead-view-label]');
        if (labelEl && labelText) labelEl.textContent = labelText;
        const countEl = document.querySelector('[data-lead-view-count]');
        if (countEl && countText !== undefined) countEl.textContent = String(countText);
        const viewInput = document.querySelector('[data-lead-view-input]');
        if (viewInput) {
            viewInput.value = viewKey !== 'all' ? viewKey : '';
            viewInput.disabled = viewKey === 'all';
        }
        document.querySelectorAll('[data-lead-view-item]').forEach((item) => {
            const isSel = item.dataset.leadViewItem === viewKey;
            item.classList.toggle('is-selected', isSel);
            item.setAttribute('aria-checked', String(isSel));
            const checkEl = item.querySelector('[data-lead-view-check]');
            if (checkEl) checkEl.hidden = !isSel;
        });
    }

    async function fetchLeadsAjax(targetUrl, { pushHistory = false, silent = false } = {}) {
        const toolbar = document.querySelector('[data-lead-ajax-toolbar]');
        const currentResults = document.querySelector('[data-lead-ajax-results]');
        if (!toolbar || !currentResults) return;

        leadAjaxAbort?.abort();
        const controller = new AbortController();
        leadAjaxAbort = controller;
        const seq = ++leadAjaxSeq;

        const prevScrollLeft = currentResults.querySelector('[data-drag-scroll]')?.scrollLeft ?? 0;
        const refreshBtn = toolbar.querySelector('[data-lead-ajax-refresh]');
        if (!silent) {
            currentResults.classList.add('is-loading');
            if (refreshBtn) refreshBtn.setAttribute('aria-busy', 'true');
        }

        try {
            const response = await fetch(targetUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'X-Lead-Table-Ajax': '1',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: controller.signal,
            });
            if (seq !== leadAjaxSeq) return;
            if (response.status === 401 || (response.redirected && response.url.includes('/login'))) {
                window.location.href = targetUrl;
                return;
            }
            if (!response.ok) return;

            const payload = await response.json();
            if (seq !== leadAjaxSeq || typeof payload?.html !== 'string') return;

            const tpl = document.createElement('template');
            tpl.innerHTML = payload.html.trim();
            const nextResults = tpl.content.querySelector('[data-lead-ajax-results]');
            const liveResults = document.querySelector('[data-lead-ajax-results]');
            if (silent && (!toolbar.isConnected || !isLeadPollSafe() || !nextResults || liveResults !== currentResults)) return;
            if (nextResults && liveResults) {
                liveResults.replaceWith(nextResults);
                if (prevScrollLeft > 0) {
                    const nextScroller = nextResults.querySelector('[data-drag-scroll]');
                    if (nextScroller) nextScroller.scrollLeft = prevScrollLeft;
                }
            }

            applyLeadColumnsDom(readLeadColPrefs());
            stampLeadPaginationLinks();

            const activeView = payload.active_view || 'all';
            optimisticSelectSavedView(activeView, payload.active_view_label, payload.active_view_count);

            const parsedTarget = new URL(targetUrl, window.location.origin);
            const currentSearch = parsedTarget.searchParams.get('search') || '';
            const baseHref = toolbar.dataset.baseUrl || parsedTarget.pathname;

            document.querySelectorAll('[data-lead-view-item]').forEach((item) => {
                const key = item.dataset.leadViewItem || 'all';
                const viewMeta = payload.saved_views?.[key];
                if (viewMeta) {
                    const cnt = item.querySelector('[data-lead-view-item-count]');
                    if (cnt) cnt.textContent = String(viewMeta.count);
                }
                const itemUrl = new URL(baseHref, window.location.origin);
                itemUrl.search = parsedTarget.search;
                itemUrl.searchParams.delete('page');
                itemUrl.searchParams.delete('view');
                if (key !== 'all') itemUrl.searchParams.set('view', key);
                if (currentSearch) itemUrl.searchParams.set('search', currentSearch);
                item.href = itemUrl.toString();
            });

            const clearBtn = toolbar.querySelector('[data-lead-search-clear]');
            if (clearBtn) {
                const clearUrl = new URL(targetUrl, window.location.origin);
                clearUrl.searchParams.delete('search');
                clearUrl.searchParams.delete('page');
                clearBtn.href = clearUrl.toString();
                clearBtn.hidden = currentSearch === '';
            }

            const exportCurrent = toolbar.querySelector('[data-lead-export-current]');
            if (exportCurrent && payload.export_current_url) {
                exportCurrent.href = payload.export_current_url;
            }
            const exportCurrentCount = toolbar.querySelector('[data-lead-export-current-count]');
            if (exportCurrentCount && payload.total !== undefined) {
                exportCurrentCount.textContent = String(payload.total);
            }
            const exportActiveCount = toolbar.querySelector('[data-lead-export-active-count]');
            if (exportActiveCount && payload.saved_views?.active) {
                exportActiveCount.textContent = String(payload.saved_views.active.count);
            }
            const exportAllCount = toolbar.querySelector('[data-lead-export-all-count]');
            if (exportAllCount && payload.saved_views?.all) {
                exportAllCount.textContent = String(payload.saved_views.all.count);
            }
            if (refreshBtn && payload.refresh_url) {
                refreshBtn.href = payload.refresh_url;
            }

            if (pushHistory) {
                window.history.pushState(null, '', targetUrl);
            } else {
                window.history.replaceState(null, '', targetUrl);
            }
            if (!silent) {
                syncFilterDrawerWithUrl(targetUrl);
                document.querySelector('#lead-filters form')?.dispatchEvent(new Event('lead:filters-applied'));
            }
            document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
            return true;
        } catch (err) {
            if (err?.name === 'AbortError') return;
        } finally {
            if (seq === leadAjaxSeq) {
                document.querySelector('[data-lead-ajax-results]')?.classList.remove('is-loading');
                refreshBtn?.removeAttribute('aria-busy');
            }
        }
    }

    document.addEventListener('input', (event) => {
        const searchInput = event.target?.closest?.('[data-lead-quick-search]');
        if (!searchInput) return;
        const toolbar = searchInput.closest('[data-lead-ajax-toolbar]');
        if (!toolbar) return;

        const term = searchInput.value.trim();
        const clearBtn = toolbar.querySelector('[data-lead-search-clear]');
        if (clearBtn) clearBtn.hidden = term === '';

        const immediateUrl = buildLeadsUrl((params) => {
            if (term) {
                params.set('search', term);
            } else {
                params.delete('search');
            }
            params.delete('page');
        });
        syncLeadExportCurrentHref(immediateUrl);

        window.clearTimeout(leadSearchTimer);
        leadSearchTimer = window.setTimeout(() => {
            void fetchLeadsAjax(immediateUrl, { pushHistory: false });
        }, 150);
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        if (form.matches('[data-lead-ajax-search-form]')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.clearTimeout(leadSearchTimer);
            const searchInput = form.querySelector('[data-lead-quick-search]');
            const term = searchInput?.value.trim() ?? '';
            const clearBtn = form.querySelector('[data-lead-search-clear]');
            if (clearBtn) clearBtn.hidden = term === '';
            const nextUrl = buildLeadsUrl((params) => {
                if (term) {
                    params.set('search', term);
                } else {
                    params.delete('search');
                }
                params.delete('page');
            });
            void fetchLeadsAjax(nextUrl, { pushHistory: true });
            return;
        }

        const filterDialog = form.closest('#lead-filters');
        if (filterDialog && document.querySelector('[data-lead-ajax-toolbar]')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.clearTimeout(leadSearchTimer);
            for (const range of form.querySelectorAll('[data-lead-range]')) {
                const [start, end] = range.querySelectorAll('input');
                if (start.value && end.value && end.value < start.value) {
                    range.closest('details').open = true;
                    end.setCustomValidity('Choose an end date on or after the start date.');
                    end.reportValidity();
                    end.setCustomValidity('');
                    return;
                }
            }
            const fd = new FormData(form);
            const activeViewVal = document.querySelector('[data-lead-view-input]')?.value ?? '';
            const nextUrl = buildLeadsUrl((params) => {
                for (const key of [...params.keys()]) {
                    params.delete(key);
                }
                if (activeViewVal) params.set('view', activeViewVal);
                for (const [k, v] of fd.entries()) {
                    if (typeof v === 'string' && v.trim() !== '' && k !== '_token' && k !== '_method') {
                        params.set(k, v.trim());
                    }
                }
            });
            const nextTerm = (fd.get('search') ?? '').toString().trim();
            const quickSearch = document.querySelector('[data-lead-quick-search]');
            if (quickSearch) quickSearch.value = nextTerm;
            const clearBtn = document.querySelector('[data-lead-search-clear]');
            if (clearBtn) clearBtn.hidden = nextTerm === '';
            const error = form.querySelector('[data-filter-options-status]');
            if (error) error.textContent = '';
            void fetchLeadsAjax(nextUrl, { pushHistory: true }).then(ok => {
                if (ok) {
                    filterDialog.close();
                } else if (filterDialog.open && error) {
                    error.textContent = 'Could not apply filters. Check your selections and try again.';
                    error.scrollIntoView({ block: 'nearest' });
                }
            });
        }
    }, true);

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const toolbar = document.querySelector('[data-lead-ajax-toolbar]');
        if (!toolbar) return;

        const clearBtn = event.target.closest('[data-lead-search-clear]');
        if (clearBtn) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.clearTimeout(leadSearchTimer);
            const searchInput = toolbar.querySelector('[data-lead-quick-search]');
            if (searchInput) {
                searchInput.value = '';
                searchInput.focus();
            }
            clearBtn.hidden = true;
            const nextUrl = buildLeadsUrl((params) => {
                params.delete('search');
                params.delete('page');
            });
            void fetchLeadsAjax(nextUrl, { pushHistory: true });
            return;
        }

        const viewItem = event.target.closest('[data-lead-view-item]');
        if (viewItem) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.clearTimeout(leadSearchTimer);
            const viewKey = viewItem.dataset.leadViewItem || 'all';
            const labelText = viewItem.dataset.leadViewItemLabel || 'All Leads';
            const countText = viewItem.querySelector('[data-lead-view-item-count]')?.textContent || '0';
            optimisticSelectSavedView(viewKey, labelText, countText);
            const searchInput = toolbar.querySelector('[data-lead-quick-search]');
            const term = searchInput?.value.trim() ?? '';
            const nextUrl = buildLeadsUrl((params) => {
                if (viewKey !== 'all') {
                    params.set('view', viewKey);
                } else {
                    params.delete('view');
                }
                if (term) {
                    params.set('search', term);
                } else {
                    params.delete('search');
                }
                params.delete('page');
            });
            void fetchLeadsAjax(nextUrl, { pushHistory: true });
            return;
        }

        const exportItem = event.target.closest('.ltb-export-popover a[href]');
        if (exportItem) {
            const exportDropdown = exportItem.closest('details[open]');
            if (exportDropdown) {
                window.setTimeout(() => {
                    exportDropdown.open = false;
                }, 40);
            }
            return;
        }

        const ajaxLink = event.target.closest('[data-lead-ajax-refresh], [data-lead-ajax-link], [data-lead-ajax-pagination] a[href]');
        if (ajaxLink && ajaxLink.href) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.clearTimeout(leadSearchTimer);
            const isRefresh = ajaxLink.hasAttribute('data-lead-ajax-refresh');
            void fetchLeadsAjax(ajaxLink.href, { pushHistory: !isRefresh });
        }
    }, true);

    document.addEventListener('change', (event) => {
        const perPageSelect = event.target?.closest?.('[data-lead-ajax-pagination] select[data-per-page-select]');
        if (!perPageSelect || !document.querySelector('[data-lead-ajax-toolbar]')) return;
        const nextUrl = perPageSelect.selectedOptions?.[0]?.dataset?.url;
        if (!nextUrl) return;
        event.stopImmediatePropagation();
        window.clearTimeout(leadSearchTimer);
        void fetchLeadsAjax(nextUrl, { pushHistory: true });
    }, true);

    // The clock can pass a visit deadline without a database write.
    function updateVisitDeadlines() {
        if (document.hidden) return;
        document.querySelectorAll('[data-step="scheduled"][data-visit-deadline]').forEach((marker) => {
            if (Number(marker.dataset.visitDeadline) > Date.now()) return;
            marker.classList.replace('journey-blue', 'journey-orange');
            marker.dataset.step = 'overdue';
            const dots = marker.closest('.lead-progress-dots');
            if (dots) {
                marker.title = 'Site visit · Visit overdue';
                dots.title = dots.title.replace('Visit scheduled', 'Visit overdue');
                dots.setAttribute('aria-label', dots.title);
                const pill = dots.closest('tr')?.querySelector('.ld-sched-pill.is-visit');
                pill?.classList.replace('is-visit', 'is-overdue');
            } else {
                const item = marker.closest('.ld-jstep-item');
                const summary = item?.querySelector('.lead-journey-sub');
                if (summary) summary.textContent = 'Visit overdue';
                const badge = item?.querySelector('.ld-vtip-head .ld-vtip-badge');
                if (badge) {
                    badge.textContent = 'Visit overdue';
                    badge.classList.replace('is-pending', 'is-overdue');
                }
            }
        });
    }
    document.addEventListener('visibilitychange', updateVisitDeadlines);
    document.addEventListener('panel:navigated', updateVisitDeadlines);

    let lastLeadTableSig = null;
    let leadPingInFlight = false;
    const isLeadPollSafe = () => {
        if (document.hidden) return false;
        const toolbar = document.querySelector('[data-lead-ajax-toolbar]');
        const results = document.querySelector('[data-lead-ajax-results]');
        if (!toolbar || !results || results.classList.contains('is-loading')) return false;
        if (document.querySelector('dialog[open], .ld-visit-tip-wrap:hover, .ld-form-tip-wrap.is-open')) return false;
        if (document.querySelector('[data-lead-row-check]:checked')) return false;
        if (document.querySelector('.ld-more-menu[open], .floating-panel, .ltb-dropdown[open]')) return false;
        const active = document.activeElement;
        if (active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA' || active.tagName === 'SELECT')) return false;
        return true;
    };

    const pingLeadsTable = async (baselineOnly = false) => {
        if (leadPingInFlight || !isLeadPollSafe()) return;
        const toolbar = document.querySelector('[data-lead-ajax-toolbar]');
        const pingUrl = toolbar?.dataset?.baseUrl || window.location.pathname;
        leadPingInFlight = true;
        try {
            const res = await fetch(pingUrl, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'X-Lead-Table-Ping': '1',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (!res.ok) return;
            const data = await res.json();
            const nextSig = typeof data?.sig === 'string' ? data.sig : null;
            if (!nextSig) return;
            if (baselineOnly || lastLeadTableSig === null) {
                lastLeadTableSig = nextSig;
                return;
            }
            if (toolbar.isConnected && nextSig !== lastLeadTableSig && isLeadPollSafe()) {
                if (await fetchLeadsAjax(window.location.href, { pushHistory: false, silent: true })) {
                    lastLeadTableSig = nextSig;
                }
            }
        } catch {
            // Ignore transient network errors during background ping.
        } finally {
            leadPingInFlight = false;
        }
    };

    applyLeadColumnsDom(readLeadColPrefs());
    stampLeadPaginationLinks();
    void pingLeadsTable(true);
    document.addEventListener('panel:navigated', () => {
        lastLeadTableSig = null;
        applyLeadColumnsDom(readLeadColPrefs());
        stampLeadPaginationLinks();
        void pingLeadsTable(true);
    });

    window.setInterval(() => {
        updateVisitDeadlines();
        void pingLeadsTable(false);
    }, 15000);
    document.addEventListener("visibilitychange", () => void pingLeadsTable());
})();

(() => {
    let activeScroller = null;
    let startX = 0;
    let startScrollLeft = 0;
    let didDrag = false;
    let suppressNextClick = false;

    document.addEventListener('mousedown', (event) => {
        if (event.button !== 0) return;
        const scroller = event.target.closest('[data-drag-scroll]');
        if (!scroller || scroller.scrollWidth <= scroller.clientWidth) return;
        if (event.target.closest('button, select, input, textarea, summary, label')) return;

        activeScroller = scroller;
        startX = event.clientX;
        startScrollLeft = scroller.scrollLeft;
        didDrag = false;
    });

    document.addEventListener('dragstart', (event) => {
        if (!activeScroller) return;
        if (event.target.closest('[draggable="true"]')) return;
        if (event.target.closest('[data-drag-scroll]')) {
            event.preventDefault();
        }
    });

    window.addEventListener('mousemove', (event) => {
        if (!activeScroller) return;
        const dx = event.clientX - startX;
        if (!didDrag && Math.abs(dx) > 5) {
            didDrag = true;
            activeScroller.classList.add('is-dragging');
        }
        if (didDrag) {
            event.preventDefault();
            activeScroller.scrollLeft = startScrollLeft - dx;
        }
    });

    const stopDrag = () => {
        if (!activeScroller) return;
        if (didDrag) {
            suppressNextClick = true;
            window.setTimeout(() => {
                suppressNextClick = false;
            }, 60);
        }
        activeScroller.classList.remove('is-dragging');
        activeScroller = null;
        didDrag = false;
    };

    window.addEventListener('mouseup', stopDrag);
    window.addEventListener('blur', stopDrag);

    document.addEventListener('click', (event) => {
        if (suppressNextClick) {
            event.preventDefault();
            event.stopPropagation();
            suppressNextClick = false;
        }
    }, true);
})();

document.addEventListener('submit', (event) => {
    if (!(event.target instanceof HTMLFormElement) || !event.target.matches('[data-submit-once]')) return;
    // Drop what an earlier, cancelled attempt may have left behind (see the mirror field below).
    event.target.querySelectorAll('input[data-submitter-mirror]').forEach((node) => node.remove());
    if (event.defaultPrevented) return;
    // A single button can ask on its own (for example Delete next to Save in the same form).
    const confirmMessage = event.submitter?.dataset.confirm || event.target.dataset.confirm;
    if (confirmMessage && !window.confirm(confirmMessage)) {
        event.preventDefault();
        return;
    }
    const button = event.submitter;
    if (button) {
        // The button is disabled below and a disabled button is left out of the request, so a named
        // button (Delete next to Save) sends its name and value through a hidden field instead.
        if (button.name) {
            const mirror = document.createElement('input');
            mirror.type = 'hidden';
            mirror.name = button.name;
            mirror.value = button.value;
            mirror.dataset.submitterMirror = '1';
            event.target.append(mirror);
        }
        if (!button.dataset.originalLabel) {
            button.dataset.originalLabel = button.textContent || '';
        }
        queueMicrotask(() => {
            button.disabled = true;
            button.textContent = 'Please wait…';
        });
    }
});

window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    document.querySelectorAll('form[data-submit-once] button[disabled], form[data-submit-once] input[type="submit"][disabled]').forEach((btn) => {
        btn.disabled = false;
        if (btn.dataset.originalLabel) {
            btn.textContent = btn.dataset.originalLabel;
        }
    });
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        document.querySelectorAll('input[type="hidden"][name="request_key"]').forEach((input) => {
            if (/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(input.value || '')) {
                input.value = crypto.randomUUID();
            }
        });
    }
});
function updateHeaderClock() {
    const clock = document.querySelector('[data-header-clock]');
    if (!clock) return;
    const now = new Date();
    const timeZone = 'Asia/Kolkata';
    clock.dateTime = now.toISOString();
    clock.querySelector('[data-clock-date]').textContent = now.toLocaleDateString('en-IN', { timeZone, weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' });
    clock.querySelector('[data-clock-time]').textContent = now.toLocaleTimeString('en-IN', { timeZone, hour: '2-digit', minute: '2-digit', hour12: true });
}
if (document.querySelector('[data-header-clock]')) {
    updateHeaderClock();
    window.setInterval(updateHeaderClock, 15000);
    document.addEventListener('visibilitychange', updateHeaderClock);
}

(() => {
    const syncLeadBulkBar = (scope) => {
        const container = scope?.closest?.('[data-lead-ajax-results]') ?? document.querySelector('[data-lead-ajax-results]');
        if (!container) return;
        const bar = container.querySelector('[data-lead-bulk-bar]');
        const countEl = container.querySelector('[data-lead-bulk-count]');
        const selectAll = container.querySelector('[data-lead-select-all]');
        const checkboxes = [...container.querySelectorAll('[data-lead-row-check]')];
        const checked = checkboxes.filter((cb) => cb.checked);

        if (selectAll) {
            selectAll.checked = checkboxes.length > 0 && checked.length === checkboxes.length;
            selectAll.indeterminate = checked.length > 0 && checked.length < checkboxes.length;
        }
        if (bar) {
            bar.hidden = checked.length === 0;
        }
        if (countEl) {
            countEl.textContent = `${checked.length} selected`;
        }
    };

    document.addEventListener('change', (event) => {
        const selectAll = event.target?.closest?.('[data-lead-select-all]');
        if (selectAll) {
            const container = selectAll.closest('[data-lead-ajax-results]');
            if (!container) return;
            container.querySelectorAll('[data-lead-row-check]').forEach((cb) => {
                cb.checked = selectAll.checked;
            });
            syncLeadBulkBar(container);
            return;
        }
        const rowCheck = event.target?.closest?.('[data-lead-row-check]');
        if (rowCheck) {
            syncLeadBulkBar(rowCheck);
        }
    });

    document.addEventListener('click', (event) => {
        const clearBtn = event.target?.closest?.('[data-lead-bulk-clear]');
        if (!clearBtn) return;
        const container = clearBtn.closest('[data-lead-ajax-results]');
        if (!container) return;
        container.querySelectorAll('[data-lead-row-check], [data-lead-select-all]').forEach((cb) => {
            cb.checked = false;
            cb.indeterminate = false;
        });
        syncLeadBulkBar(container);
    });

    document.addEventListener('submit', (event) => {
        const form = event.target?.closest?.('[data-lead-bulk-form]');
        if (!form) return;
        const container = form.closest('[data-lead-ajax-results]');
        const holder = form.querySelector('[data-lead-bulk-inputs]');
        if (!container || !holder) return;
        const selectedIds = [...container.querySelectorAll('[data-lead-row-check]:checked')].map((cb) => cb.value).filter(Boolean);
        if (selectedIds.length === 0) {
            event.preventDefault();
            return;
        }
        const confirmMsg = form.dataset.confirm;
        if (confirmMsg && !window.confirm(confirmMsg)) {
            event.preventDefault();
            return;
        }
        holder.replaceChildren(
            ...selectedIds.map((id) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'lead_ids[]';
                input.value = id;
                return input;
            })
        );
    });
})();

document.addEventListener('change', (event) => {
    const input = event.target;
    if (!input.matches?.('.visit-upload-form input[type="file"]')) return;
    const limits = { jpg: 3, jpeg: 3, png: 3, gif: 3, webp: 3, mp4: 10, mov: 10, webm: 10, pdf: 5, docx: 5, xlsx: 5 };
    let message = input.files.length > 10 ? 'Choose up to 10 files at a time.' : '';
    for (const file of input.files) {
        if (message) break;
        const parts = file.name.toLowerCase().split('.');
        const limit = limits[parts[1]];
        if (parts.length !== 2 || !parts[0].trim() || !Number.isInteger(limit)) {
            message = 'Choose a supported file with a single extension.';
        } else if (!file.size || file.size > limit * 1024 * 1024) {
            message = file.name + ' must be non-empty and at most ' + limit + ' MB.';
        }
    }
    input.setCustomValidity(message);
    const error = input.form.querySelector('[data-visit-file-error]');
    error.hidden = !message;
    error.textContent = message;
});
const selectVisitFolder = (manager, folder) => {
    const targetBtn = manager.querySelector(`[data-vm-folder="${CSS.escape(folder)}"]`)
        || manager.querySelector('[data-vm-folder]');
    if (!targetBtn) return;
    const activeFolder = targetBtn.dataset.vmFolder;
    manager.querySelectorAll('[data-vm-folder]').forEach(tile => tile.setAttribute('aria-pressed', String(tile === targetBtn)));
    manager.querySelectorAll('[data-vm-panel]').forEach(panel => {
        panel.hidden = panel.dataset.vmPanel !== activeFolder;
        if (panel.hidden) panel.querySelectorAll('video').forEach(video => video.pause());
    });
    const upload = manager.querySelector('.visit-upload-form');
    if (upload) {
        if (upload.elements.folder) upload.elements.folder.value = activeFolder;
        const dest = upload.querySelector('[data-upload-destination]');
        if (dest) dest.textContent = targetBtn.querySelector('strong')?.textContent || 'General';
    }
    const search = manager.querySelector('[data-vm-search]');
    if (search && search.value) {
        search.value = '';
        search.dispatchEvent(new Event('input', { bubbles: true }));
    }
};

document.addEventListener('click', (event) => {
    const opener = event.target.closest?.('[data-vm-open-modal]');
    if (opener) {
        const dialog = document.getElementById(opener.dataset.vmOpenModal);
        if (dialog instanceof HTMLDialogElement) {
            const manager = dialog.querySelector('[data-visit-manager]');
            if (manager) {
                selectVisitFolder(manager, opener.dataset.vmOpenFolder ?? '');
                const uploadForm = manager.querySelector('.visit-upload-form');
                if (uploadForm) {
                    const openUpload = opener.hasAttribute('data-vm-open-upload');
                    uploadForm.hidden = !openUpload;
                    manager.querySelectorAll('[data-vm-toggle=".visit-upload-form"]').forEach(btn => {
                        btn.setAttribute('aria-expanded', String(openUpload));
                    });
                }
            }
            if (!dialog.open) dialog.showModal();
            if (opener.hasAttribute('data-vm-open-upload')) {
                dialog.querySelector('.visit-upload-form input[type="file"]')?.focus({ preventScroll: true });
            }
        }
        return;
    }

    const viewBtn = event.target.closest?.('[data-vm-view]');
    if (viewBtn) {
        const manager = viewBtn.closest('[data-visit-manager]');
        const main = manager?.querySelector('.vm-drive-main');
        if (main) {
            main.dataset.view = viewBtn.dataset.vmView;
            manager.querySelectorAll('[data-vm-view]').forEach(btn => {
                btn.setAttribute('aria-pressed', String(btn === viewBtn));
            });
        }
        return;
    }

    const button = event.target.closest?.('[data-vm-folder], [data-vm-toggle]');
    const manager = button?.closest('[data-visit-manager]');
    if (!manager) return;

    if (button.hasAttribute('data-vm-toggle')) {
        const selector = button.dataset.vmToggle;
        const form = button.closest('[data-vm-panel]')?.querySelector(selector) || manager.querySelector(selector);
        if (!form) return;
        form.hidden = !form.hidden;
        manager.querySelectorAll(`[data-vm-toggle="${selector}"]`).forEach(btn => {
            btn.setAttribute('aria-expanded', String(!form.hidden));
        });
        if (!form.hidden) {
            const input = form.querySelector('input:not([type="hidden"])');
            input?.focus({ preventScroll: true });
            form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            if (input?.type === 'file' && button.closest('.vm-drive-empty')) {
                input.click();
            }
        }
        return;
    }

    if (button.getAttribute('aria-pressed') === 'true') return;
    selectVisitFolder(manager, button.dataset.vmFolder ?? '');
});

document.addEventListener('input', (event) => {
    const search = event.target.closest?.('[data-vm-search]');
    if (!search) return;
    const manager = search.closest('[data-visit-manager]');
    const activePanel = manager?.querySelector('[data-vm-panel]:not([hidden])');
    if (!activePanel) return;
    const query = search.value.trim().toLowerCase();
    const cards = activePanel.querySelectorAll('.vm-drive-card');
    let visible = 0;
    cards.forEach(card => {
        const match = !query || (card.dataset.fileName || '').includes(query);
        card.hidden = !match;
        if (match) visible++;
    });
    const empty = activePanel.querySelector('.vm-search-empty');
    if (empty) empty.hidden = visible > 0 || cards.length === 0;
});

document.addEventListener('close', (event) => {
    if (event.target instanceof HTMLDialogElement && event.target.classList.contains('vm-drive-modal')) {
        event.target.querySelectorAll('video').forEach(video => video.pause());
    }
}, true);

const activateSvTab = (container, tabKey) => {
    if (!container || !tabKey) return;
    const tabs = container.querySelectorAll('[data-sv-tab]');
    const panels = container.querySelectorAll('[data-sv-tabpanel]');
    if (!Array.from(tabs).some(t => t.dataset.svTab === tabKey)) return;
    tabs.forEach(tab => tab.setAttribute('aria-selected', String(tab.dataset.svTab === tabKey)));
    panels.forEach(panel => { panel.hidden = panel.dataset.svTabpanel !== tabKey; });
    // On a phone the tabs are one line that slides: the chosen one is brought into view.
    const strip = container.querySelector('.sv-sm-tabs');
    const chosen = strip?.querySelector('[data-sv-tab][aria-selected="true"]');
    if (chosen && strip.scrollWidth > strip.clientWidth) strip.scrollLeft = chosen.parentElement.offsetLeft - strip.offsetLeft - 40;
};

document.addEventListener('click', (event) => {
    const editLabelBtn = event.target.closest?.('[data-vq-edit-label]');
    if (editLabelBtn) {
        const row = editLabelBtn.closest('[data-vq-question-row]');
        const labelEl = row?.querySelector('[data-vq-label-text]');
        const inputEl = row?.querySelector('[data-vq-label-input]');
        if (labelEl && inputEl) {
            const editing = inputEl.hidden;
            inputEl.hidden = !editing;
            labelEl.hidden = editing;
            if (editing) {
                inputEl.focus();
                inputEl.select();
            } else {
                labelEl.textContent = inputEl.value.trim() || labelEl.textContent;
            }
        }
        return;
    }

    const delExistingBtn = event.target.closest?.('[data-vq-delete-existing]');
    if (delExistingBtn) {
        const form = delExistingBtn.closest('form');
        const row = delExistingBtn.closest('[data-vq-question-row]');
        const removedBox = form?.querySelector('[data-vq-removed-inputs]');
        if (row && removedBox) {
            const idx = delExistingBtn.dataset.vqDeleteExisting;
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'removed_questions[]';
            hidden.value = idx;
            removedBox.append(hidden);
            row.remove();
        }
        return;
    }

    const addQ = event.target.closest?.('[data-vq-add-question]');
    if (addQ) {
        const form = addQ.closest('form');
        const list = form?.querySelector('[data-vq-extra-list]');
        if (!list) return;
        const idx = Number(list.dataset.nextIdx || 0);
        list.dataset.nextIdx = String(idx + 1);
        const row = document.createElement('div');
        row.className = 'sv-vq-extra-card';
        row.innerHTML = `<div class="sv-vq-extra-top"><input type="text" name="extra_questions[${idx}][label]" maxlength="255" placeholder="Question label (e.g. Balcony grill type)" aria-label="New question" required><select name="extra_questions[${idx}][type]" data-vq-extra-type aria-label="Field type"><option value="text">Short text</option><option value="textarea">Multi-line textarea</option><option value="number">Number</option><option value="date">Date</option><option value="select">Dropdown choices</option></select><button type="button" class="button sv-vq-extra-remove" data-vq-remove-extra aria-label="Remove question"></button></div><input type="text" class="sv-vq-extra-options" name="extra_questions[${idx}][options]" maxlength="1500" placeholder="Dropdown choices (comma separated, e.g. Option A, Option B)" data-vq-extra-options hidden><input type="text" class="sv-vq-extra-answer" name="extra_questions[${idx}][answer]" maxlength="4000" placeholder="Answer (optional)" aria-label="Answer">`;
        row.querySelector('[data-vq-remove-extra]').append(icon('close'));
        list.append(row);
        row.querySelector('input')?.focus();
        return;
    }
    const removeQ = event.target.closest?.('[data-vq-remove-extra]');
    if (removeQ) {
        removeQ.closest('.sv-vq-extra-card')?.remove();
        return;
    }

    const tabBtn = event.target.closest?.('[data-sv-tab]');
    if (!tabBtn) return;
    activateSvTab(tabBtn.closest('[data-sv-tabs]'), tabBtn.dataset.svTab);
});

document.addEventListener('change', (event) => {
    const typeSelect = event.target.closest?.('[data-vq-extra-type]');
    if (!typeSelect) return;
    const card = typeSelect.closest('.sv-vq-extra-card');
    const optionsInput = card?.querySelector('[data-vq-extra-options]');
    const answerInput = card?.querySelector('.sv-vq-extra-answer');
    const isSelect = typeSelect.value === 'select';
    if (optionsInput) {
        optionsInput.hidden = !isSelect;
        optionsInput.required = isSelect;
    }
    if (answerInput) {
        // A new field each time: a date field on the page has its own button in front of it.
        const field = document.createElement('input');
        Object.assign(field, { type: ['number', 'date'].includes(typeSelect.value) ? typeSelect.value : 'text', name: answerInput.name, className: 'sv-vq-extra-answer', maxLength: 4000, placeholder: 'Answer (optional)' });
        field.setAttribute('aria-label', 'Answer');
        (answerInput.closest('.dtp') ?? answerInput).replaceWith(field);
    }
});

const setAudioStatus = (box, tone, text) => {
    const statusEl = box?.querySelector('[data-vq-audio-status]');
    if (!statusEl) return;
    statusEl.hidden = !text;
    statusEl.dataset.tone = tone;
    statusEl.textContent = text;
};

const polishRemarkWithAura = async (box) => {
    const url = box?.dataset.auraTranscribeUrl;
    const textarea = box?.querySelector('[data-vq-remark-input]');
    if (!url || !textarea) return;
    const raw = textarea.value.trim();
    if (!raw) {
        setAudioStatus(box, 'error', 'Pehle voice record karein ya thoda text likhein.');
        return;
    }
    setAudioStatus(box, 'info', 'Aura AI is polishing your remark...');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || box.closest('form')?.querySelector('input[name="_token"]')?.value || '';
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
            },
            body: JSON.stringify({ polish_text: raw }),
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok || !json.ok || !json.transcript) {
            throw new Error(json.message || 'Aura AI could not polish this remark.');
        }
        textarea.value = json.transcript;
        textarea.focus();
        setAudioStatus(box, 'success', 'Polished by Aura AI. Click Save remark to save.');
    } catch (err) {
        setAudioStatus(box, 'error', err?.message || 'Aura AI polish failed.');
    }
};

const notSavedByCommand = (json) => (Array.isArray(json?.skipped) ? json.skipped.filter((item) => typeof item === 'string' && item !== '') : []);

const renderCommandResult = (box, json) => {
    const resBox = box?.querySelector('[data-vq-command-result]');
    if (!resBox) return;
    resBox.innerHTML = '';
    if (!json) {
        resBox.hidden = true;
        return;
    }
    resBox.hidden = false;
    const summary = document.createElement('strong');
    summary.textContent = json.summary || 'Done.';
    resBox.append(summary);
    if (Array.isArray(json.applied) && json.applied.length > 0) {
        const ul = document.createElement('ul');
        json.applied.forEach((item) => {
            const li = document.createElement('li');
            li.textContent = item;
            ul.append(li);
        });
        resBox.append(ul);
    }
    // What was not saved, and why; the summary already names some of it.
    const left = notSavedByCommand(json).filter((item) => !(json.summary || '').includes(item));
    if (left.length > 0) {
        const ul = document.createElement('ul');
        left.forEach((item) => {
            const li = document.createElement('li');
            li.textContent = `Not saved: ${item}`;
            ul.append(li);
        });
        resBox.append(ul);
    }
};

const postVisitCommand = async (box, fields, fallback) => {
    const fd = new FormData();
    Object.entries(fields).forEach(([name, value]) => (Array.isArray(value) ? fd.append(name, ...value) : fd.append(name, value)));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || box.closest('form')?.querySelector('input[name="_token"]')?.value || '';
    const res = await fetch(box.dataset.auraCommandUrl, {
        method: 'POST',
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
        },
        body: fd,
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok || !json.ok) throw new Error(json.message || fallback);
    return json;
};

const showVisitAgain = (box, json, text) => {
    // Time to read what was not saved before the page shows the visit again.
    const pause = notSavedByCommand(json).length > 0 ? 6500 : 0;
    const parentModal = box.closest('#sv-workspace-modal');
    if (parentModal instanceof HTMLDialogElement) {
        parentModal.dataset.dirty = '1';
        setAudioStatus(box, 'success', `${text} Updating workspace...`);
        setTimeout(() => {
            void loadSiteVisitModal(json.redirect_url || parentModal.querySelector('[data-sv-workspace-root]')?.dataset.svCurrentUrl || window.location.href);
        }, 450 + pause);
    } else {
        setAudioStatus(box, 'success', `${text} Refreshing...`);
        setTimeout(() => {
            window.location.assign(json.redirect_url || window.location.href);
        }, 650 + pause);
    }
};

// What the command would change. Nothing is saved before "Save these changes" is pressed.
const renderCommandPlan = (box, json) => {
    const resBox = box?.querySelector('[data-vq-command-result]');
    if (!resBox) return;
    resBox.innerHTML = '';
    resBox.hidden = false;
    const heading = document.createElement('strong');
    heading.textContent = 'Please check. This will change on the visit:';
    const list = document.createElement('ul');
    json.planned.forEach((change) => {
        const li = document.createElement('li');
        li.textContent = change.text;
        li.toggleAttribute('data-deletes', Boolean(change.deletes));
        list.append(li);
    });
    notSavedByCommand(json).forEach((item) => {
        const li = document.createElement('li');
        li.textContent = `Left out: ${item}`;
        list.append(li);
    });
    const buttons = document.createElement('div');
    buttons.className = 'sv-audio-form-footer';
    const cancel = document.createElement('button');
    Object.assign(cancel, { type: 'button', className: 'button', textContent: 'Cancel' });
    const save = document.createElement('button');
    Object.assign(save, { type: 'button', className: 'button button-primary', textContent: 'Save these changes' });
    cancel.addEventListener('click', () => {
        renderCommandResult(box, null);
        setAudioStatus(box, 'info', 'Nothing was changed.');
    });
    save.addEventListener('click', async () => {
        save.disabled = true;
        cancel.disabled = true;
        setAudioStatus(box, 'info', 'Saving...');
        try {
            const saved = await postVisitCommand(box, { confirm: json.confirm }, 'Aura could not save this. Please try again.');
            renderCommandResult(box, saved);
            showVisitAgain(box, saved, 'Saved on this visit!');
        } catch (err) {
            save.disabled = false;
            cancel.disabled = false;
            setAudioStatus(box, 'error', err?.message || 'Aura could not save this. Please try again.');
        }
    });
    buttons.append(cancel, save);
    resBox.append(heading, list, buttons);
    setAudioStatus(box, 'info', 'Nothing is saved yet.');
};

const undoVisitCommand = async (button) => {
    const box = button.closest('[data-vq-audio-box]');
    if (!box) return;
    button.disabled = true;
    setAudioStatus(box, 'info', 'Undoing the last command...');
    try {
        const json = await postVisitCommand(box, { undo: '1' }, 'Aura could not undo this. Please try again.');
        showVisitAgain(box, json, 'Undone.');
    } catch (err) {
        button.disabled = false;
        setAudioStatus(box, 'error', err?.message || 'Aura could not undo this. Please try again.');
    }
};

const executeVisitAuraCommand = async (box, { blob = null, filename = null, commandText = null } = {}) => {
    const url = box?.dataset.auraCommandUrl;
    const textarea = box?.querySelector('[data-vq-remark-input]');
    const runBtn = box?.querySelector('[data-vq-run-command]');
    if (!url || !textarea) return;

    if (blob && blob.size > 10 * 1024 * 1024) {
        setAudioStatus(box, 'error', 'Audio file must be 10 MB or smaller.');
        return;
    }
    const text = (commandText ?? textarea.value).trim();
    if (!blob && !text) {
        setAudioStatus(box, 'error', 'Voice record/upload karein ya command box mein instruction likhein.');
        return;
    }

    renderCommandResult(box, null);
    setAudioStatus(box, 'info', blob ? 'Aura AI is listening to your command...' : 'Aura AI is reading your command...');
    if (runBtn) runBtn.disabled = true;

    try {
        const json = await postVisitCommand(box, {
            ...(blob ? { audio: [blob, filename || 'voice-command.webm'] } : { command: text }),
            ...(box.querySelector('[data-vq-auto-execute]')?.checked ? { auto: '1' } : {}),
        }, 'Aura AI could not execute this command.');
        if (json.transcript) {
            textarea.value = json.transcript;
        }
        if (!json.in_scope) {
            setAudioStatus(box, 'error', json.summary || 'Out-of-scope request blocked.');
            return;
        }
        if (json.confirm) {
            renderCommandPlan(box, json);
            return;
        }
        renderCommandResult(box, json);
        if (Array.isArray(json.applied) && json.applied.length > 0) {
            showVisitAgain(box, json, 'Applied to this visit!');
        } else {
            setAudioStatus(box, 'info', json.summary || 'No matching changes were applied.');
        }
    } catch (err) {
        setAudioStatus(box, 'error', err?.message || 'Aura AI command failed.');
    } finally {
        if (runBtn) runBtn.disabled = false;
    }
};

const transcribeVisitAudio = async (box, blob, filename) => {
    const autoExec = box?.querySelector('[data-vq-auto-execute]')?.checked;
    if (autoExec && box?.dataset.auraCommandUrl) {
        await executeVisitAuraCommand(box, { blob, filename });
        return;
    }
    const url = box?.dataset.auraTranscribeUrl;
    const textarea = box?.querySelector('[data-vq-remark-input]');
    if (!url || !textarea) return;
    if (blob.size > 10 * 1024 * 1024) {
        setAudioStatus(box, 'error', 'Audio file must be 10 MB or smaller.');
        return;
    }
    setAudioStatus(box, 'info', 'Aura AI is transcribing audio...');
    const fd = new FormData();
    fd.append('audio', blob, filename || 'voice-note.webm');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || box.closest('form')?.querySelector('input[name="_token"]')?.value || '';
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
            },
            body: fd,
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok || !json.ok || !json.transcript) {
            throw new Error(json.message || 'Aura AI could not transcribe this audio.');
        }
        const existing = textarea.value.trim();
        textarea.value = existing ? `${existing}\n${json.transcript}` : json.transcript;
        textarea.focus();
        setAudioStatus(box, 'success', 'Transcribed! Click "Run Aura command" or "Save plain remark".');
    } catch (err) {
        setAudioStatus(box, 'error', err?.message || 'Audio transcription failed.');
    }
};

document.addEventListener('change', (event) => {
    const fileInput = event.target.closest?.('[data-vq-audio-file]');
    if (!fileInput || !fileInput.files?.[0]) return;
    const file = fileInput.files[0];
    const box = fileInput.closest('[data-vq-audio-box]');
    fileInput.value = '';
    void transcribeVisitAudio(box, file, file.name);
});

// Why the microphone did not open, in words that say what to do. An empty text: another way to record may still work.
const microphoneRefusal = (error) => {
    const policy = document.permissionsPolicy ?? document.featurePolicy;
    if (policy?.allowsFeature?.('microphone') === false) {
        return 'Recording is closed on this page. Reload the page and try again, or use Upload audio.';
    }
    switch (error?.name) {
        case 'NotAllowedError':
        case 'SecurityError':
            return 'Your browser does not let this site use the microphone. Allow it in the site settings next to the address, then press Record voice again. Or use Upload audio.';
        case 'NotFoundError':
            return 'No microphone was found on this device. Use Upload audio or type your command below.';
        case 'NotReadableError':
        case 'AbortError':
            return 'The microphone did not start. Another app may be using it. Close that app and try again, or use Upload audio.';
        default:
            return '';
    }
};

let activeVqSpeech = null;
let activeVqRecorder = null;
let activeVqRecordBtn = null;

document.addEventListener('click', async (event) => {
    const runCmdBtn = event.target.closest?.('[data-vq-run-command]');
    if (runCmdBtn) {
        void executeVisitAuraCommand(runCmdBtn.closest('[data-vq-audio-box]'));
        return;
    }

    const undoBtn = event.target.closest?.('[data-vq-undo]');
    if (undoBtn) {
        void undoVisitCommand(undoBtn);
        return;
    }

    const polishBtn = event.target.closest?.('[data-vq-ai-polish]');
    if (polishBtn) {
        void polishRemarkWithAura(polishBtn.closest('[data-vq-audio-box]'));
        return;
    }

    const recordBtn = event.target.closest?.('[data-vq-audio-record]');
    if (!recordBtn) return;
    const box = recordBtn.closest('[data-vq-audio-box]');
    const textarea = box?.querySelector('[data-vq-remark-input]');
    const labelEl = recordBtn.querySelector('[data-vq-record-label]');
    const autoExec = box?.querySelector('[data-vq-auto-execute]')?.checked;

    if (activeVqSpeech && activeVqRecordBtn === recordBtn) {
        activeVqSpeech.stop();
        return;
    }
    if (activeVqRecorder && activeVqRecordBtn === recordBtn) {
        activeVqRecorder.stop();
        return;
    }
    if (activeVqSpeech) activeVqSpeech.stop();
    if (activeVqRecorder) activeVqRecorder.stop();

    // Prefer MediaRecorder direct audio to Gemini/Whisper when available so Hindi/Hinglish/English audio is processed natively
    if (navigator.mediaDevices?.getUserMedia && typeof MediaRecorder !== 'undefined') {
        let stream = null;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const mimeType = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '';
            const recorder = mimeType ? new MediaRecorder(stream, { mimeType }) : new MediaRecorder(stream);
            const chunks = [];
            activeVqRecorder = recorder;
            activeVqRecordBtn = recordBtn;
            recordBtn.classList.add('is-recording');
            if (labelEl) labelEl.textContent = autoExec ? 'Stop & execute' : 'Stop & transcribe';
            setAudioStatus(box, 'info', 'Recording voice... Speak your remark or questionnaire command, then click Stop.');
            recorder.ondataavailable = (e) => { if (e.data?.size) chunks.push(e.data); };
            recorder.onstop = () => {
                stream.getTracks().forEach(t => t.stop());
                recordBtn.classList.remove('is-recording');
                if (labelEl) labelEl.textContent = 'Record voice';
                activeVqRecorder = null;
                activeVqRecordBtn = null;
                if (chunks.length) {
                    const blob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
                    void transcribeVisitAudio(box, blob, blob.type.includes('mp4') ? 'site-visit-command.m4a' : 'site-visit-command.webm');
                }
            };
            recorder.start();
            return;
        } catch (error) {
            stream?.getTracks().forEach((track) => track.stop());
            activeVqRecorder = null;
            activeVqRecordBtn = null;
            recordBtn.classList.remove('is-recording');
            if (labelEl) labelEl.textContent = 'Record voice';
            const refusal = microphoneRefusal(error);
            if (refusal) {
                setAudioStatus(box, 'error', refusal);
                return;
            }
            // Fall through to SpeechRecognition if MediaRecorder fails
        }
    }

    const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (SpeechRec && textarea) {
        try {
            const recognition = new SpeechRec();
            recognition.lang = 'en-IN';
            recognition.continuous = true;
            recognition.interimResults = true;
            let finalText = '';
            activeVqSpeech = recognition;
            activeVqRecordBtn = recordBtn;
            recordBtn.classList.add('is-recording');
            if (labelEl) labelEl.textContent = 'Stop recording';
            setAudioStatus(box, 'info', 'Listening... Speak clearly, then click "Stop recording".');

            recognition.onresult = (e) => {
                let interim = '';
                for (let i = e.resultIndex; i < e.results.length; i++) {
                    const piece = e.results[i][0]?.transcript || '';
                    if (e.results[i].isFinal) finalText += piece + ' ';
                    else interim += piece;
                }
                textarea.value = (finalText + interim).trim();
            };
            recognition.onerror = (e) => {
                setAudioStatus(box, 'error', microphoneRefusal({ name: { 'not-allowed': 'NotAllowedError', 'service-not-allowed': 'NotAllowedError', 'audio-capture': 'NotFoundError' }[e.error] })
                    || (e.error === 'no-speech' ? 'Nothing was heard. Press Record voice and speak again.' : 'Your voice could not be recorded. Use Upload audio or type your command below.'));
            };
            recognition.onend = () => {
                recordBtn.classList.remove('is-recording');
                if (labelEl) labelEl.textContent = 'Record voice';
                activeVqSpeech = null;
                activeVqRecordBtn = null;
                if (finalText.trim()) {
                    if (autoExec) {
                        void executeVisitAuraCommand(box, { commandText: finalText.trim() });
                    } else {
                        setAudioStatus(box, 'success', 'Voice transcribed! Click "Run Aura command" or "Save plain remark".');
                    }
                }
            };
            recognition.start();
            return;
        } catch {
            // ignore
        }
    }

    setAudioStatus(box, 'error', 'Microphone recording requires HTTPS or localhost. Use Upload audio or type your command below.');
});

const syncSvTabFromHash = () => {
    const hash = location.hash;
    const map = {
        '#visit-crm': 'crm',
        '#visit-measurements': 'measurements',
        '#visit-questionnaires': 'questionnaires',
        '#visit-remarks': 'remarks',
        '#visit-files': 'files',
    };
    if (!map[hash]) return;
    const container = document.querySelector('[data-sv-tabs]');
    if (container) activateSvTab(container, map[hash]);
};
syncSvTabFromHash();
window.addEventListener('hashchange', syncSvTabFromHash);

const ensureSiteVisitModalDialog = () => {
    let dialog = document.getElementById('sv-workspace-modal');
    if (!(dialog instanceof HTMLDialogElement)) {
        dialog = document.createElement('dialog');
        dialog.id = 'sv-workspace-modal';
        dialog.className = 'sv-sm-dialog';
        dialog.setAttribute('aria-label', 'Site Visit Workspace');
        dialog.setAttribute('closedby', 'any');
        dialog.innerHTML = '<div class="sv-sm-dialog-mount" data-sv-modal-mount></div>';
        document.body.append(dialog);
    }
    return dialog;
};

let svModalAbort = null;
const loadSiteVisitModal = async (rawUrl, preferredTab = null) => {
    const dialog = ensureSiteVisitModalDialog();
    const mount = dialog.querySelector('[data-sv-modal-mount]');
    if (!mount) return false;

    const hashIdx = rawUrl.indexOf('#');
    const hash = hashIdx >= 0 ? rawUrl.slice(hashIdx) : '';
    const cleanUrl = hashIdx >= 0 ? rawUrl.slice(0, hashIdx) : rawUrl;
    const fetchUrl = new URL(cleanUrl, window.location.origin);
    fetchUrl.searchParams.set('modal', '1');

    if (!dialog.open) {
        mount.innerHTML = '<div class="sv-sm-loading"><span class="sv-sm-spinner" aria-hidden="true"></span><p>Loading site visit workspace...</p></div>';
        dialog.showModal();
    } else {
        mount.classList.add('is-refreshing');
    }

    svModalAbort?.abort();
    svModalAbort = new AbortController();

    try {
        const res = await fetch(fetchUrl.toString(), {
            headers: {
                'Accept': 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Visit-Modal': '1',
            },
            signal: svModalAbort.signal,
        });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const html = await res.text();
        mount.innerHTML = html;
        mount.classList.remove('is-refreshing');
        dialog.dispatchEvent(new CustomEvent('drawer:loaded', { bubbles: true }));

        const root = mount.querySelector('[data-sv-tabs]');
        const hashMap = {
            '#visit-crm': 'crm',
            '#visit-measurements': 'measurements',
            '#visit-questionnaires': 'questionnaires',
            '#visit-remarks': 'remarks',
            '#visit-files': 'files',
        };
        const explicitSection = fetchUrl.searchParams.get('section');
        const tabFromUrl = explicitSection === 'measurements' ? 'measurements'
            : explicitSection === 'questionnaires' ? 'questionnaires'
            : explicitSection === 'remarks' ? 'remarks'
            : explicitSection === 'files' ? 'files'
            : explicitSection === 'crm' ? 'crm'
            : (hashMap[hash] || null);
        const targetTab = tabFromUrl || preferredTab;
        if (root && targetTab) {
            activateSvTab(root, targetTab);
        }
        return true;
    } catch (err) {
        if (err?.name === 'AbortError') return true;
        mount.classList.remove('is-refreshing');
        window.location.assign(rawUrl);
        return false;
    }
};

document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    const openLink = event.target.closest?.('a[data-sv-modal-open]');
    if (openLink) {
        event.preventDefault();
        event.stopPropagation();
        openLink.closest('details.ld-more-menu')?.removeAttribute('open');
        void loadSiteVisitModal(openLink.href);
        return;
    }

    const jumpEl = event.target.closest?.('[data-sv-jump]');
    if (jumpEl) {
        const root = jumpEl.closest('[data-sv-tabs]');
        if (root) {
            event.preventDefault();
            activateSvTab(root, jumpEl.dataset.svJump);
            if (jumpEl.dataset.svFocus) {
                root.querySelector(jumpEl.dataset.svFocus)?.focus();
            }
            return;
        }
    }

    const modal = event.target.closest?.('#sv-workspace-modal');
    if (!modal) {
        return;
    }

    const navLink = event.target.closest?.('a[data-sv-modal-nav], .sv-crm-pager a, .sv-client-pagination a');
    if (navLink && navLink.href && !navLink.hasAttribute('target')) {
        event.preventDefault();
        const activeTab = modal.querySelector('[data-sv-tab][aria-selected="true"]')?.dataset.svTab || null;
        void loadSiteVisitModal(navLink.href, activeTab);
    }
});

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented) return;
    let modal = form.closest('#sv-workspace-modal');
    const openInModalUrl = form.getAttribute('data-sv-open-in-modal');
    if (!modal && !openInModalUrl) return;

    event.preventDefault();
    const innerDialog = form.closest('dialog:not(#sv-workspace-modal)');
    if (innerDialog instanceof HTMLDialogElement && innerDialog.open) {
        innerDialog.close();
    }

    if (!modal) {
        modal = ensureSiteVisitModalDialog();
        const freshMount = modal.querySelector('[data-sv-modal-mount]');
        if (freshMount && !modal.open) {
            freshMount.innerHTML = '<div class="sv-sm-loading"><span class="sv-sm-spinner" aria-hidden="true"></span><p>Updating site visit...</p></div>';
            modal.showModal();
        }
    }

    const mount = modal.querySelector('[data-sv-modal-mount]');
    const currentUrl = modal.querySelector('[data-sv-workspace-root]')?.dataset.svCurrentUrl || openInModalUrl || form.action;
    const activeTab = modal.querySelector('[data-sv-tab][aria-selected="true"]')?.dataset.svTab || null;
    mount?.classList.add('is-refreshing');

    try {
        const fd = new FormData(form);
        fd.set('modal', '1');
        const res = await fetch(form.action, {
            method: (form.getAttribute('method') || 'POST').toUpperCase(),
            headers: {
                'Accept': 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Visit-Modal': '1',
            },
            body: fd,
            redirect: 'follow',
        });
        const html = await res.text();
        if (res.ok && html.includes('data-sv-workspace-root') && mount) {
            mount.innerHTML = html;
            mount.classList.remove('is-refreshing');
            modal.dispatchEvent(new CustomEvent('drawer:loaded', { bubbles: true }));
            const root = mount.querySelector('[data-sv-tabs]');
            const redirectedUrl = new URL(res.url, window.location.origin);
            const explicitSection = redirectedUrl.searchParams.get('section');
            if (root && !explicitSection && activeTab) {
                activateSvTab(root, activeTab);
            }
            modal.dataset.dirty = '1';
        } else {
            await loadSiteVisitModal(currentUrl, activeTab);
            modal.dataset.dirty = '1';
        }
    } catch {
        await loadSiteVisitModal(currentUrl, activeTab);
    } finally {
        form.querySelectorAll('button[disabled], input[type="submit"][disabled]').forEach((btn) => {
            btn.disabled = false;
            if (btn.dataset.originalLabel) {
                btn.textContent = btn.dataset.originalLabel;
            }
        });
    }
});

document.addEventListener('change', (event) => {
    const form = event.target.closest?.('[data-sv-confirm-form]');
    if (!form) return;
    const status = form.querySelector('[data-sv-confirm-status]:checked')?.value || 'confirmed';
    const reschedBox = form.querySelector('[data-sv-confirm-reschedule]');
    const reschedDt = form.querySelector('[data-sv-reschedule-dt]');
    const reschedLoc = form.querySelector('[data-sv-reschedule-loc]');
    const submitBtn = form.querySelector('[data-sv-confirm-submit]');
    const isReschedule = status === 'reschedule';

    if (reschedBox) reschedBox.hidden = !isReschedule;
    if (reschedDt) {
        reschedDt.disabled = !isReschedule;
        reschedDt.required = isReschedule;
    }
    if (reschedLoc) {
        reschedLoc.disabled = !isReschedule;
        reschedLoc.required = isReschedule;
    }
    if (submitBtn) {
        submitBtn.textContent = status === 'reschedule'
            ? 'Reschedule visit'
            : (status === 'cancelled' ? 'Cancel visit' : 'Save confirmation');
    }
});

// ── Site Visit Formula-Driven Measurements Repeater ─────────────────────────
function syncMeasurementRow(row) {
    const formulaSel = row.querySelector('[data-sv-meas-formula]');
    const unitSel = row.querySelector('[data-sv-meas-unit]');
    if (!formulaSel || !unitSel) return;

    const formulaKey = formulaSel.value || 'area_lw';
    const formulaOpt = formulaSel.selectedOptions?.[0];
    const fields = (formulaOpt?.dataset.fields || 'length,width,qty').split(',').filter(Boolean);
    const expr = formulaOpt?.dataset.expression || '';
    const unitImp = formulaOpt?.dataset.unitImp || 'sq.ft';
    const unitMet = formulaOpt?.dataset.unitMet || 'sq.m';

    const unitKey = unitSel.value || 'ft';
    const unitOpt = unitSel.selectedOptions?.[0];
    const unitSystem = unitOpt?.dataset.system || 'imperial';
    const unitFactor = Number(unitOpt?.dataset.factor || 1);
    const outUnit = unitSystem === 'metric' ? unitMet : unitImp;

    const unitWrap = row.querySelector('[data-sv-meas-unit-wrap]');
    if (unitWrap) {
        unitWrap.hidden = formulaKey === 'count';
    }

    row.querySelectorAll('[data-sv-meas-field]').forEach((wrap) => {
        const key = wrap.dataset.svMeasField;
        const active = fields.includes(key);
        wrap.hidden = !active;
        const input = wrap.querySelector('input');
        if (input) {
            input.disabled = !active;
            input.required = active && (key === 'length' || key === 'width' || key === 'height');
        }
    });

    row.querySelectorAll('[data-sv-meas-unit-tag]').forEach((el) => {
        el.textContent = unitKey;
    });
    row.querySelectorAll('[data-sv-meas-area-tag]').forEach((el) => {
        el.textContent = unitSystem === 'metric' ? 'sq.m' : 'sq.ft';
    });

    const exprEl = row.querySelector('[data-sv-meas-expr]');
    if (exprEl) exprEl.textContent = expr;

    const readVal = (name) => {
        const el = row.querySelector(`[data-sv-meas-input="${name}"]`);
        if (!el || el.disabled) return 0;
        const num = parseFloat(el.value);
        return Number.isFinite(num) && num > 0 ? num : 0;
    };

    const l = readVal('length') * unitFactor;
    const w = readVal('width') * unitFactor;
    const h = readVal('height') * unitFactor;
    const d = readVal('deduction');
    const qtyEl = row.querySelector('[data-sv-meas-input="qty"]');
    const qtyRaw = qtyEl && !qtyEl.disabled ? parseFloat(qtyEl.value) : 1;
    const n = Number.isFinite(qtyRaw) && qtyRaw > 0 ? qtyRaw : (formulaKey === 'count' ? 0 : 1);

    let raw = 0;
    switch (formulaKey) {
        case 'area_lw': raw = l * w * n; break;
        case 'area_lh': raw = l * h * n; break;
        case 'wall_net': raw = Math.max(0, (l * h) - d) * n; break;
        case 'four_walls': raw = Math.max(0, (2 * (l + w) * h) - d); break;
        case 'running_length': raw = l * n; break;
        case 'perimeter': raw = 2 * (l + w) * n; break;
        case 'volume': raw = l * w * h * n; break;
        case 'count': raw = n; break;
        default: raw = l * w * n; break;
    }

    const val = Math.round(raw * 100) / 100;
    row.dataset.calcValue = String(val);
    row.dataset.calcUnit = outUnit;

    const resultEl = row.querySelector('[data-sv-meas-result]');
    if (resultEl) {
        resultEl.textContent = `${val.toFixed(2)} ${outUnit}`;
    }
}

function syncMeasurementFormTotals(form) {
    const totals = new Map();
    form.querySelectorAll('[data-sv-meas-row]').forEach((row) => {
        const v = parseFloat(row.dataset.calcValue || '0');
        const u = row.dataset.calcUnit || 'sq.ft';
        if (Number.isFinite(v) && v > 0) {
            totals.set(u, (totals.get(u) || 0) + v);
        }
    });
    const out = form.querySelector('[data-sv-meas-grand-total]');
    if (!out) return;
    if (totals.size === 0) {
        out.hidden = true;
        out.textContent = '';
        return;
    }
    const parts = [];
    totals.forEach((sum, unit) => {
        parts.push(`${sum.toFixed(2)} ${unit}`);
    });
    out.hidden = false;
    out.textContent = `Total: ${parts.join(' · ')}`;
}

function reindexMeasurementRows(form) {
    const rows = [...form.querySelectorAll('[data-sv-meas-rows] > [data-sv-meas-row]')];
    rows.forEach((row, idx) => {
        const num = row.querySelector('[data-sv-meas-row-num]');
        if (num) num.textContent = `#${idx + 1}`;
        row.querySelectorAll('[name]').forEach((field) => {
            const name = field.getAttribute('name') || '';
            if (name.startsWith('items[')) {
                field.setAttribute('name', name.replace(/^items\[[^\]]+\]/, `items[${idx}]`));
            } else if (name.startsWith('item_photos[')) {
                field.setAttribute('name', `item_photos[${idx}]`);
            }
        });
        const removeBtn = row.querySelector('[data-sv-meas-remove]');
        if (removeBtn) {
            removeBtn.disabled = rows.length <= 1;
        }
    });
}

function initSiteVisitMeasurements(scope = document) {
    scope?.querySelectorAll?.('[data-sv-meas-form]').forEach((form) => {
        reindexMeasurementRows(form);
        form.querySelectorAll('[data-sv-meas-row]').forEach((row) => syncMeasurementRow(row));
        syncMeasurementFormTotals(form);
    });
}

document.addEventListener('click', (event) => {
    const roomChip = event.target.closest?.('[data-sv-meas-room-chip]');
    if (roomChip) {
        const form = roomChip.closest('[data-sv-meas-form]');
        const roomInput = form?.querySelector('[data-sv-meas-room-input]');
        if (roomInput) {
            roomInput.value = roomChip.dataset.svMeasRoomChip || '';
            roomInput.focus();
            form.querySelectorAll('[data-sv-meas-room-chip]').forEach((c) => {
                c.classList.toggle('is-active', c === roomChip);
            });
        }
        return;
    }

    const addBtn = event.target.closest?.('[data-sv-meas-add]');
    if (addBtn) {
        const form = addBtn.closest('[data-sv-meas-form]');
        const rowsBox = form?.querySelector('[data-sv-meas-rows]');
        const tpl = form?.querySelector('[data-sv-meas-row-tpl]');
        if (!form || !rowsBox || !(tpl instanceof HTMLTemplateElement)) return;
        const currentRows = rowsBox.querySelectorAll('[data-sv-meas-row]');
        if (currentRows.length >= 30) return;

        const frag = tpl.content.cloneNode(true);
        rowsBox.append(frag);
        reindexMeasurementRows(form);
        const newRow = rowsBox.lastElementChild;
        if (newRow) {
            // Inherit unit from previous row for faster entry
            const prevUnit = currentRows[currentRows.length - 1]?.querySelector('[data-sv-meas-unit]')?.value;
            const newUnit = newRow.querySelector('[data-sv-meas-unit]');
            if (prevUnit && newUnit) newUnit.value = prevUnit;
            syncMeasurementRow(newRow);
            newRow.querySelector('.sv-meas-label-input')?.focus();
        }
        syncMeasurementFormTotals(form);
        return;
    }

    const removeBtn = event.target.closest?.('[data-sv-meas-remove]');
    if (removeBtn) {
        const form = removeBtn.closest('[data-sv-meas-form]');
        const row = removeBtn.closest('[data-sv-meas-row]');
        if (!form || !row) return;
        const rows = form.querySelectorAll('[data-sv-meas-rows] > [data-sv-meas-row]');
        if (rows.length <= 1) return;
        const img = row.querySelector('[data-sv-meas-photo-img]');
        if (img?.dataset.objUrl) URL.revokeObjectURL(img.dataset.objUrl);
        row.remove();
        reindexMeasurementRows(form);
        syncMeasurementFormTotals(form);
        return;
    }

    const clearPhotoBtn = event.target.closest?.('[data-sv-meas-photo-clear]');
    if (clearPhotoBtn) {
        const row = clearPhotoBtn.closest('[data-sv-meas-row]');
        const input = row?.querySelector('[data-sv-meas-photo]');
        const preview = row?.querySelector('[data-sv-meas-photo-preview]');
        const img = row?.querySelector('[data-sv-meas-photo-img]');
        const label = row?.querySelector('[data-sv-meas-photo-label]');
        if (input) {
            input.value = '';
            input.setCustomValidity('');
        }
        if (img?.dataset.objUrl) {
            URL.revokeObjectURL(img.dataset.objUrl);
            delete img.dataset.objUrl;
        }
        if (img) img.removeAttribute('src');
        if (preview) preview.hidden = true;
        if (label) label.textContent = 'Attach photo';
    }
});

document.addEventListener('change', (event) => {
    const photoInput = event.target.closest?.('[data-sv-meas-photo]');
    if (photoInput) {
        const row = photoInput.closest('[data-sv-meas-row]');
        const preview = row?.querySelector('[data-sv-meas-photo-preview]');
        const img = row?.querySelector('[data-sv-meas-photo-img]');
        const label = row?.querySelector('[data-sv-meas-photo-label]');
        const file = photoInput.files?.[0];
        if (!file) {
            if (preview) preview.hidden = true;
            if (label) label.textContent = 'Attach photo';
            return;
        }
        if (file.size > 10 * 1024 * 1024) {
            photoInput.setCustomValidity('Measurement photo must be 10 MB or smaller.');
            photoInput.reportValidity();
            photoInput.value = '';
            return;
        }
        photoInput.setCustomValidity('');
        if (img?.dataset.objUrl) URL.revokeObjectURL(img.dataset.objUrl);
        const objUrl = URL.createObjectURL(file);
        if (img) {
            img.src = objUrl;
            img.dataset.objUrl = objUrl;
        }
        if (preview) preview.hidden = false;
        if (label) {
            label.textContent = file.name.length > 18 ? `${file.name.slice(0, 15)}…` : file.name;
        }
        return;
    }

    const formulaOrUnit = event.target.closest?.('[data-sv-meas-formula], [data-sv-meas-unit]');
    if (formulaOrUnit) {
        const row = formulaOrUnit.closest('[data-sv-meas-row]');
        const form = formulaOrUnit.closest('[data-sv-meas-form]');
        if (row) syncMeasurementRow(row);
        if (form) syncMeasurementFormTotals(form);
    }
});

document.addEventListener('input', (event) => {
    const dimInput = event.target.closest?.('[data-sv-meas-input]');
    if (!dimInput) return;
    const row = dimInput.closest('[data-sv-meas-row]');
    const form = dimInput.closest('[data-sv-meas-form]');
    if (row) syncMeasurementRow(row);
    if (form) syncMeasurementFormTotals(form);
});

// ── Lazy-loaded Leaflet Live GPS Map Initializer ────────────────────────────
let gpsMapModulePromise = null;
function initSiteVisitGpsMaps(scope = document) {
    if (!scope?.querySelector?.('[data-sv-gps-map], [data-sv-live-board]')) return;
    gpsMapModulePromise = gpsMapModulePromise || import('./site-visit-gps-map.js');
    gpsMapModulePromise.then((mod) => mod.mountSiteVisitGpsMaps(scope)).catch(() => {});
}

function cleanupSiteVisitGpsMaps(scope = document) {
    if (!gpsMapModulePromise) return;
    gpsMapModulePromise.then((mod) => mod.destroySiteVisitGpsMaps(scope)).catch(() => {});
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        initSiteVisitGpsMaps(document);
        initSiteVisitMeasurements(document);
    });
} else {
    initSiteVisitGpsMaps(document);
    initSiteVisitMeasurements(document);
}
document.addEventListener('drawer:loaded', (e) => {
    const scope = e.target instanceof Element ? e.target : document;
    initSiteVisitGpsMaps(scope);
    initSiteVisitMeasurements(scope);
});
document.addEventListener('panel:navigated', () => {
    initSiteVisitGpsMaps(document);
    initSiteVisitMeasurements(document);
});

document.addEventListener('close', (event) => {
    if (event.target instanceof HTMLDialogElement && event.target.id === 'sv-workspace-modal') {
        cleanupSiteVisitGpsMaps(event.target);
        event.target.querySelectorAll('video').forEach(v => v.pause());
        if (event.target.dataset.dirty === '1') {
            delete event.target.dataset.dirty;
            window.location.reload();
        }
    }
}, true);

// ── Site Visit GPS Check-in & Auto-Capture on Start / Final Submit ──────────

document.addEventListener('click', async (event) => {
    const btn = event.target.closest?.('[data-sv-gps-checkin]');
    if (!btn) return;
    const url = btn.getAttribute('data-gps-url');
    if (!url || btn.disabled) return;

    const card = btn.closest('[data-sv-gps-card]');
    const statusEl = card?.querySelector('[data-sv-gps-status]');
    const setStatus = (msg, isError = false) => {
        if (!statusEl) return;
        statusEl.textContent = msg;
        statusEl.classList.toggle('is-error', isError);
    };

    const originalHtml = btn.innerHTML;
    btn.disabled = true;
    setStatus('Getting live GPS coordinates…');

    try {
        const coords = await requestLiveGpsCoords(12000);
        setStatus(`Captured (${coords.lat.toFixed(5)}, ${coords.lng.toFixed(5)}). Saving…`);

        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const fd = new FormData();
        fd.append('_token', csrf);
        fd.append('gps_lat', String(coords.lat));
        fd.append('gps_lng', String(coords.lng));
        if (coords.accuracy !== null) {
            fd.append('gps_accuracy', String(coords.accuracy));
        }

        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: fd,
        });
        if (!res.ok) {
            const payload = await res.json().catch(() => ({}));
            throw new Error(payload.message || 'Could not save GPS check-in.');
        }

        const modal = btn.closest('#sv-workspace-modal');
        if (modal) {
            const currentUrl = modal.querySelector('[data-sv-workspace-root]')?.dataset.svCurrentUrl || window.location.href;
            const activeTab = modal.querySelector('[data-sv-tab][aria-selected="true"]')?.dataset.svTab || 'overview';
            modal.dataset.dirty = '1';
            await loadSiteVisitModal(currentUrl, activeTab);
        } else {
            window.location.reload();
        }
    } catch (err) {
        setStatus(err?.message || 'Unable to capture GPS location.', true);
        btn.disabled = false;
        btn.innerHTML = originalHtml;
    }
});

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-sv-gps-attach')) return;
    if (form.dataset.gpsAttempted === '1' || event.defaultPrevented) return;

    const isRequired = form.getAttribute('data-sv-gps-required') === '1';
    const latInput = form.querySelector('input[name="gps_lat"]');
    const lngInput = form.querySelector('input[name="gps_lng"]');
    const accInput = form.querySelector('input[name="gps_accuracy"]');
    if (!latInput || !lngInput || (latInput.value && lngInput.value)) return;

    if (!isRequired && (!('geolocation' in navigator) || (!window.isSecureContext && !['localhost', '127.0.0.1'].includes(window.location.hostname)))) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();

    const submitBtn = (event.submitter instanceof HTMLButtonElement || event.submitter instanceof HTMLInputElement)
        ? event.submitter
        : form.querySelector('button[type="submit"]');
    const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn && isRequired) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Checking GPS…';
    }

    try {
        const coords = await requestLiveGpsCoords(isRequired ? 12000 : 3500);
        latInput.value = String(coords.lat);
        lngInput.value = String(coords.lng);
        if (accInput && coords.accuracy !== null) {
            accInput.value = String(coords.accuracy);
        }
        if (submitBtn && isRequired) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalBtnHtml;
        }
        // Reached Site far from the site pin stops here to ask the visitor why, then sends the form itself.
        if (!form.dispatchEvent(new CustomEvent('sv:gps-captured', { bubbles: true, cancelable: true, detail: coords }))) return;
        form.dataset.gpsAttempted = '1';
        form.requestSubmit();
    } catch (err) {
        if (submitBtn && isRequired) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalBtnHtml;
        }
        if (isRequired) {
            const isSubmitAction = /\/workflow\/submit(?:[/?#]|$)/.test(form.action);
            const isReachAction = /\/workflow\/reach(?:[/?#]|$)/.test(form.action);
            const actionLabel = isSubmitAction ? 'Final Submit' : (isReachAction ? 'Reached Site' : 'Start Visit');
            const reason = err?.message || 'Location ON nahi hai.';
            const fullMsg = `Site Visit ${actionLabel} nahi ho sakta — Location ON karo! (${reason})`;
            const scope = form.closest('#sv-workspace-modal') || document;
            const statusEl = scope.querySelector('[data-sv-gps-status]');
            if (statusEl) {
                statusEl.textContent = fullMsg;
                statusEl.classList.add('is-error');
                statusEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            } else {
                window.alert(fullMsg);
            }
            return;
        }
        form.dataset.gpsAttempted = '1';
        form.requestSubmit();
    }
}, true);

// Old data of a studio without a plan is about to go: the server says once a day whether to open it.
(() => {
    const dialog = document.querySelector('[data-over-limit]');
    if (!dialog) return;
    let done = false;
    async function ask() {
        if (done || document.hidden || document.querySelector('dialog[open]') || /\/billing(?:\/|$)/.test(location.pathname)) return;
        done = true;
        try {
            const response = await fetch(dialog.dataset.overLimit, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value },
            });
            if (response.ok && (await response.json()).show) dialog.showModal();
        } catch {
            done = false;
        }
    }
    document.addEventListener('visibilitychange', ask);
    document.addEventListener('panel:navigated', ask);
    ask();
})();

(() => {
    const dialog = document.querySelector('[data-pro-reminder]');
    if (!dialog) return;
    let timer;
    let due = 0;
    let pending = false;
    const schedule = seconds => {
        clearTimeout(timer);
        due = seconds ? Date.now() + seconds * 1000 : Infinity;
        if (seconds) timer = setTimeout(check, seconds * 1000);
    };
    async function check() {
        if (pending || document.hidden || Date.now() < due) return;
        if (document.querySelector('dialog[open]') || /\/(?:account\/)?billing(?:\/|$)/.test(location.pathname)) {
            schedule(15);
            return;
        }
        pending = true;
        try {
            const response = await fetch(dialog.dataset.proReminder, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value },
            });
            if (!response.ok) return schedule(response.status >= 500 ? 60 : 0);
            const result = await response.json();
            schedule(result.retry);
            if (!result.show) return;
            const grace = result.phase === 'grace';
            const planName = result.plan || 'Your plan';
            dialog.querySelector('h2').textContent = grace ? planName + ' payment overdue' : planName + ' renewal due soon';
            dialog.querySelector('[data-renewal-message]').textContent = grace
                ? 'Your paid period has ended. Renew to keep ' + planName + ' features after ' + result.date + '.'
                : 'Your ' + planName + ' plan expires on ' + result.date + '. Renew now to keep your workspace running.';
            dialog.showModal();
        } catch {
            schedule(60);
        } finally {
            pending = false;
        }
    }
    document.addEventListener('visibilitychange', check);
    document.addEventListener('panel:navigated', check);
    check();
})();
