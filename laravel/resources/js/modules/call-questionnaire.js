import { officeTime, parseWall, wallLabel, wallNow } from './date-time-picker';

const FOLLOW_UP_HOURS = { '1h': 1, '2h': 2 };
const FOLLOW_UP_DAYS = { tomorrow: 1, '2d': 2, '3d': 3, next: 7 };

/**
 * Says when the chosen follow-up will be due. This is only a preview for the caller: the server
 * decides (App\Domain\Crm\FollowUpTime) and follows the same office-time rule.
 */
function followUpPreview(choice, customValue, { opens, closes }) {
    if (choice === 'none') return 'No follow-up will be planned. Any open follow-up of this lead is closed.';
    if (choice === 'custom') {
        const chosen = parseWall(customValue);

        return chosen ? `Follow-up: ${wallLabel(chosen)}` : 'Choose the date and time below.';
    }
    const now = wallNow();
    const [openHour, openMinute] = opens.split(':').map(Number);
    const opening = day => new Date(Date.UTC(day.getUTCFullYear(), day.getUTCMonth(), day.getUTCDate(), openHour, openMinute));
    const later = (moment, hours) => new Date(moment.getTime() + hours * 3600000);
    if (!(choice in FOLLOW_UP_HOURS)) return `Follow-up: ${wallLabel(opening(later(now, 24 * (FOLLOW_UP_DAYS[choice] ?? 1))), now)}`;
    const due = later(now, FOLLOW_UP_HOURS[choice]);
    const time = due.toISOString().slice(11, 16);
    if (time >= opens && time <= closes) return `Follow-up: ${wallLabel(due, now)}`;

    return `Follow-up: ${wallLabel(opening(time < opens ? due : later(due, 24)), now)} (moved into office time)`;
}

/** Shows the questions of the questionnaire that is chosen in the list beside them. */
export function initializeLeadQuestionnairePreview(workspace) {
    if (!workspace || workspace.dataset.leadQBound === '1') return;
    workspace.dataset.leadQBound = '1';

    const title = workspace.querySelector('[data-lead-questionnaire-title]');
    const questions = workspace.querySelector('[data-lead-questionnaire-questions]');
    if (!title || !questions) return;

    const render = () => {
        const chosen = workspace.querySelector('input[name="form"]:checked');
        if (!chosen) return;

        title.textContent = chosen.dataset.title;
        const rows = JSON.parse(chosen.dataset.questions || '[]').map(question => {
            const row = document.createElement('li');
            const label = document.createElement('strong');
            const hint = document.createElement('small');
            label.textContent = question.label;
            hint.textContent = question.hint;
            row.append(label, hint);
            return row;
        });
        questions.replaceChildren(...rows);
    };
    workspace.addEventListener('change', render);
    // The browser may have brought another choice back than the one the page was made with.
    render();
}

function parseDefinitionLines(definition) {
    return String(definition || '')
        .split(/\r?\n/)
        .map(line => line.trim())
        .filter(Boolean)
        .map(line => {
            const parts = line.split('|');
            const label = (parts[0] ?? '').trim();
            const rawType = (parts[1] ?? '').trim() || 'text';
            const type = ['text', 'location', 'textarea', 'number', 'date', 'select'].includes(rawType) ? rawType : 'text';
            const required = (parts[2] ?? '').trim() === 'required';
            const options = type === 'select' ? parts.slice(3).join('|').trim() : '';
            return { label, type, required, options };
        });
}

function bindV61CallForm(form) {
    if (!form || form.dataset.callInitialized === '1') return;
    form.dataset.callInitialized = '1';

    const templates = JSON.parse(form.dataset.templates || '[]');
    const connInput = form.querySelector('[data-call-connection-input]');
    const dispInput = form.querySelector('[data-call-disposition-input]');
    const followInput = form.querySelector('[data-call-followup-input]');
    const noticeEl = form.querySelector('[data-call-notice]');
    const notesEl = form.querySelector('[data-call-notes]');
    const notesReqEl = form.querySelector('[data-call-notes-req]');

    const qSection = form.querySelector('[data-call-q-section]');
    const qHeading = form.querySelector('[data-call-q-heading]');
    const qHint = form.querySelector('[data-call-q-hint]');
    const qToggle = form.querySelector('[data-call-q-toggle]');
    const qToggleLabel = form.querySelector('[data-call-q-toggle-label]');
    const prepareHidden = form.querySelector('[data-call-prepare-hidden]');
    const internalHidden = form.querySelector('[data-call-internal-hidden]');
    const qBody = form.querySelector('[data-call-q-body]');
    const formSelect = form.querySelector('[data-call-form-select]');
    const builderHeading = form.querySelector('[data-call-builder-heading]');
    const builderSub = form.querySelector('[data-call-builder-sub]');
    const fieldCountEl = form.querySelector('[data-call-field-count]');
    const titleInput = form.querySelector('[data-call-form-title]');
    const defTextarea = form.querySelector('[data-call-definition]');
    const qRows = form.querySelector('[data-call-q-rows]');
    const qRowTpl = form.querySelector('[data-call-q-row-tpl]');
    const resetTplBtn = form.querySelector('[data-call-q-reset]');
    const previewBtn = form.querySelector('[data-call-q-preview-btn]');
    const previewBox = form.querySelector('[data-call-q-preview]');
    const internalBox = form.querySelector('[data-call-internal-box]');
    const internalFields = form.querySelector('[data-call-internal-fields]');

    const followSection = form.querySelector('[data-call-followup-section]');
    const followCustomWrap = form.querySelector('[data-call-followup-custom]');
    const followCustomDt = form.querySelector('[data-call-followup-dt]');
    const followHint = form.querySelector('[data-call-followup-hint]');

    const visitSection = form.querySelector('[data-call-visit-section]');
    const visitToggle = form.querySelector('[data-call-visit-toggle]');
    const skipVisit = form.querySelector('[data-call-skip-visit]');
    const visitFields = form.querySelector('[data-call-visit-fields]');
    const visitDt = form.querySelector('[data-call-visit-dt]');
    const visitTitle = form.querySelector('[data-call-visit-title]');
    const visitAssignee = form.querySelector('[data-call-visit-assignee]');
    const visitLoc = form.querySelector('[data-call-visit-loc]');
    const visitNotes = form.querySelector('[data-call-visit-notes]');
    const boqSection = form.querySelector('[data-call-boq-section]');
    const boqToggle = form.querySelector('[data-call-boq-toggle]');
    const boqHint = form.querySelector('[data-call-boq-hint]');

    const submitBtn = form.querySelector('[data-call-submit]');

    const drafts = new Map();
    const internalCache = new Map();
    let currentKind = 'high';

    const getTemplateListForKind = kind => {
        const list = templates.filter(t => t.kind === kind || (kind !== 'negative' && t.kind === 'any'));
        if (drafts.has('__new__|' + kind)) {
            list.push({ id: '__new__', kind, title: drafts.get('__new__|' + kind).title || 'New questionnaire (draft)', definition: '' });
        }
        return list;
    };

    const ensureDraft = (kind, tplId) => {
        const key = `${tplId}|${kind}`;
        if (!drafts.has(key)) {
            if (tplId === '__new__') {
                drafts.set(key, {
                    title: kind === 'negative' ? 'Custom rejection feedback' : 'Custom interior requirements',
                    fields: [{ label: '', type: 'text', required: true, options: '' }],
                });
            } else {
                const tpl = templates.find(t => t.id === tplId) || templates[0];
                drafts.set(key, {
                    title: tpl?.title ?? 'Questionnaire',
                    fields: parseDefinitionLines(tpl?.definition ?? ''),
                });
            }
        }
        return drafts.get(key);
    };

    const readRowsIntoDraft = () => {
        const tplId = formSelect.value;
        if (!tplId) return null;
        const draft = ensureDraft(currentKind, tplId);
        draft.title = titleInput.value;
        draft.fields = [...qRows.querySelectorAll('[data-call-q-row]')].map(row => ({
            label: row.querySelector('[data-q-label]').value,
            type: row.querySelector('[data-q-type]').value,
            required: row.querySelector('[data-q-required]').checked,
            options: row.querySelector('[data-q-options]').value,
        }));
        return draft;
    };

    const serializeDefinition = draft => {
        if (!draft) {
            defTextarea.value = '';
            return;
        }
        defTextarea.value = draft.fields
            .filter(f => f.label.trim() !== '')
            .map(f => {
                const opts = f.type === 'select' ? f.options.trim() : '';
                return [f.label.trim().replace(/\|/g, '/'), f.type, f.required ? 'required' : '', opts].join(' | ').replace(/(?:\s*\|\s*)+$/, '');
            })
            .join('\n');
    };

    const buildFieldControl = (f, index, forInternal) => {
        const wrap = document.createElement('label');
        wrap.className = 'field';
        wrap.textContent = (f.label.trim() || `Question ${index + 1}`) + (f.required ? ' *' : '');
        const tag = f.type === 'textarea' ? 'textarea' : (f.type === 'select' ? 'select' : 'input');
        const ctrl = document.createElement(tag);
        if (forInternal) {
            const key = `field_${index + 1}`;
            ctrl.name = `internal_answers[${key}]`;
            ctrl.required = Boolean(f.required && qToggle.checked && currentKind === 'negative');
            ctrl.value = internalCache.get(key) ?? '';
            ctrl.addEventListener('input', () => internalCache.set(key, ctrl.value));
        } else {
            ctrl.disabled = true;
        }
        if (f.type === 'select') {
            ctrl.append(new Option('Choose an option', ''));
            const sep = f.options.includes('|') ? '|' : ',';
            f.options.split(sep).map(s => s.trim()).filter(Boolean).forEach(opt => ctrl.append(new Option(opt, opt)));
        } else if (f.type === 'textarea') {
            ctrl.rows = 2;
        } else if (f.type === 'number') {
            ctrl.type = 'number';
            ctrl.min = '0';
            ctrl.step = 'any';
        } else if (f.type === 'date') {
            ctrl.type = 'date';
        } else {
            ctrl.type = 'text';
        }
        wrap.append(ctrl);
        return wrap;
    };

    const syncPreviewAndInternal = draft => {
        fieldCountEl.textContent = `${draft.fields.length} ${draft.fields.length === 1 ? 'field' : 'fields'}`;
        serializeDefinition(draft);

        if (!previewBox.hidden) {
            const titleEl = document.createElement('strong');
            titleEl.textContent = draft.title || 'Questionnaire preview';
            const controls = draft.fields.map((f, idx) => buildFieldControl(f, idx, false));
            previewBox.replaceChildren(titleEl, ...controls);
        }

        const showInternal = currentKind === 'negative' && qToggle.checked;
        internalBox.hidden = !showInternal;
        if (showInternal) {
            internalFields.replaceChildren(...draft.fields.map((f, idx) => buildFieldControl(f, idx, true)));
        } else {
            internalFields.replaceChildren();
        }
    };

    const renderDraftRows = draft => {
        const nodes = draft.fields.map((f, idx) => {
            const node = qRowTpl.content.firstElementChild.cloneNode(true);
            node.querySelector('[data-q-num]').textContent = `Question ${idx + 1}`;
            node.querySelector('[data-q-label]').value = f.label;
            node.querySelector('[data-q-type]').value = f.type;
            node.querySelector('[data-q-required]').checked = Boolean(f.required);
            const optWrap = node.querySelector('[data-q-options-wrap]');
            const optInput = node.querySelector('[data-q-options]');
            optInput.value = f.options;
            optWrap.hidden = f.type !== 'select';
            node.querySelector('[data-q-remove]').disabled = draft.fields.length <= 1;
            return node;
        });
        qRows.replaceChildren(...nodes);
        titleInput.value = draft.title;
        const isNew = formSelect.value === '__new__';
        builderHeading.textContent = isNew ? 'New questionnaire' : 'Customize selected template';
        builderSub.textContent = isNew
            ? 'Define questions directly for this lead.'
            : 'Changes apply only to this lead; original template stays unchanged.';
        resetTplBtn.hidden = isNew;
        syncPreviewAndInternal(draft);
    };

    const syncFormSelectOptions = kind => {
        const options = getTemplateListForKind(kind);
        const prev = formSelect.value;
        formSelect.replaceChildren(...options.map(opt => new Option(opt.title, opt.id)));
        if (options.some(o => o.id === prev)) {
            formSelect.value = prev;
        } else if (options.length) {
            formSelect.value = options[0].id;
        }
        const draft = ensureDraft(kind, formSelect.value);
        renderDraftRows(draft);
    };

    const refreshFollowHint = () => {
        if (!followHint) return;
        followHint.textContent = currentKind === 'negative'
            ? ''
            : followUpPreview(followInput.value, followCustomDt.value, officeTime(followCustomDt));
    };
    /** Empties a date field and tells its calendar, which cannot see a value set from code. */
    const clearPicked = field => {
        field.value = '';
        field.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const refreshAll = () => {
        const conn = connInput.value;
        const disp = dispInput.value;
        form.querySelectorAll('[data-call-conn]').forEach(btn => {
            const active = btn.dataset.callConn === conn;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', String(active));
        });
        let activeChip = null;
        form.querySelectorAll('[data-call-group]').forEach(group => {
            const visible = group.dataset.callGroup === conn;
            group.hidden = !visible;
            group.querySelectorAll('[data-call-outcome]').forEach(chip => {
                const selected = visible && chip.dataset.callOutcome === disp;
                chip.classList.toggle('is-selected', selected);
                chip.setAttribute('aria-pressed', String(selected));
                const check = chip.querySelector('.v61-chip-check');
                if (check) check.hidden = !selected;
                if (selected) activeChip = chip;
            });
        });

        currentKind = activeChip?.dataset.callKind || 'retry';
        const isQual = currentKind === 'high' || currentKind === 'medium';
        const isNegative = currentKind === 'negative';
        const hasQuestionnaire = isQual || isNegative;

        noticeEl.hidden = !isNegative;
        noticeEl.textContent = 'Lead will be marked Lost / Closed';
        noticeEl.dataset.tone = currentKind;

        // A BOQ confirmation is sent with the call remark, so the remark is needed then too.
        const boqConfirmed = Boolean(boqToggle?.checked) && conn === 'Connected' && !isNegative;
        notesEl.required = isQual || boqConfirmed;
        notesReqEl.hidden = !(isQual || boqConfirmed);

        qSection.hidden = !hasQuestionnaire;
        if (hasQuestionnaire) {
            qHeading.textContent = isNegative
                ? 'Internal rejection feedback'
                : (currentKind === 'high' ? 'High interest questionnaire' : 'Medium interest questionnaire');
            qHint.textContent = isNegative
                ? 'Internal rejection feedback only. No questionnaire is sent to a rejected lead.'
                : 'Select a prebuilt form or create a new one directly here.';
            qToggleLabel.textContent = isNegative
                ? 'Record internal rejection reason'
                : 'Send client questionnaire after saving';
            prepareHidden.value = isQual && qToggle.checked ? '1' : '0';
            internalHidden.value = isNegative && qToggle.checked ? '1' : '0';
            qBody.hidden = !qToggle.checked;
            syncFormSelectOptions(currentKind);
        } else {
            prepareHidden.value = '0';
            internalHidden.value = '0';
            qBody.hidden = true;
        }

        followSection.hidden = isNegative;
        const followVal = followInput.value;
        form.querySelectorAll('[data-call-followup]').forEach(chip => {
            const selected = chip.dataset.callFollowup === followVal;
            chip.classList.toggle('is-selected', selected);
            chip.setAttribute('aria-pressed', String(selected));
            const check = chip.querySelector('.v61-chip-check');
            if (check) check.hidden = !selected;
        });
        const showCustomFollow = !isNegative && followVal === 'custom';
        followCustomWrap.hidden = !showCustomFollow;
        followCustomDt.required = showCustomFollow;
        refreshFollowHint();

        const canVisit = conn === 'Connected' && !isNegative;
        if (visitSection) visitSection.hidden = !canVisit;
        if (visitToggle) visitToggle.disabled = !canVisit;
        if (skipVisit) skipVisit.disabled = !canVisit;
        if (!canVisit) {
            if (visitToggle) visitToggle.checked = false;
            if (skipVisit) skipVisit.checked = false;
        }
        const showVisit = Boolean(canVisit && visitToggle?.checked);
        if (visitFields) visitFields.hidden = !showVisit;
        if (visitDt) {
            visitDt.disabled = !showVisit;
            visitDt.required = showVisit;
        }
        if (visitTitle) visitTitle.disabled = !showVisit;
        if (visitAssignee) visitAssignee.disabled = !showVisit;
        if (visitLoc) {
            visitLoc.disabled = !showVisit;
            visitLoc.required = showVisit;
        }
        if (visitNotes) visitNotes.disabled = !showVisit;

        // Like a visit decision, the BOQ confirmation belongs to a connected, positive call.
        if (boqSection) boqSection.hidden = !canVisit;
        if (boqToggle) {
            boqToggle.disabled = !canVisit;
            if (!canVisit) boqToggle.checked = false;
        }
        if (boqHint) boqHint.hidden = !boqToggle?.checked;

        const optionalCard = form.querySelector('.v61-optional-card');
        if (optionalCard) {
            optionalCard.hidden = visitSection.hidden && qSection.hidden && (!boqSection || boqSection.hidden);
        }

        submitBtn.textContent = isNegative ? 'Save & close lead' : 'Save call log';
    };

    form.addEventListener('click', event => {
        const connBtn = event.target.closest('[data-call-conn]');
        if (connBtn) {
            connInput.value = connBtn.dataset.callConn;
            const firstChip = form.querySelector(`[data-call-group="${connInput.value}"] [data-call-outcome]`);
            dispInput.value = firstChip?.dataset.callOutcome || '';
            qToggle.checked = false;
            refreshAll();
            return;
        }
        const outBtn = event.target.closest('[data-call-outcome]');
        if (outBtn) {
            dispInput.value = outBtn.dataset.callOutcome;
            refreshAll();
            return;
        }
        const folBtn = event.target.closest('[data-call-followup]');
        if (folBtn) {
            followInput.value = folBtn.dataset.callFollowup;
            refreshAll();
            if (followInput.value === 'custom' && !followCustomDt.value) followCustomDt.dispatchEvent(new CustomEvent('dtp:open'));
            return;
        }
        if (event.target.closest('[data-call-create-form]')) {
            qToggle.checked = true;
            ensureDraft(currentKind, '__new__');
            refreshAll();
            formSelect.value = '__new__';
            renderDraftRows(ensureDraft(currentKind, '__new__'));
            titleInput.focus();
            return;
        }
        if (event.target.closest('[data-call-q-add]')) {
            const draft = readRowsIntoDraft();
            if (!draft || draft.fields.length >= 30) return;
            draft.fields.push({ label: '', type: 'text', required: false, options: '' });
            renderDraftRows(draft);
            qRows.lastElementChild?.querySelector('[data-q-label]')?.focus();
            return;
        }
        const remBtn = event.target.closest('[data-q-remove]');
        if (remBtn) {
            const draft = readRowsIntoDraft();
            if (!draft || draft.fields.length <= 1) return;
            const idx = [...qRows.querySelectorAll('[data-call-q-row]')].indexOf(remBtn.closest('[data-call-q-row]'));
            if (idx >= 0) draft.fields.splice(idx, 1);
            renderDraftRows(draft);
            return;
        }
        if (event.target.closest('[data-call-q-reset]')) {
            drafts.delete(`${formSelect.value}|${currentKind}`);
            renderDraftRows(ensureDraft(currentKind, formSelect.value));
            return;
        }
        if (event.target.closest('[data-call-q-preview-btn]')) {
            const draft = readRowsIntoDraft();
            previewBox.hidden = !previewBox.hidden;
            previewBtn.textContent = previewBox.hidden ? 'Preview form' : 'Hide preview';
            if (draft) syncPreviewAndInternal(draft);
            return;
        }
        if (event.target.closest('[data-call-reset]')) {
            connInput.value = 'Connected';
            dispInput.value = 'Interested';
            followInput.value = '2h';
            notesEl.value = '';
            qToggle.checked = false;
            if (visitToggle) visitToggle.checked = false;
            if (skipVisit) skipVisit.checked = false;
            if (boqToggle) boqToggle.checked = false;
            if (visitDt) clearPicked(visitDt);
            if (visitNotes) visitNotes.value = '';
            clearPicked(followCustomDt);
            drafts.clear();
            internalCache.clear();
            previewBox.hidden = true;
            previewBtn.textContent = 'Preview form';
            refreshAll();
        }
    });

    notesEl?.addEventListener('input', () => {
        delete notesEl.dataset.prefilled;
    });
    qToggle.addEventListener('change', refreshAll);
    visitToggle?.addEventListener('change', () => {
        if (visitToggle.checked && skipVisit) skipVisit.checked = false;
        // A visit still to come and a BOQ request do not go together: the request waits for the visit.
        if (visitToggle.checked && boqToggle) boqToggle.checked = false;
        refreshAll();
    });
    boqToggle?.addEventListener('change', () => {
        if (boqToggle.checked && visitToggle) visitToggle.checked = false;
        refreshAll();
    });
    skipVisit?.addEventListener('change', () => {
        if (skipVisit.checked && visitToggle) visitToggle.checked = false;
        refreshAll();
    });
    formSelect.addEventListener('change', () => {
        renderDraftRows(ensureDraft(currentKind, formSelect.value));
    });

    qRows.addEventListener('input', () => {
        const draft = readRowsIntoDraft();
        if (draft) syncPreviewAndInternal(draft);
    });
    qRows.addEventListener('change', event => {
        if (event.target.matches('[data-q-type]')) {
            const row = event.target.closest('[data-call-q-row]');
            row.querySelector('[data-q-options-wrap]').hidden = event.target.value !== 'select';
        }
        const draft = readRowsIntoDraft();
        if (draft) syncPreviewAndInternal(draft);
    });
    titleInput.addEventListener('input', () => {
        const draft = readRowsIntoDraft();
        if (draft) syncPreviewAndInternal(draft);
    });

    form.addEventListener('submit', () => {
        if (!qSection.hidden && qToggle.checked) {
            const draft = readRowsIntoDraft();
            serializeDefinition(draft);
        }
    });

    followCustomDt.addEventListener('change', refreshFollowHint);

    refreshAll();
}

export function initializeCallQuestionnaire(scope = document) {
    if (!scope) return;
    if (scope.matches?.('[data-v61-call-form]')) {
        bindV61CallForm(scope);
        return;
    }
    scope.querySelectorAll?.('[data-v61-call-form]').forEach(bindV61CallForm);
}
