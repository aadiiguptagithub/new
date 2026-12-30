import { initializeItemDrawer } from './boq-item-drawer';

const money = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });

const tableMoney = new Intl.NumberFormat('en-IN', {
    style: 'currency', currency: 'INR', minimumFractionDigits: 0, maximumFractionDigits: 2,
});

const asCurrency = minor => tableMoney.format(minor / 100);

function pricingRequestKey() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

function renderEstimateTotals(builder) {
    const grouped = new Map();
    const trade = new Map();
    const parents = new Map([...builder.querySelectorAll('[data-boq-group]')].map(row => [row.dataset.boqGroup, row.dataset.boqParent]));
    let count = 0;
    let visibleTotal = 0;
    for (const row of builder.querySelectorAll('[data-boq-line]')) {
        if (row.dataset.boqIncluded !== '1') continue;
        const amount = Number(row.dataset.boqLineTotal);
        visibleTotal += amount;
        count++;
        const key = row.dataset.boqTrade;
        trade.set(key, (trade.get(key) ?? 0) + amount);
        for (let group = row.dataset.boqParent; group; group = parents.get(group)) {
            grouped.set(group, (grouped.get(group) ?? 0) + amount);
        }
    }
    for (const label of builder.querySelectorAll('[data-boq-group-total]')) {
        label.textContent = asCurrency(grouped.get(label.dataset.boqGroupTotal) ?? 0);
    }
    for (const label of builder.querySelectorAll('[data-boq-trade-total]')) {
        label.textContent = asCurrency(trade.get(label.dataset.boqTradeTotal) ?? 0);
    }
    builder.querySelector('[data-boq-visible-total]').textContent = count + ' active lines · ' + asCurrency(visibleTotal);
}

function applySavedPrice(builder, row, saved) {
    const { result, totals, revision, ready } = saved;
    builder.dataset.boqRevision = String(revision);
    const included = row.dataset.boqIncluded === '1';
    row.dataset.boqLineTotal = String(included ? result.subtotal_minor : 0);
    row.querySelector('[data-boq-sale]').textContent = asCurrency(result.unit_selling_rate_minor);
    row.querySelector('[data-boq-amount]').textContent = asCurrency(Number(row.dataset.boqLineTotal));
    renderEstimateTotals(builder);

    const amounts = {
        ...totals,
        combined_tax: totals.tax_minor + totals.charge_tax_minor,
        combined_taxable: totals.taxable_minor + totals.additional_charge_minor,
    };
    for (const label of builder.querySelectorAll('[data-boq-aggregate]')) {
        label.textContent = money.format(amounts[label.dataset.boqAggregate] / 100);
        // A totals card fits its amount on one line by its length (see kpi-card.blade.php).
        if ('kpiDigits' in label.dataset) {
            const text = label.textContent.trim();
            const width = Math.ceil(text.length - 0.5 * (text.match(/[,.]/g) ?? []).length);
            label.dataset.kpiDigits = String(Math.min(20, Math.max(6, width)));
        }
    }
    const categoryList = builder.querySelector('[data-boq-categories]');
    if (categoryList && saved.category_totals) {
        const meters = Object.entries(saved.category_totals).map(([name, amount]) => {
            const row = document.createElement('div');
            row.className = 'boq-category-meter';
            const caption = document.createElement('div');
            const label = document.createElement('span');
            const value = document.createElement('strong');
            label.textContent = name;
            value.textContent = money.format(amount / 100);
            caption.append(label, value);
            const bar = document.createElement('progress');
            bar.className = 'boq-progress';
            bar.max = Math.max(1, totals.subtotal_minor);
            bar.value = amount;
            bar.setAttribute('aria-label', name);
            row.append(caption, bar);
            return row;
        });
        categoryList.replaceChildren(...meters);
    }
    for (const field of document.querySelectorAll('#main input[name="revision"]')) {
        if (!field.closest('[data-boq-template-form], #boq-apply-template')) field.value = String(revision);
    }
    for (const targetRev of document.querySelectorAll('#boq-apply-template input[name="target_revision"], #boq-apply-form input[name="target_revision"]')) {
        targetRev.value = String(revision);
    }
    for (const action of builder.querySelectorAll('[data-boq-current-version-action]')) action.hidden = true;
    for (const link of document.querySelectorAll('[data-boq-current-quote-link]')) link.hidden = true;
    for (const form of document.querySelectorAll('[data-boq-prepare], [data-boq-prepare-top], [data-boq-prepare-history]')) {
        form.hidden = false;
        const submit = form.querySelector('button');
        if (submit) submit.disabled = !ready;
    }
    const status = document.querySelector('[data-boq-scope-status]');
    if (status) status.textContent = 'Draft';
    const contextStatus = document.querySelector('[data-boq-context-status]');
    if (contextStatus) contextStatus.textContent = 'Draft BOQ';
    const partial = document.querySelector('[data-boq-partial]');
    if (partial) partial.hidden = ready;
}

let savingPrices = Promise.resolve();

/** Resolves once every price typed in the table has been answered by the server. */
export const pricesSaved = () => savingPrices;

function initializeInlinePricing(builder) {
    for (const label of builder.querySelectorAll('[data-boq-money]')) {
        label.textContent = asCurrency(Number(label.dataset.boqMoney));
    }
    const url = builder.dataset.boqPricingUrl;
    const status = builder.querySelector('[data-boq-pricing-status]');
    if (!url || !status) return;

    const queued = new Set();
    let saving = false;
    const announce = message => {
        status.hidden = false;
        status.textContent = message;
    };
    const saveRows = async () => {
        saving = true;
        try {
            while (queued.size) {
                const row = queued.values().next().value;
                queued.delete(row);
                const fields = [...row.querySelectorAll('[data-boq-price-field]')]
                    .filter(input => input.value.trim() !== input.defaultValue.trim());
                if (!fields.length) continue;
                const changed = Object.fromEntries(fields.map(input => [input.dataset.boqPriceField, input.value.trim()]));
                row.dataset.boqSaving = 'true';
                const token = row.querySelector('input[name="_token"]').value;
                announce('Saving BOQ prices…');
                try {
                    const response = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
                        body: JSON.stringify({
                            ...changed, line: row.dataset.boqLine,
                            revision: Number(builder.dataset.boqRevision), request_key: pricingRequestKey(),
                        }),
                    });
                    const saved = await response.json();
                    if (!response.ok) {
                        for (const input of fields) input.setAttribute('aria-invalid', 'true');
                        announce(Object.values(saved.errors ?? {}).flat()[0] ?? saved.message ?? 'Could not save this row.');
                        if (response.status === 409) queued.clear();
                        continue;
                    }
                    for (const input of fields) {
                        input.defaultValue = changed[input.dataset.boqPriceField];
                        input.removeAttribute('aria-invalid');
                    }
                    applySavedPrice(builder, row, saved);
                    announce('BOQ prices saved.');
                } catch {
                    announce('Could not save this row. Press Enter to retry.');
                } finally {
                    delete row.dataset.boqSaving;
                }
            }
        } finally {
            saving = false;
        }
    };
    const enqueue = input => {
        const row = input.closest('[data-boq-line]');
        queued.add(row);
        if (!saving) savingPrices = saveRows();
    };
    builder.addEventListener('focusout', event => {
        const input = event.target.closest('[data-boq-price-field]');
        const nextCell = event.relatedTarget?.closest?.('[data-boq-price-field]');
        if (!input || nextCell?.closest('[data-boq-line]') === input.closest('[data-boq-line]')) return;
        enqueue(input);
    });
    builder.addEventListener('keydown', event => {
        const input = event.target.closest('[data-boq-price-field]');
        if (!input || event.key !== 'Enter') return;
        event.preventDefault();
        enqueue(input);
    });
}

function initializeRoomGroups(builder) {
    const groupRows = new Map([...builder.querySelectorAll('[data-boq-group]')].map(row => [row.dataset.boqGroup, row]));
    const descendants = [...builder.querySelectorAll('[data-boq-parent]')];
    const collapsed = new Set();
    builder.addEventListener('click', event => {
        const control = event.target.closest('[data-boq-collapse]');
        if (!control) return;
        const id = control.dataset.boqCollapse;
        if (collapsed.has(id)) collapsed.delete(id);
        else collapsed.add(id);
        const expanded = !collapsed.has(id);
        control.setAttribute('aria-expanded', String(expanded));
        control.setAttribute('aria-label', (expanded ? 'Collapse ' : 'Expand ') + control.dataset.groupLabel);
        for (const row of descendants) {
            let parent = row.dataset.boqParent;
            while (parent && !collapsed.has(parent)) parent = groupRows.get(parent)?.dataset.boqParent;
            row.hidden = Boolean(parent);
        }
    });
}

export function initializeBoqBuilder(signal) {
    const builder = document.querySelector('.boq-builder');
    if (!builder || builder.dataset.boqBound === '1') return;
    builder.dataset.boqBound = '1';
    initializeItemDrawer(signal);
    const removeDialog = document.getElementById('remove-boq-item');
    if (removeDialog) {
        builder.addEventListener('click', event => {
            const trigger = event.target.closest('[data-remove-boq-line]');
            if (!trigger) return;
            removeDialog.querySelector('[name="line"]').value = trigger.dataset.removeBoqLine;
            removeDialog.querySelector('[data-remove-boq-description]').textContent = trigger.dataset.removeBoqName;
        });
    }
    initializeRoomGroups(builder);
    initializeInlinePricing(builder);
    const groupEditor = document.querySelector('[data-boq-group-edit]');
    if (groupEditor) {
        const groupSelect = groupEditor.elements.namedItem('group');
        const parentSelect = groupEditor.elements.namedItem('parent');
        const selectGroup = () => {
            const group = groupSelect.selectedOptions[0];
            groupEditor.elements.namedItem('name').value = group.dataset.label;
            for (const option of parentSelect.options) option.disabled = option.value === group.value;
            parentSelect.value = group.dataset.parent;
        };
        groupSelect.addEventListener('change', selectGroup);
        selectGroup();
    }
    const templateForm = document.querySelector('[data-boq-template-form]');
    const source = templateForm?.elements.namedItem('template_choice');
    source?.addEventListener('change', () => {
        const template = source.selectedOptions[0];
        templateForm.action = template.dataset.action;
        templateForm.querySelector('[data-boq-template-revision]').value = template.dataset.revision;
    });
}
