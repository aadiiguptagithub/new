/**
 * Mobile call outcome draft restore, dialer-return sheet reopen,
 * "Evening" quick follow-up mapping, and keyboard-safe sticky footer.
 *
 * Security & privacy rules:
 * - Keyed strictly by tenant + user + lead (never shared across users/tenants).
 * - Stores only unsaved form fields: connection, disposition, follow_up_preset,
 *   follow_up_custom, notes, saved_at (never tokens, phone numbers, or other lead data).
 * - Expires after 24 hours.
 * - Cleared on save, discard, and logout.
 * - Never submits or saves a call automatically.
 */

const DRAFT_PREFIX = 'atelier.call_draft.v1.';
const PENDING_PREFIX = 'atelier.call_pending_open.v1.';
const TTL_MS = 24 * 60 * 60 * 1000;

function nowMs() {
    return Date.now();
}

function draftKey(tenantId, userId, leadId) {
    return `${DRAFT_PREFIX}${tenantId}.${userId}.${leadId}`;
}

function pendingKey(tenantId, userId) {
    return `${PENDING_PREFIX}${tenantId}.${userId}`;
}

function readJson(key) {
    try {
        const raw = localStorage.getItem(key);
        if (!raw) return null;
        const data = JSON.parse(raw);
        if (!data || typeof data !== 'object') return null;
        const ts = Number(data.saved_at || data.opened_at || 0);
        if (!ts || nowMs() - ts > TTL_MS) {
            localStorage.removeItem(key);
            return null;
        }
        return data;
    } catch {
        return null;
    }
}

function writeJson(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Storage unavailable or full; fail silently without blocking CRM work.
    }
}

function removeKey(key) {
    try {
        localStorage.removeItem(key);
    } catch {
        // Ignore.
    }
}

export function clearAllCallDrafts() {
    try {
        const toDelete = [];
        for (let i = 0; i < localStorage.length; i += 1) {
            const k = localStorage.key(i);
            if (k && (k.startsWith(DRAFT_PREFIX) || k.startsWith(PENDING_PREFIX))) {
                toDelete.push(k);
            }
        }
        toDelete.forEach((k) => localStorage.removeItem(k));
    } catch {
        // Ignore.
    }
}

function istEveningValue() {
    const now = new Date();
    const istOffsetMs = 5.5 * 60 * 60 * 1000;
    const istNow = new Date(now.getTime() + istOffsetMs);
    const target = new Date(istNow.getTime());
    if (istNow.getUTCHours() >= 18) {
        target.setUTCDate(target.getUTCDate() + 1);
    }
    const y = target.getUTCFullYear();
    const m = String(target.getUTCMonth() + 1).padStart(2, '0');
    const d = String(target.getUTCDate()).padStart(2, '0');
    return `${y}-${m}-${d}T18:00`;
}

function readFormMeta(form) {
    const tenantId = form.dataset.callTenant || '';
    const userId = form.dataset.callUser || '';
    const leadId = form.dataset.callLead || '';
    if (!tenantId || !userId || !leadId) return null;
    return { tenantId, userId, leadId, drawerUrl: form.dataset.callDrawerUrl || '' };
}

function snapshotForm(form) {
    return {
        connection: form.querySelector('[data-call-connection-input]')?.value || 'Connected',
        disposition: form.querySelector('[data-call-disposition-input]')?.value || '',
        follow_up_preset: form.querySelector('[data-call-followup-input]')?.value || '2h',
        follow_up_custom: form.querySelector('[data-call-followup-dt]')?.value || '',
        notes: form.querySelector('[data-call-notes]')?.value || '',
        saved_at: nowMs(),
    };
}

function applyDraft(form, draft) {
    if (!draft) return false;
    let restored = false;

    const connInput = form.querySelector('[data-call-connection-input]');
    if (draft.connection && connInput) {
        const connBtn = form.querySelector(`[data-call-conn="${CSS.escape(draft.connection)}"]`);
        if (connBtn) connBtn.click();
        else connInput.value = draft.connection;
        restored = true;
    }

    const dispInput = form.querySelector('[data-call-disposition-input]');
    if (draft.disposition && dispInput) {
        const dispBtn = form.querySelector(`[data-call-outcome="${CSS.escape(draft.disposition)}"]`);
        if (dispBtn) dispBtn.click();
        else dispInput.value = draft.disposition;
        restored = true;
    }

    const followInput = form.querySelector('[data-call-followup-input]');
    if (draft.follow_up_preset && followInput) {
        const followBtn = form.querySelector(`[data-call-followup="${CSS.escape(draft.follow_up_preset)}"]`);
        if (followBtn) followBtn.click();
        else followInput.value = draft.follow_up_preset;
        restored = true;
    }

    const customDt = form.querySelector('[data-call-followup-dt]');
    if (draft.follow_up_custom && customDt) {
        customDt.value = draft.follow_up_custom;
        customDt.dispatchEvent(new Event('input', { bubbles: true }));
        customDt.dispatchEvent(new Event('change', { bubbles: true }));
        restored = true;
    }

    const notesEl = form.querySelector('[data-call-notes]');
    if (typeof draft.notes === 'string' && draft.notes !== '' && notesEl) {
        notesEl.value = draft.notes;
        restored = true;
    }

    const discardBtn = form.querySelector('[data-call-discard-draft]');
    if (discardBtn && restored) {
        discardBtn.hidden = false;
    }

    return restored;
}

function bindCallFormDraft(form) {
    if (!form || form.dataset.callDraftBound === '1') return;
    const meta = readFormMeta(form);
    if (!meta) return;
    form.dataset.callDraftBound = '1';

    const key = draftKey(meta.tenantId, meta.userId, meta.leadId);
    const pKey = pendingKey(meta.tenantId, meta.userId);
    const discardBtn = form.querySelector('[data-call-discard-draft]');
    const existing = readJson(key);

    // If the previous submit succeeded (no validation errors returned), clear the draft.
    if (existing && existing.pending_submit === true) {
        const hasError = form.querySelector('.field-error') !== null;
        if (!hasError) {
            removeKey(key);
            removeKey(pKey);
        } else {
            existing.pending_submit = false;
            writeJson(key, existing);
            applyDraft(form, existing);
        }
    } else if (existing) {
        applyDraft(form, existing);
    }

    const save = () => {
        const snap = snapshotForm(form);
        writeJson(key, snap);
        if (discardBtn) discardBtn.hidden = false;
    };

    form.addEventListener('input', save);
    form.addEventListener('change', save);
    form.addEventListener('click', (event) => {
        const eveningBtn = event.target.closest('[data-call-followup-evening]');
        if (eveningBtn) {
            event.preventDefault();
            const customBtn = form.querySelector('[data-call-followup="custom"]');
            if (customBtn) customBtn.click();
            const dtInput = form.querySelector('[data-call-followup-dt]');
            if (dtInput) {
                dtInput.value = istEveningValue();
                dtInput.dispatchEvent(new Event('input', { bubbles: true }));
                dtInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
            const customWrap = form.querySelector('[data-call-followup-custom]');
            if (customWrap) customWrap.hidden = false;
            eveningBtn.setAttribute('aria-pressed', 'true');
            eveningBtn.classList.add('is-selected');
            save();
            return;
        }

        if (event.target.closest('[data-call-followup]')) {
            const evBtn = form.querySelector('[data-call-followup-evening]');
            if (evBtn && !event.target.closest('[data-call-followup="custom"]')) {
                evBtn.setAttribute('aria-pressed', 'false');
                evBtn.classList.remove('is-selected');
            }
            setTimeout(save, 0);
            return;
        }

        if (event.target.closest('[data-call-conn], [data-call-outcome]')) {
            setTimeout(save, 0);
            return;
        }

        if (event.target.closest('[data-call-discard-draft]')) {
            removeKey(key);
            removeKey(pKey);
            const notesEl = form.querySelector('[data-call-notes]');
            if (notesEl) notesEl.value = '';
            const dtInput = form.querySelector('[data-call-followup-dt]');
            if (dtInput) dtInput.value = '';
            if (discardBtn) discardBtn.hidden = true;
            return;
        }

        if (event.target.closest('[data-dialog-close]')) {
            // Cancel leaves unsaved draft intact only if user didn't discard,
            // and clears the dialer-return auto-reopen pointer.
            removeKey(pKey);
            return;
        }

        if (event.target.closest('a[href^="tel:"]')) {
            save();
            writeJson(pKey, {
                lead: meta.leadId,
                drawerUrl: meta.drawerUrl,
                opened_at: nowMs(),
            });
        }
    });

    form.addEventListener('submit', () => {
        const snap = snapshotForm(form);
        snap.pending_submit = true;
        writeJson(key, snap);
        removeKey(pKey);
    });
}

function scanForms() {
    document.querySelectorAll('form[data-v61-call-form]').forEach(bindCallFormDraft);
}

function clearPendingSubmittedOnPageLoad() {
    // If a successful save redirected away from the drawer, clear any draft flagged pending_submit.
    const toastOk = document.querySelector('[data-toast-tone="success"], .toast.is-success, .flash-success');
    if (!toastOk) return;
    try {
        const toDelete = [];
        for (let i = 0; i < localStorage.length; i += 1) {
            const k = localStorage.key(i);
            if (!k || !k.startsWith(DRAFT_PREFIX)) continue;
            const d = readJson(k);
            if (d && d.pending_submit === true) toDelete.push(k);
        }
        toDelete.forEach((k) => localStorage.removeItem(k));
    } catch {
        // Ignore.
    }
}

function bindDialerReturn(loadFragment) {
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-dial-phone]');
        if (!trigger) return;
        const form = document.querySelector('form[data-v61-call-form]');
        const tenantId = document.body.dataset.tenantId || form?.dataset.callTenant || '';
        const userId = document.body.dataset.userId || form?.dataset.callUser || '';
        const drawerUrl = trigger.dataset.drawerUrl || form?.dataset.callDrawerUrl || '';
        const leadId = form?.dataset.callLead || '';
        if (!tenantId || !userId || (!leadId && !drawerUrl)) return;
        writeJson(pendingKey(tenantId, userId), {
            lead: leadId,
            drawerUrl,
            opened_at: nowMs(),
        });
    });

    const maybeReopen = () => {
        if (document.visibilityState && document.visibilityState !== 'visible') return;
        const tenantId = document.body.dataset.tenantId || document.querySelector('form[data-v61-call-form]')?.dataset.callTenant || '';
        const userId = document.body.dataset.userId || document.querySelector('form[data-v61-call-form]')?.dataset.callUser || '';
        if (!tenantId || !userId) return;
        const pending = readJson(pendingKey(tenantId, userId));
        if (!pending) return;

        // Avoid reopening if already open.
        if (document.querySelector('dialog.call-outcome-drawer[open]')) return;

        // Lead detail page has inline #call-outcome dialog.
        const inlineDialog = document.getElementById('call-outcome');
        if (inlineDialog instanceof HTMLDialogElement) {
            const form = inlineDialog.querySelector('form[data-v61-call-form]');
            if (form && (!pending.lead || form.dataset.callLead === pending.lead)) {
                inlineDialog.showModal();
                scanForms();
                return;
            }
        }

        // List / Follow-ups pages have #log-call-drawer fragment loader.
        const listDialog = document.getElementById('log-call-drawer');
        if (listDialog instanceof HTMLDialogElement && pending.drawerUrl && typeof loadFragment === 'function') {
            listDialog.showModal();
            loadFragment(listDialog, pending.drawerUrl).then(() => scanForms()).catch(() => {});
        }
    };

    document.addEventListener('visibilitychange', maybeReopen);
    setTimeout(maybeReopen, 180);
}

function ensureFocusedVisible(target = document.activeElement) {
    if (!target || !(target instanceof HTMLElement)) return;
    if (!target.matches('textarea, input:not([type="checkbox"], [type="radio"]), select')) return;
    const dialog = target.closest('dialog.call-outcome-drawer[open]');
    if (!dialog) return;
    const body = dialog.querySelector('.drawer-body') || dialog;
    const footer = dialog.querySelector('.v61-call-footer');
    const pad = 14;
    const footerTop = footer ? footer.getBoundingClientRect().top : window.innerHeight;
    const bodyRect = body.getBoundingClientRect();
    const targetRect = target.getBoundingClientRect();
    const bottomLimit = Math.min(bodyRect.bottom, footerTop) - pad;
    if (targetRect.bottom > bottomLimit) {
        body.scrollTop += targetRect.bottom - bottomLimit;
    } else if (targetRect.top < bodyRect.top + pad) {
        body.scrollTop -= (bodyRect.top + pad) - targetRect.top;
    }
}

function bindKeyboardInset() {
    const onFocus = (event) => {
        if (!event.target?.closest?.('dialog.call-outcome-drawer[open]')) return;
        setTimeout(() => ensureFocusedVisible(event.target), 60);
        setTimeout(() => ensureFocusedVisible(event.target), 260);
    };
    document.addEventListener('focusin', onFocus);

    if (!window.visualViewport) return;
    const update = () => {
        const vv = window.visualViewport;
        const kbHeight = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
        document.documentElement.style.setProperty('--kb-offset', `${kbHeight}px`);
        if (document.activeElement?.closest?.('dialog.call-outcome-drawer[open]')) {
            requestAnimationFrame(() => ensureFocusedVisible(document.activeElement));
        }
    };
    window.visualViewport.addEventListener('resize', update);
    window.visualViewport.addEventListener('scroll', update);
    update();
}

export function initializeCallDrafts(loadFragment = null) {
    if (document.documentElement.dataset.callDraftsInit === '1') return;
    document.documentElement.dataset.callDraftsInit = '1';

    clearPendingSubmittedOnPageLoad();
    scanForms();
    bindDialerReturn(loadFragment);
    bindKeyboardInset();

    // Re-scan whenever dynamic drawer fragments are injected.
    const observer = new MutationObserver(() => scanForms());
    observer.observe(document.body, { childList: true, subtree: true });

    // Clear all call drafts on logout.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const action = form.getAttribute('action') || '';
        if (/\/logout(?:\?|$)/.test(action)) {
            clearAllCallDrafts();
        }
    });
}
