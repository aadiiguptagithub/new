export function initializeManualPayments() {
    initializeSubscriptionDrawers();
    const form = document.querySelector('[data-manual-payment]');
    if (!form || form.dataset.manualBound === '1') return;
    form.dataset.manualBound = '1';

    const method = form.querySelector('[data-manual-payment-method]');
    const proof = form.querySelector('[data-manual-payment-proof]');
    const update = () => {
        const requiresProof = ['bank_transfer', 'upi'].includes(method.value);
        proof.disabled = !requiresProof;
        proof.hidden = !requiresProof;
        for (const field of proof.querySelectorAll('input')) field.required = requiresProof;
    };

    method.addEventListener('change', update);
    update();
}

function initializeSubscriptionDrawers() {
    document.querySelectorAll('[data-sub-action-url]').forEach((btn) => {
        if (btn.dataset.subBound === '1') return;
        btn.dataset.subBound = '1';
        btn.addEventListener('click', () => {
            const form = document.querySelector('[data-sub-action-form]');
            if (!form) return;
            form.action = btn.dataset.subActionUrl;
            const rev = form.querySelector('[data-sub-revision-input]');
            const act = form.querySelector('[data-sub-action-input]');
            const comp = form.querySelector('[data-sub-company-label]');
            const plan = form.querySelector('[data-sub-plan-label]');
            const lbl = form.querySelector('[data-sub-action-label]');
            if (rev) rev.value = btn.dataset.subRevision ?? '1';
            if (act) act.value = btn.dataset.subAction ?? 'suspend';
            if (comp) comp.textContent = btn.dataset.subCompany ?? '—';
            if (plan) plan.textContent = btn.dataset.subPlan ?? '—';
            if (lbl) lbl.textContent = btn.dataset.subLabel ?? 'Update access';
        });
    });

    const manageForm = document.querySelector('[data-sub-manage-form]');
    const opSelect = manageForm?.querySelector('[data-sub-manage-operation]');
    const planWrap = manageForm?.querySelector('[data-sub-manage-plan-wrap]');
    if (opSelect && planWrap && opSelect.dataset.opBound !== '1') {
        opSelect.dataset.opBound = '1';
        const cycle = manageForm.querySelector('[data-sub-manage-cycle]');
        const grace = manageForm.querySelector('[data-renew-grace]');
        const impact = manageForm.querySelector('[data-sub-impact]');
        const extraDays = manageForm.querySelector('[data-extend-days]');
        const overLimit = manageForm.querySelector('[data-over-limit]');
        const syncOp = () => {
            const renewal = opSelect.value === 'renew';
            planWrap.hidden = opSelect.value !== 'change_plan';
            grace.hidden = !renewal;
            grace.querySelector('input').disabled = !renewal;
            const extension = opSelect.value === 'extend';
            extraDays.hidden = !extension;
            extraDays.querySelector('input').disabled = !extension;
            cycle.closest('.field').hidden = extension;
            overLimit.hidden = opSelect.value !== 'change_plan';
            const current = manageForm.dataset;
            if (!current.subEnd) return;
            // One price and one new end date per billing term (monthly, quarterly, half-yearly, yearly).
            let prices = {};
            let ends = {};
            try {
                prices = JSON.parse(current.subPrices || '{}');
                ends = JSON.parse(current.subEnds || '{}');
            } catch {
                prices = {};
                ends = {};
            }
            impact.textContent = 'Current end date ' + current.subEnd + '. ' + (renewal
                ? 'Estimated new end date ' + (ends[cycle.value] ?? '—')
                    + '. Period value ' + (prices[cycle.value] ?? '—') + '. This action does not collect payment.'
                : extension ? 'The days are added to it, or start today when it has passed. This action does not collect payment.'
                : 'End date unchanged. No immediate charge or prorated credit is applied here.');
        };
        cycle.addEventListener('change', syncOp);
        opSelect.addEventListener('change', syncOp);
        syncOp();
    }

    document.querySelectorAll('[data-sub-manage-url]').forEach((btn) => {
        if (btn.dataset.subManageBound === '1') return;
        btn.dataset.subManageBound = '1';
        btn.addEventListener('click', () => {
            if (!manageForm) return;
            manageForm.action = btn.dataset.subManageUrl;
            const rev = manageForm.querySelector('[data-sub-manage-revision]');
            const comp = manageForm.querySelector('[data-sub-manage-company]');
            const plan = manageForm.querySelector('[data-sub-manage-plan]');
            const cyc = manageForm.querySelector('[data-sub-manage-cycle]');
            if (rev) rev.value = btn.dataset.subRevision ?? '1';
            if (comp) comp.textContent = btn.dataset.subCompany ?? '—';
            if (plan && btn.dataset.subPlanId) plan.value = btn.dataset.subPlanId;
            if (cyc && btn.dataset.subCycle) cyc.value = btn.dataset.subCycle;
            for (const key of ['subEnd', 'subPrices', 'subEnds']) {
                manageForm.dataset[key] = btn.dataset[key];
            }
            opSelect.dispatchEvent(new Event('change'));
        });
    });
}
