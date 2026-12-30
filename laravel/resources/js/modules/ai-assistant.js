import { icon } from './wa-dom';

// Self-contained UI behavior for AI Connect Settings & Modern Panel AI Co-Pilot Drawer.

const SPARKLE_SVG_NS = 'http://www.w3.org/2000/svg';

function createSparkleAvatar() {
    const badge = document.createElement('span');
    badge.className = 'ai-turn-avatar';
    badge.setAttribute('aria-hidden', 'true');

    const svg = document.createElementNS(SPARKLE_SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('class', 'icon');

    const path = document.createElementNS(SPARKLE_SVG_NS, 'path');
    path.setAttribute(
        'd',
        'm12 3 1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8zM19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z',
    );
    svg.append(path);
    badge.append(svg);

    return badge;
}

function appendInlineFormatted(target, rawLine) {
    const tokenRegex = /(\*\*[^*\n]+\*\*|`[^`\n]+`|\*[^*\s][^*\n]*\*)/g;
    let lastIndex = 0;
    let match = tokenRegex.exec(rawLine);

    while (match !== null) {
        if (match.index > lastIndex) {
            target.append(document.createTextNode(rawLine.slice(lastIndex, match.index)));
        }
        const token = match[0];
        if (token.startsWith('**') && token.endsWith('**')) {
            const strong = document.createElement('strong');
            strong.textContent = token.slice(2, -2);
            target.append(strong);
        } else if (token.startsWith('`') && token.endsWith('`')) {
            const code = document.createElement('code');
            code.className = 'ai-md-code';
            code.textContent = token.slice(1, -1);
            target.append(code);
        } else if (token.startsWith('*') && token.endsWith('*') && token.length > 2) {
            const em = document.createElement('em');
            em.textContent = token.slice(1, -1);
            target.append(em);
        } else {
            target.append(document.createTextNode(token));
        }
        lastIndex = match.index + token.length;
        match = tokenRegex.exec(rawLine);
    }

    if (lastIndex < rawLine.length) {
        target.append(document.createTextNode(rawLine.slice(lastIndex)));
    }
}

function renderMarkdownTable(container, rows) {
    if (rows.length === 0) return;

    const parsed = rows
        .map(row => row.replace(/^\||\|$/g, '').split('|').map(cell => cell.trim()))
        .filter(cells => !cells.every(c => /^:?-{2,}:?$/.test(c)));

    if (parsed.length === 0) return;

    const wrap = document.createElement('div');
    wrap.className = 'ai-md-table-wrap';

    const table = document.createElement('table');
    table.className = 'ai-md-table';

    const thead = document.createElement('thead');
    const headTr = document.createElement('tr');
    parsed[0].forEach(cell => {
        const th = document.createElement('th');
        appendInlineFormatted(th, cell);
        headTr.append(th);
    });
    thead.append(headTr);
    table.append(thead);

    if (parsed.length > 1) {
        const tbody = document.createElement('tbody');
        parsed.slice(1).forEach(rowCells => {
            const tr = document.createElement('tr');
            rowCells.forEach(cell => {
                const td = document.createElement('td');
                appendInlineFormatted(td, cell);
                tr.append(td);
            });
            tbody.append(tr);
        });
        table.append(tbody);
    }

    wrap.append(table);
    container.append(wrap);
}

function renderFormattedText(container, text) {
    const lines = String(text || '').replace(/\r\n/g, '\n').split('\n');
    let listEl = null;
    let listKind = '';
    let tableRows = [];
    let inCodeBlock = false;
    let codeLines = [];

    const flushList = () => {
        if (listEl) {
            container.append(listEl);
            listEl = null;
            listKind = '';
        }
    };

    const flushTable = () => {
        if (tableRows.length > 0) {
            renderMarkdownTable(container, tableRows);
            tableRows = [];
        }
    };

    lines.forEach(line => {
        const trimmed = line.trim();

        if (trimmed.startsWith('```')) {
            flushList();
            flushTable();
            if (inCodeBlock) {
                const pre = document.createElement('pre');
                pre.className = 'ai-md-pre';
                pre.textContent = codeLines.join('\n');
                container.append(pre);
                codeLines = [];
                inCodeBlock = false;
            } else {
                inCodeBlock = true;
            }
            return;
        }

        if (inCodeBlock) {
            codeLines.push(line);
            return;
        }

        if (!trimmed) {
            flushList();
            flushTable();
            return;
        }

        if (trimmed.startsWith('|') && trimmed.endsWith('|') && trimmed.split('|').length >= 3) {
            flushList();
            tableRows.push(trimmed);
            return;
        }
        flushTable();

        if (/^---+$/.test(trimmed)) {
            flushList();
            const hr = document.createElement('hr');
            hr.className = 'ai-md-hr';
            container.append(hr);
            return;
        }

        const headingMatch = trimmed.match(/^#{1,4}\s+(.+)$/);
        if (headingMatch) {
            flushList();
            const heading = document.createElement('div');
            heading.className = 'ai-md-heading';
            appendInlineFormatted(heading, headingMatch[1]);
            container.append(heading);
            return;
        }

        const boldHeadingMatch = trimmed.match(/^\*\*([^*]+)\*\*:?$/);
        if (boldHeadingMatch) {
            flushList();
            const heading = document.createElement('div');
            heading.className = 'ai-md-heading';
            heading.textContent = boldHeadingMatch[1];
            container.append(heading);
            return;
        }

        const orderedMatch = trimmed.match(/^\d+[.)]\s+(.+)$/);
        if (orderedMatch) {
            if (!listEl || listKind !== 'ol') {
                flushList();
                listEl = document.createElement('ol');
                listEl.className = 'ai-md-olist';
                listKind = 'ol';
            }
            const li = document.createElement('li');
            appendInlineFormatted(li, orderedMatch[1]);
            listEl.append(li);
            return;
        }

        const bulletMatch = trimmed.match(/^[-*•]\s+(.+)$/);
        if (bulletMatch) {
            if (!listEl || listKind !== 'ul') {
                flushList();
                listEl = document.createElement('ul');
                listEl.className = 'ai-md-list';
                listKind = 'ul';
            }
            const li = document.createElement('li');
            appendInlineFormatted(li, bulletMatch[1]);
            listEl.append(li);
            return;
        }

        flushList();
        const p = document.createElement('p');
        p.className = 'ai-md-p';
        appendInlineFormatted(p, trimmed);
        container.append(p);
    });

    if (inCodeBlock && codeLines.length > 0) {
        const pre = document.createElement('pre');
        pre.className = 'ai-md-pre';
        pre.textContent = codeLines.join('\n');
        container.append(pre);
    }

    flushList();
    flushTable();
}

const STATUS_WORDS = {
    401: 'You are signed out. Please sign in again, then ask once more.',
    413: 'This is too large to send. Please make it shorter.',
    419: 'This page was open for too long. Please reload it, then ask once more.',
    429: 'Too many questions in a short time. Please wait a minute, then try again.',
};

// The answer of the app; a failure always gets words a person can use, also when it is no JSON at all.
async function readAnswer(response) {
    const payload = await response.json().catch(() => null);
    const known = payload && typeof payload === 'object' ? payload : {};
    if (response.ok && payload) return known;

    const technical = !known.message || /too many (attempts|requests)|server error|unauthenticated|csrf/i.test(known.message);
    return {
        ...known,
        ok: false,
        message: technical
            ? STATUS_WORDS[response.status] || 'The app could not answer right now. Please try again in a moment.'
            : known.message,
    };
}

function connectionWords() {
    return navigator.onLine === false
        ? 'You are offline. Please check your internet connection, then try again.'
        : 'The connection was lost before the answer came. Please try again.';
}

function formatProposalRow(action, item) {
    if (action === 'create_catalogue_items') {
        let note = item.estimate === false ? '' : 'AI estimate, to be checked';
        if (item.saved_rate) note = `Already in your rate list: ${item.saved_rate}. That rate stays.`;
        return {
            note,
            code: item.code || '',
            title: String(item.name || 'Catalogue Item'),
            rate: item.base_rate_display ? `${item.base_rate_display}${item.unit ? ` / ${item.unit}` : ''}` : '',
            subtitle: [item.category, item.subcategory].filter(Boolean).join(' → '),
            detail: item.specification || '',
        };
    }

    if (action === 'create_categories') {
        const subs = Array.isArray(item.subcategories) && item.subcategories.length > 0
            ? `Subcategories: ${item.subcategories.join(', ')}`
            : 'Work category';
        return {
            code: '',
            title: String(item.name || 'Category'),
            rate: item.trade || '',
            subtitle: subs,
            detail: '',
        };
    }

    return {
        code: 'CRM',
        title: String(item.name || 'New Lead'),
        rate: '',
        subtitle: [item.phone, item.email].filter(Boolean).join(' · '),
        detail: 'Ready to add to Studio Leads',
    };
}

function buildProposalCard(proposal, applyUrl, csrf, scrollFeed) {
    if (!proposal || !applyUrl || !Array.isArray(proposal.items) || proposal.items.length === 0) {
        return null;
    }

    const card = document.createElement('div');
    card.className = 'ai-proposal-card';

    const head = document.createElement('div');
    head.className = 'ai-proposal-head';

    const titleEl = document.createElement('span');
    titleEl.className = 'ai-proposal-title';
    titleEl.textContent = proposal.title || 'Proposed Workspace Action';

    const badgeEl = document.createElement('span');
    badgeEl.className = 'ai-proposal-badge';
    badgeEl.textContent = `${proposal.items.filter(item => !item.saved_rate).length} ready`;

    head.append(titleEl, badgeEl);
    card.append(head);

    const list = document.createElement('div');
    list.className = 'ai-proposal-list';

    const checkboxes = [];
    proposal.items.forEach((item, idx) => {
        const row = document.createElement('label');
        row.className = 'ai-proposal-row';

        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'ai-proposal-check';
        checkbox.checked = !item.saved_rate;
        checkbox.dataset.itemIndex = String(idx);
        checkboxes.push({ checkbox, item });

        const info = document.createElement('div');
        info.className = 'ai-proposal-info';

        const copy = formatProposalRow(proposal.action, item);

        const topRow = document.createElement('div');
        topRow.className = 'ai-proposal-top';

        const nameWrap = document.createElement('div');
        nameWrap.className = 'ai-proposal-name-wrap';

        if (copy.code) {
            const codeTag = document.createElement('span');
            codeTag.className = 'ai-proposal-code';
            codeTag.textContent = copy.code;
            nameWrap.append(codeTag);
        }

        const nameEl = document.createElement('span');
        nameEl.className = 'ai-proposal-name';
        nameEl.textContent = copy.title;
        nameWrap.append(nameEl);
        topRow.append(nameWrap);

        if (copy.rate) {
            const rateEl = document.createElement('span');
            rateEl.className = 'ai-proposal-rate';
            rateEl.textContent = copy.rate;
            topRow.append(rateEl);
        }

        info.append(topRow);

        if (copy.subtitle) {
            const subEl = document.createElement('div');
            subEl.className = 'ai-proposal-sub';
            subEl.textContent = copy.subtitle;
            info.append(subEl);
        }

        if (copy.note) {
            const noteEl = document.createElement('div');
            noteEl.className = 'ai-proposal-note';
            noteEl.textContent = copy.note;
            info.append(noteEl);
        }

        if (copy.detail) {
            const detailEl = document.createElement('div');
            detailEl.className = 'ai-proposal-detail';
            detailEl.textContent = copy.detail;
            info.append(detailEl);
        }

        row.append(checkbox, info);
        list.append(row);
    });

    card.append(list);

    const foot = document.createElement('div');
    foot.className = 'ai-proposal-foot';

    const applyBtn = document.createElement('button');
    applyBtn.type = 'button';
    applyBtn.className = 'ai-proposal-btn';
    applyBtn.replaceChildren(icon('check'), proposal.button_label || 'Confirm & Save');

    // One key per card: pressing "Retry Save" after a lost answer saves nothing twice.
    const requestKey = window.crypto?.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;

    const failed = text => {
        applyBtn.disabled = false;
        applyBtn.replaceChildren(icon('check'), proposal.button_label || 'Retry Save');
        foot.querySelector('.ai-proposal-error')?.remove();
        const errEl = document.createElement('div');
        errEl.className = 'ai-proposal-error';
        errEl.textContent = text;
        foot.append(errEl);
    };

    applyBtn.addEventListener('click', async () => {
        const selected = checkboxes.filter(entry => entry.checkbox.checked).map(entry => entry.item);
        if (selected.length === 0) {
            failed('Tick at least one item first.');
            return;
        }

        applyBtn.disabled = true;
        applyBtn.textContent = 'Saving to workspace…';

        try {
            const res = await fetch(applyUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    action: proposal.action,
                    items: selected,
                    request_key: requestKey,
                }),
            });
            const outcome = await readAnswer(res);
            if (!res.ok || !outcome.ok) {
                failed(outcome.message || 'Could not save items. Check your role permissions.');
                return;
            }

            checkboxes.forEach(entry => {
                entry.checkbox.disabled = true;
            });

            document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));

            foot.replaceChildren();
            const doneBox = document.createElement('div');
            doneBox.className = 'ai-proposal-done';

            const doneMsg = document.createElement('span');
            doneMsg.replaceChildren(icon('check'), outcome.message || 'Saved in your workspace.');
            doneBox.append(doneMsg);

            if (outcome.redirect_url) {
                const link = document.createElement('a');
                link.className = 'ai-proposal-link';
                link.href = outcome.redirect_url;
                link.dataset.dialogClose = '';
                link.replaceChildren(outcome.redirect_label || 'Open record', icon('forward'));
                doneBox.append(link);
            }

            foot.append(doneBox);
            scrollFeed();
        } catch {
            failed(connectionWords());
        }
    });

    foot.append(applyBtn);
    card.append(foot);

    return card;
}

function shortModelLabel(rawModel, latencyMs) {
    if (!rawModel) return 'Aura';
    const short = rawModel.includes('/') ? rawModel.slice(rawModel.lastIndexOf('/') + 1) : rawModel;
    const clean = short.replace(/-\d{4,}$/, '');
    if (latencyMs && latencyMs > 0) {
        const secs = latencyMs >= 1000 ? `${(latencyMs / 1000).toFixed(1)}s` : `${latencyMs}ms`;
        return `${clean} · ${secs}`;
    }
    return clean;
}

const SKIPPED_SCHEMA_NAMES = new Set([
    '_token',
    '_method',
    'request_key',
    'revision',
    'boq_editor',
    'boq_settings',
    'payment_schedule_present',
    'work_form',
    'lead_form',
    'from_directory',
    'kind',
    'theme',
    'publication_status',
    'initialize_scope',
    'copy_source',
    'line',
    'definition',
    'remove_reference_image',
]);

function resolveControlLabel(el) {
    if (el.id) {
        const explicit = el.form?.querySelector(`label[for="${CSS.escape(el.id)}"]`);
        if (explicit) return explicit.textContent.replace(/\s+/g, ' ').trim();
    }
    const parentLabel = el.closest('label');
    if (parentLabel) {
        const clone = parentLabel.cloneNode(true);
        clone.querySelectorAll('input, select, textarea, small').forEach(node => node.remove());
        const text = clone.textContent.replace(/\s+/g, ' ').trim();
        if (text) return text;
    }
    return el.placeholder || el.name;
}

function collectFormSchema(form) {
    const fields = [];
    const seenRadios = new Set();
    const seenCheckboxes = new Set();

    Array.from(form.elements).forEach(el => {
        if (!el.name || SKIPPED_SCHEMA_NAMES.has(el.name)) return;
        if (el.closest('[hidden], [data-ai-autofill], template, [data-installment-rows], [data-field-builder-rows]')) return;

        const tag = el.tagName;
        const type = (el.type || '').toLowerCase();
        if (type === 'hidden' || type === 'file' || type === 'password' || type === 'submit' || type === 'button') {
            return;
        }

        if (type === 'radio') {
            if (seenRadios.has(el.name)) return;
            seenRadios.add(el.name);
            const radios = Array.from(form.querySelectorAll(`input[type="radio"][name="${CSS.escape(el.name)}"]`));
            const options = radios.map(r => ({
                value: r.value,
                text: (r.closest('label')?.textContent || r.value).replace(/\s+/g, ' ').trim().slice(0, 90),
            }));
            fields.push({
                name: el.name,
                type: 'radio',
                label: el.closest('fieldset')?.getAttribute('aria-label') || el.name,
                options,
            });
            return;
        }

        if (type === 'checkbox') {
            if (seenCheckboxes.has(el.name)) return;
            seenCheckboxes.add(el.name);
            fields.push({
                name: el.name,
                type: 'checkbox',
                label: resolveControlLabel(el).slice(0, 100),
            });
            return;
        }

        if (tag === 'SELECT') {
            const options = Array.from(el.options)
                .filter(opt => opt.value !== '__custom__' && !opt.hidden)
                .slice(0, 48)
                .map(opt => ({
                    value: opt.value,
                    text: opt.textContent.replace(/\s+/g, ' ').trim().slice(0, 100),
                }));
            fields.push({
                name: el.name,
                type: 'select',
                label: resolveControlLabel(el).slice(0, 100),
                options,
            });
            return;
        }

        fields.push({
            name: el.name,
            type: tag === 'TEXTAREA' ? 'textarea' : (type || 'text'),
            label: resolveControlLabel(el).slice(0, 100),
        });
    });

    return fields.slice(0, 58);
}

function flashFilledElement(el) {
    if (!el) return;
    const details = el.closest('details');
    if (details && !details.open) {
        details.open = true;
    }
    el.classList.add('is-ai-filled');
    setTimeout(() => {
        el.classList.remove('is-ai-filled');
    }, 3200);
}

function setSingleFormField(form, name, val) {
    const matching = Array.from(form.elements).filter(el => el.name === name && el.type !== 'hidden');
    if (matching.length === 0) return false;

    const first = matching[0];
    if (first.type === 'radio') {
        const target = matching.find(r => r.value === String(val));
        if (!target) return false;
        target.checked = true;
        target.dispatchEvent(new Event('change', { bubbles: true }));
        flashFilledElement(target.closest('label') || target);
        return true;
    }

    if (first.type === 'checkbox') {
        first.checked = Boolean(val);
        first.dispatchEvent(new Event('change', { bubbles: true }));
        flashFilledElement(first);
        return true;
    }

    if (first.tagName === 'SELECT') {
        const strVal = String(val);
        const hasOption = Array.from(first.options).some(opt => opt.value === strVal && !opt.disabled);
        if (!hasOption) return false;
        first.value = strVal;
        first.dispatchEvent(new Event('change', { bubbles: true }));
        flashFilledElement(first);
        return true;
    }

    first.disabled = false;
    first.value = String(val);
    first.dispatchEvent(new Event('input', { bubbles: true }));
    first.dispatchEvent(new Event('change', { bubbles: true }));
    flashFilledElement(first);
    return true;
}

function applyAutofillToForm(form, payload) {
    const values = payload.values && typeof payload.values === 'object' ? payload.values : {};
    const priorityOrder = [
        'room_display',
        'task_type',
        'catalogue_version',
        'category',
        'subcategory',
        'unit',
        'boq_measurement_mode',
        'measurement[method]',
        'measurement[dimension_unit]',
    ];

    let filledCount = 0;
    const appliedKeys = new Set();

    priorityOrder.forEach(key => {
        if (Object.prototype.hasOwnProperty.call(values, key)) {
            if (setSingleFormField(form, key, values[key])) {
                filledCount += 1;
            }
            appliedKeys.add(key);
        }
    });

    Object.entries(values).forEach(([key, val]) => {
        if (appliedKeys.has(key)) return;
        if (setSingleFormField(form, key, val)) {
            filledCount += 1;
        }
    });

    // Populate BOQ payment installment repeater if returned
    if (Array.isArray(payload.installments) && payload.installments.length > 0) {
        const rowsHost = form.querySelector('[data-installment-rows]');
        const tpl = form.querySelector('[data-installment-row-template]');
        if (rowsHost && tpl) {
            rowsHost.replaceChildren();
            payload.installments.forEach((stage, idx) => {
                const clone = tpl.content.firstElementChild.cloneNode(true);
                const labelInput = clone.querySelector('[data-installment-label]');
                const pctInput = clone.querySelector('[data-installment-percent]');
                if (labelInput) {
                    labelInput.name = `installments[${idx}][label]`;
                    labelInput.value = stage.label || '';
                    flashFilledElement(labelInput);
                }
                if (pctInput) {
                    pctInput.name = `installments[${idx}][percent]`;
                    pctInput.value = String(stage.percent ?? '');
                    flashFilledElement(pctInput);
                }
                rowsHost.append(clone);
            });
            rowsHost.dispatchEvent(new Event('input', { bubbles: true }));
            filledCount += payload.installments.length;
        }
    }

    // Populate Lead Form dynamic field builder if returned
    if (Array.isArray(payload.form_fields) && payload.form_fields.length > 0) {
        const builder = form.querySelector('[data-form-field-builder]');
        const rowsHost = builder?.querySelector('[data-field-builder-rows]');
        const tpl = builder?.querySelector('[data-field-builder-template]');
        if (builder && rowsHost && tpl && !builder.querySelector('[data-field-builder-editor]')?.hidden) {
            rowsHost.replaceChildren();
            payload.form_fields.forEach(ff => {
                const clone = tpl.content.firstElementChild.cloneNode(true);
                const lbl = clone.querySelector('[data-field-label]');
                const typ = clone.querySelector('[data-field-type]');
                const req = clone.querySelector('[data-field-required]');
                const ch = clone.querySelector('[data-field-choices]');
                if (lbl) lbl.value = ff.label || '';
                if (typ) typ.value = ff.type || 'text';
                if (req) req.checked = Boolean(ff.required);
                if (ch) ch.value = ff.choices || '';
                rowsHost.append(clone);
            });
            builder.dispatchEvent(new Event('change', { bubbles: true }));
            filledCount += payload.form_fields.length;
        } else if (builder) {
            const defArea = builder.querySelector('textarea[name="definition"]');
            if (defArea) {
                defArea.value = payload.form_fields
                    .map(ff => [ff.label, ff.type || 'text', ff.required ? 'required' : '', ff.choices || ''].join(' | '))
                    .join('\n');
                flashFilledElement(defArea);
                filledCount += 1;
            }
        }
    }

    form.dispatchEvent(new Event('input', { bubbles: true }));
    form.dispatchEvent(new Event('change', { bubbles: true }));

    return filledCount;
}

let autofillDelegated = false;

function bindAutofillDelegation() {
    if (autofillDelegated) return;
    autofillDelegated = true;

    const triggerAutofill = async bar => {
        const form = bar.closest('form');
        const input = bar.querySelector('[data-ai-autofill-input]');
        const btn = bar.querySelector('[data-ai-autofill-submit]');
        const btnText = bar.querySelector('[data-ai-autofill-btn-text]');
        const statusEl = bar.querySelector('[data-ai-autofill-status]');
        const url = bar.dataset.aiAutofillUrl || '';
        const csrf = bar.dataset.aiCsrf || '';
        const contextType = bar.dataset.aiAutofillContext || 'general';
        if (!form || !input || !btn || !url) return;

        const idea = input.value.trim();
        if (!idea) {
            input.focus();
            return;
        }

        const fields = collectFormSchema(form);
        if (fields.length === 0) return;

        btn.disabled = true;
        if (btnText) btnText.textContent = 'Filling…';
        if (statusEl) {
            statusEl.className = 'ai-autofill-hint';
            statusEl.textContent = 'Aura is mapping your idea to form fields…';
        }

        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    idea,
                    context_type: contextType,
                    fields,
                    supports_installments: Boolean(form.querySelector('[data-installments-builder]')),
                    supports_form_fields: Boolean(form.querySelector('[data-form-field-builder]')),
                }),
            });
            const payload = await readAnswer(res);
            if (!res.ok || !payload.ok) {
                if (statusEl) {
                    statusEl.className = 'ai-autofill-hint is-error';
                    statusEl.textContent = payload.message || 'Could not auto-fill fields.';
                }
                return;
            }

            const count = applyAutofillToForm(form, payload);
            if (statusEl) {
                statusEl.className = count > 0 ? 'ai-autofill-hint is-done' : 'ai-autofill-hint';
                if (count > 0) {
                    statusEl.replaceChildren(icon('check'), payload.summary || `Auto-filled ${count} fields`);
                } else {
                    statusEl.textContent = 'No matching fields changed — try adding a bit more detail.';
                }
            }
        } catch {
            if (statusEl) {
                statusEl.className = 'ai-autofill-hint is-error';
                statusEl.textContent = connectionWords();
            }
        } finally {
            btn.disabled = false;
            if (btnText) btnText.textContent = 'Auto-fill';
        }
    };

    document.addEventListener('click', event => {
        const btn = event.target.closest('[data-ai-autofill-submit]');
        if (!btn) return;
        const bar = btn.closest('[data-ai-autofill]');
        if (bar) {
            event.preventDefault();
            void triggerAutofill(bar);
        }
    });

    document.addEventListener('keydown', event => {
        if (event.key !== 'Enter') return;
        const input = event.target.closest('[data-ai-autofill-input]');
        if (!input) return;
        const bar = input.closest('[data-ai-autofill]');
        if (bar) {
            event.preventDefault();
            event.stopPropagation();
            void triggerAutofill(bar);
        }
    });
}

export function initializeAiAssistant() {
    bindAutofillDelegation();

    // 1. Provider preset auto-fill on /settings/ai-connect
    document.querySelectorAll('[data-ai-settings-root]').forEach(root => {
        if (root.dataset.aiBound === '1') return;
        root.dataset.aiBound = '1';

        const baseInput = root.querySelector('[data-ai-base-url]');
        const modelInput = root.querySelector('[data-ai-model-input]');
        const keyInput = root.querySelector('[data-ai-key-input]');

        root.addEventListener('change', event => {
            const radio = event.target.closest('[data-ai-provider-radio]');
            if (!radio) return;
            if (baseInput && radio.dataset.baseUrl) {
                baseInput.value = radio.dataset.baseUrl;
            }
            if (modelInput && radio.dataset.defaultModel) {
                modelInput.value = radio.dataset.defaultModel;
            }
            if (keyInput && radio.dataset.keyHint) {
                keyInput.placeholder = `Paste API key (e.g. ${radio.dataset.keyHint})`;
            }
        });
    });

    // 2. Modern Topbar Panel AI Co-Pilot Slide-Over Drawer
    document.querySelectorAll('[data-ai-copilot]').forEach(copilot => {
        if (copilot.dataset.aiBound === '1') return;
        copilot.dataset.aiBound = '1';

        const askUrl = copilot.dataset.aiAskUrl || '';
        const applyUrl = copilot.dataset.aiApplyUrl || '';
        const csrf = copilot.dataset.aiCsrf || '';
        const feed = copilot.querySelector('[data-ai-chat-feed]');
        const starter = copilot.querySelector('[data-ai-starter]');
        const messagesEl = copilot.querySelector('[data-ai-messages]') || feed;
        const form = copilot.querySelector('[data-ai-chat-form]');
        const input = copilot.querySelector('[data-ai-chat-input]');
        const submitBtn = copilot.querySelector('[data-ai-chat-submit]');
        const resetBtn = copilot.querySelector('[data-ai-reset]');
        const modelPill = copilot.querySelector('[data-ai-active-model]');
        if (!askUrl || !feed || !form || !input) return;

        // What was said so far, sealed by the server: sent with the next question, forgotten with "New".
        let memory = '';
        let conversation = 0;

        const scrollFeed = () => {
            requestAnimationFrame(() => {
                feed.scrollTop = feed.scrollHeight;
            });
        };

        const resizeTextarea = () => {
            const lineBreaks = (input.value.match(/\n/g) || []).length + 1;
            const charWrap = Math.ceil((input.value.length || 1) / 48);
            input.rows = Math.min(4, Math.max(1, Math.max(lineBreaks, charWrap)));
        };

        input.addEventListener('input', resizeTextarea);
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                form.requestSubmit();
            }
        });

        if (resetBtn) {
            resetBtn.addEventListener('click', () => {
                memory = '';
                conversation += 1;
                messagesEl.replaceChildren();
                if (starter) starter.hidden = false;
                input.value = '';
                resizeTextarea();
                input.focus();
            });
        }

        const appendUserTurn = text => {
            const turn = document.createElement('div');
            turn.className = 'ai-turn ai-turn-user';

            const bubble = document.createElement('div');
            bubble.className = 'ai-bubble-user';
            bubble.textContent = text;
            turn.append(bubble);

            messagesEl.append(turn);
            scrollFeed();
        };

        const appendThinkingTurn = () => {
            const turn = document.createElement('div');
            turn.className = 'ai-turn ai-turn-assistant';
            turn.append(createSparkleAvatar());

            const body = document.createElement('div');
            body.className = 'ai-turn-body';

            const card = document.createElement('div');
            card.className = 'ai-thinking-card';

            const dots = document.createElement('span');
            dots.className = 'ai-thinking-dots';
            for (let i = 0; i < 3; i += 1) {
                const dot = document.createElement('span');
                dot.className = 'ai-dot';
                dots.append(dot);
            }

            const label = document.createElement('span');
            label.className = 'ai-thinking-text';
            label.textContent = 'Analyzing your studio workspace…';

            card.append(dots, label);
            body.append(card);
            turn.append(body);

            messagesEl.append(turn);
            scrollFeed();
            return turn;
        };

        const appendAssistantTurn = (rawText, metaText, blocked = false, proposal = null) => {
            const turn = document.createElement('div');
            turn.className = `ai-turn ai-turn-assistant${blocked ? ' is-blocked' : ''}`;
            turn.append(createSparkleAvatar());

            const body = document.createElement('div');
            body.className = 'ai-turn-body';

            const metaRow = document.createElement('div');
            metaRow.className = 'ai-turn-meta';

            const metaLabel = document.createElement('span');
            metaLabel.className = 'ai-turn-model';
            metaLabel.textContent = metaText || 'Aura';
            metaRow.append(metaLabel);

            if (!blocked && rawText) {
                const copyBtn = document.createElement('button');
                copyBtn.type = 'button';
                copyBtn.className = 'ai-copy-btn';
                copyBtn.textContent = 'Copy';
                copyBtn.addEventListener('click', async () => {
                    try {
                        await navigator.clipboard.writeText(rawText);
                        copyBtn.replaceChildren(icon('check'), 'Copied');
                        setTimeout(() => {
                            copyBtn.textContent = 'Copy';
                        }, 1600);
                    } catch {
                        copyBtn.textContent = 'Copy';
                    }
                });
                metaRow.append(copyBtn);
            }

            body.append(metaRow);

            const bubble = document.createElement('div');
            bubble.className = 'ai-bubble-assistant';
            renderFormattedText(bubble, rawText);
            body.append(bubble);

            const proposalCard = !blocked ? buildProposalCard(proposal, applyUrl, csrf, scrollFeed) : null;
            if (proposalCard) {
                body.append(proposalCard);
            }

            turn.append(body);
            messagesEl.append(turn);
            scrollFeed();
        };

        const submitPrompt = async rawText => {
            const prompt = String(rawText || '').trim();
            if (!prompt || submitBtn?.disabled) return;

            if (starter) starter.hidden = true;
            appendUserTurn(prompt);
            input.value = '';
            resizeTextarea();
            if (submitBtn) submitBtn.disabled = true;

            const pendingTurn = appendThinkingTurn();
            const mine = conversation;

            try {
                const response = await fetch(askUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({
                        prompt,
                        current_path: window.location.pathname,
                        ...(memory ? { memory } : {}),
                    }),
                });
                const payload = await readAnswer(response);
                pendingTurn.remove();
                // "New" was pressed meanwhile: this answer belongs to the chat that is gone.
                if (mine !== conversation) return;
                if (payload.memory) memory = payload.memory;

                if (modelPill && payload.model && payload.model !== 'guardrail') {
                    modelPill.textContent = shortModelLabel(payload.model, 0);
                }

                const metaLabel = payload.blocked
                    ? 'Security & Syllabus Guardrail'
                    : shortModelLabel(payload.model, payload.latency_ms);

                appendAssistantTurn(
                    payload.reply || payload.message || 'Could not process the request.',
                    metaLabel,
                    Boolean(payload.blocked || !response.ok),
                    payload.proposal || null,
                );
            } catch {
                pendingTurn.remove();
                if (mine !== conversation) return;
                appendAssistantTurn(
                    connectionWords(),
                    'Connection Error',
                    true,
                );
            } finally {
                if (submitBtn) submitBtn.disabled = false;
                input.focus();
            }
        };

        form.addEventListener('submit', event => {
            event.preventDefault();
            void submitPrompt(input.value);
        });

        copilot.addEventListener('click', event => {
            const chip = event.target.closest('[data-ai-quick-prompt]');
            if (!chip) return;
            void submitPrompt(chip.dataset.aiQuickPrompt || '');
        });
    });
}
