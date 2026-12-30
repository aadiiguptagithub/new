function parseJsonAttr(el, attr, fallback) {
    try {
        const raw = el.getAttribute(attr);
        return raw ? JSON.parse(raw) : fallback;
    } catch {
        return fallback;
    }
}

export function initializeLeadDistribution() {
    const root = document.querySelector('[data-dist-root]');
    if (!root || root.dataset.distBound === '1') return;
    root.dataset.distBound = '1';

    const storeUrl = root.getAttribute('data-store-url') || '';
    const simulateUrl = root.getAttribute('data-simulate-url') || '';
    const rulesMap = parseJsonAttr(root, 'data-rules', {});
    const suggestionsMap = parseJsonAttr(root, 'data-suggestions', {});
    const operatorsMap = parseJsonAttr(root, 'data-operators', {});
    const fieldGroups = parseJsonAttr(root, 'data-field-groups', {});
    const customFields = parseJsonAttr(root, 'data-custom-fields', {});

    // Instant client-side tab switching (no full page reload)
    const tabs = Array.from(root.querySelectorAll('[data-dist-tab]'));
    const panels = Array.from(root.querySelectorAll('[data-dist-panel]'));
    tabs.forEach((tab) => {
        tab.addEventListener('click', (event) => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const target = tab.getAttribute('data-dist-tab');
            tabs.forEach((t) => t.classList.toggle('is-active', t === tab));
            panels.forEach((p) => {
                p.hidden = p.getAttribute('data-dist-panel') !== target;
            });
            try {
                const url = new URL(tab.href, window.location.origin);
                window.history.replaceState({}, '', url.toString());
            } catch {
                // Ignore history errors
            }
        });
    });

    const modal = document.getElementById('dist-rule-modal');
    const form = modal?.querySelector('[data-dist-form]');
    if (!modal || !form) return;

    const modalTitle = modal.querySelector('[data-dist-modal-title]');
    const methodInput = form.querySelector('[data-dist-form-method]');
    const errorBox = form.querySelector('[data-dist-form-error]');
    const nameInput = form.querySelector('[data-dist-name]');
    const primaryFieldSelect = form.querySelector('[data-dist-primary-field]');
    const matchBar = form.querySelector('[data-dist-match-bar]');
    const matchModeSelect = form.querySelector('[data-dist-match-mode]');
    const conditionsList = form.querySelector('[data-dist-conditions-list]');
    const addCondBtn = form.querySelector('[data-dist-add-condition]');
    const fallbackCheckbox = form.querySelector('[data-dist-fallback]');
    const fifoWrap = form.querySelector('[data-dist-fifo-wrap]');
    const fifoMaxInput = form.querySelector('[data-dist-fifo-max]');
    const shareMethodSelect = form.querySelector('[data-dist-method]');
    const methodHint = form.querySelector('[data-dist-method-hint]');
    const pctControls = form.querySelector('[data-dist-pct-controls]');
    const pctMeter = form.querySelector('[data-dist-pct-meter]');
    const splitEqualBtn = form.querySelector('[data-dist-split-equal]');
    const userSearchInput = form.querySelector('[data-dist-user-search]');
    const userCounter = form.querySelector('[data-dist-user-counter]');
    const userItems = Array.from(form.querySelectorAll('[data-dist-user-item]'));
    const capsList = form.querySelector('[data-dist-caps-list]');
    const emailNotifyCheck = form.querySelector('[data-dist-email-notify]');
    const hiddenTargetsBox = form.querySelector('[data-dist-hidden-targets]');
    const datalist = form.querySelector('[data-dist-datalist]');

    // Store per-member cap/pause state keyed by member public_id
    let memberExtras = {};

    function populateDatalist(fieldKey) {
        if (!datalist) return;
        const list = suggestionsMap[fieldKey] || [];
        datalist.replaceChildren();
        list.forEach((item) => {
            const opt = document.createElement('option');
            opt.value = item;
            datalist.appendChild(opt);
        });
    }

    function buildFieldOptions(selectEl, selectedValue) {
        selectEl.replaceChildren();
        Object.entries(fieldGroups).forEach(([groupLabel, fields]) => {
            const group = document.createElement('optgroup');
            group.label = groupLabel;
            Object.entries(fields).forEach(([k, lbl]) => {
                const opt = document.createElement('option');
                opt.value = k;
                opt.textContent = lbl;
                if (k === selectedValue) opt.selected = true;
                group.appendChild(opt);
            });
            selectEl.appendChild(group);
        });
        const customEntries = Object.entries(customFields);
        if (customEntries.length > 0) {
            const cGroup = document.createElement('optgroup');
            cGroup.label = 'Discovered Custom Fields';
            customEntries.forEach(([k, lbl]) => {
                const opt = document.createElement('option');
                opt.value = k;
                opt.textContent = lbl;
                if (k === selectedValue) opt.selected = true;
                cGroup.appendChild(opt);
            });
            selectEl.appendChild(cGroup);
        }
    }

    function buildOperatorOptions(selectEl, selectedValue) {
        selectEl.replaceChildren();
        Object.entries(operatorsMap).forEach(([k, lbl]) => {
            const opt = document.createElement('option');
            opt.value = k;
            opt.textContent = lbl;
            if (k === selectedValue) opt.selected = true;
            selectEl.appendChild(opt);
        });
    }

    function syncConditionIndices() {
        const rows = Array.from(conditionsList.querySelectorAll('[data-dist-cond-row]'));
        matchBar.hidden = rows.length < 2;
        rows.forEach((row, idx) => {
            const isPrimary = idx === 0;
            row.classList.toggle('is-primary-cond', isPrimary);
            const fieldWrap = row.querySelector('[data-cond-field-wrap]');
            if (fieldWrap) fieldWrap.hidden = isPrimary;
            const removeBtn = row.querySelector('[data-cond-remove]');
            if (removeBtn) removeBtn.hidden = isPrimary && rows.length === 1;

            row.querySelector('[data-cond-field]').name = `conditions[${idx}][field_key]`;
            row.querySelector('[data-cond-custom]').name = `conditions[${idx}][custom_key]`;
            row.querySelector('[data-cond-operator]').name = `conditions[${idx}][operator]`;
            row.querySelector('[data-cond-value]').name = `conditions[${idx}][value]`;

            if (isPrimary && primaryFieldSelect) {
                const fVal = row.querySelector('[data-cond-field]').value;
                primaryFieldSelect.value = fVal;
                populateDatalist(fVal);
            }
        });
    }

    function createConditionRow(initial = {}) {
        const fieldKey = initial.field_key || 'source';
        const operator = initial.operator || 'equals';
        const customKey = initial.custom_key || '';
        const value = initial.value || '';

        const row = document.createElement('div');
        row.className = 'dist-cond-row';
        row.setAttribute('data-dist-cond-row', '1');

        const fieldWrap = document.createElement('label');
        fieldWrap.className = 'field dist-cond-field-wrap';
        fieldWrap.setAttribute('data-cond-field-wrap', '1');
        const fieldSpan = document.createElement('span');
        fieldSpan.textContent = 'Field';
        const fieldSelect = document.createElement('select');
        fieldSelect.setAttribute('data-cond-field', '1');
        buildFieldOptions(fieldSelect, fieldKey);
        fieldWrap.append(fieldSpan, fieldSelect);

        const customWrap = document.createElement('label');
        customWrap.className = 'field dist-cond-custom-wrap';
        customWrap.setAttribute('data-cond-custom-wrap', '1');
        const customSpan = document.createElement('span');
        customSpan.textContent = 'Custom key *';
        const customInput = document.createElement('input');
        customInput.type = 'text';
        customInput.placeholder = 'e.g. course, branch';
        customInput.value = customKey;
        customInput.setAttribute('data-cond-custom', '1');
        customWrap.append(customSpan, customInput);

        const grid = document.createElement('div');
        grid.className = 'dist-grid-2 dist-cond-pair';

        const opLabel = document.createElement('label');
        opLabel.className = 'field';
        const opSpan = document.createElement('span');
        opSpan.textContent = 'Operator';
        const opSelect = document.createElement('select');
        opSelect.setAttribute('data-cond-operator', '1');
        buildOperatorOptions(opSelect, operator);
        opLabel.append(opSpan, opSelect);

        const valLabel = document.createElement('label');
        valLabel.className = 'field';
        const valSpan = document.createElement('span');
        valSpan.textContent = 'Value *';
        const valInput = document.createElement('input');
        valInput.type = 'text';
        valInput.value = value;
        valInput.setAttribute('list', 'dist-value-suggestions');
        valInput.placeholder = 'Type value or comma-separated values';
        valInput.setAttribute('data-cond-value', '1');
        const valHelp = document.createElement('small');
        valHelp.className = 'dist-help';
        valHelp.textContent = 'Suggestions appear as you type. Separate multiple values with commas.';
        valLabel.append(valSpan, valInput, valHelp);

        grid.append(opLabel, valLabel);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'dist-cond-remove';
        removeBtn.setAttribute('data-cond-remove', '1');
        removeBtn.textContent = 'Remove';
        removeBtn.addEventListener('click', () => {
            row.remove();
            syncConditionIndices();
        });

        function refreshRowVisibility() {
            const fk = fieldSelect.value;
            const op = opSelect.value;
            const needsCustom = fk === 'custom_field' || fk === 'custom_param';
            customWrap.hidden = !needsCustom;
            customInput.required = needsCustom && !fallbackCheckbox.checked;

            const noValueOp = op === 'is_empty' || op === 'is_not_empty';
            valInput.disabled = noValueOp;
            valInput.required = !noValueOp && !fallbackCheckbox.checked;
            if (noValueOp) valInput.value = '';
        }

        fieldSelect.addEventListener('change', () => {
            refreshRowVisibility();
            populateDatalist(fieldSelect.value);
        });
        opSelect.addEventListener('change', refreshRowVisibility);
        valInput.addEventListener('focus', () => populateDatalist(fieldSelect.value));

        row.append(fieldWrap, customWrap, grid, removeBtn);
        conditionsList.appendChild(row);
        refreshRowVisibility();
        return row;
    }

    if (primaryFieldSelect) {
        primaryFieldSelect.addEventListener('change', () => {
            const firstRow = conditionsList.querySelector('[data-dist-cond-row]');
            if (firstRow) {
                const hiddenField = firstRow.querySelector('[data-cond-field]');
                hiddenField.value = primaryFieldSelect.value;
                hiddenField.dispatchEvent(new Event('change'));
            }
            populateDatalist(primaryFieldSelect.value);
        });
    }

    addCondBtn?.addEventListener('click', () => {
        createConditionRow({ field_key: 'form_name', operator: 'contains', value: '' });
        syncConditionIndices();
    });

    function syncFallbackState() {
        const isFb = Boolean(fallbackCheckbox?.checked);
        conditionsList.hidden = isFb;
        matchBar.hidden = isFb || conditionsList.querySelectorAll('[data-dist-cond-row]').length < 2;
        addCondBtn.hidden = isFb;
        if (primaryFieldSelect) primaryFieldSelect.disabled = isFb;
        conditionsList.querySelectorAll('input, select').forEach((el) => {
            if (isFb) el.required = false;
        });
    }
    fallbackCheckbox?.addEventListener('change', syncFallbackState);

    function getTickedItems() {
        return userItems.filter((item) => item.querySelector('[data-dist-user-checkbox]')?.checked);
    }

    function renderCapsList() {
        if (!capsList) return;
        const ticked = getTickedItems();
        if (ticked.length === 0) {
            capsList.replaceChildren();
            const p = document.createElement('p');
            p.className = 'dist-help';
            p.textContent = 'Tick reps above to set optional daily/monthly caps or temporarily pause a rep.';
            capsList.appendChild(p);
            return;
        }
        capsList.replaceChildren();
        ticked.forEach((item) => {
            const id = item.getAttribute('data-member-id');
            const name = item.querySelector('.dist-user-label strong')?.textContent || 'Member';
            const extra = memberExtras[id] || { is_active: true, daily_cap: '', monthly_cap: '' };
            memberExtras[id] = extra;

            const row = document.createElement('div');
            row.className = 'dist-cap-row';

            const nameSpan = document.createElement('span');
            nameSpan.className = 'dist-cap-name';
            nameSpan.textContent = name;

            const dailyIn = document.createElement('input');
            dailyIn.type = 'number';
            dailyIn.min = '1';
            dailyIn.placeholder = 'Daily cap';
            dailyIn.value = extra.daily_cap ?? '';
            dailyIn.addEventListener('input', () => {
                memberExtras[id].daily_cap = dailyIn.value;
            });

            const monthlyIn = document.createElement('input');
            monthlyIn.type = 'number';
            monthlyIn.min = '1';
            monthlyIn.placeholder = 'Monthly cap';
            monthlyIn.value = extra.monthly_cap ?? '';
            monthlyIn.addEventListener('input', () => {
                memberExtras[id].monthly_cap = monthlyIn.value;
            });

            const pauseLbl = document.createElement('label');
            pauseLbl.className = 'dist-cap-pause';
            const pauseCb = document.createElement('input');
            pauseCb.type = 'checkbox';
            pauseCb.checked = extra.is_active === false;
            pauseCb.addEventListener('change', () => {
                memberExtras[id].is_active = !pauseCb.checked;
                syncShareUi();
            });
            const pauseTxt = document.createElement('span');
            pauseTxt.textContent = 'Paused';
            pauseLbl.append(pauseCb, pauseTxt);

            row.append(nameSpan, dailyIn, monthlyIn, pauseLbl);
            capsList.appendChild(row);
        });
    }

    function syncShareUi() {
        const method = shareMethodSelect?.value || 'least_busy';
        const ticked = getTickedItems();
        const visibleCount = userItems.filter((i) => !i.hidden).length;

        if (userCounter) {
            userCounter.textContent = `${visibleCount} ${visibleCount === 1 ? 'user' : 'users'} · ${ticked.length} ticked`;
        }
        if (fifoWrap) {
            fifoWrap.hidden = method !== 'fifo';
        }

        const isPct = method === 'percentage';
        let sumPct = 0;
        let activeTicked = 0;

        userItems.forEach((item) => {
            const cb = item.querySelector('[data-dist-user-checkbox]');
            const pctBox = item.querySelector('[data-dist-user-pct]');
            const weightIn = item.querySelector('[data-dist-user-weight]');
            const id = item.getAttribute('data-member-id');
            const isPaused = memberExtras[id]?.is_active === false;
            const checked = Boolean(cb?.checked);
            item.classList.toggle('is-checked', checked);
            if (pctBox) {
                pctBox.hidden = !(isPct && checked);
            }
            if (checked && !isPaused) {
                activeTicked++;
                sumPct += parseInt(weightIn?.value || '0', 10) || 0;
            }
        });

        if (pctControls && pctMeter) {
            const showPctBar = isPct && activeTicked >= 2;
            pctControls.hidden = !showPctBar;
            if (showPctBar) {
                pctMeter.textContent = `Total: ${sumPct}%`;
                pctMeter.classList.toggle('is-valid', sumPct === 100);
                pctMeter.classList.toggle('is-invalid', sumPct !== 100);
            }
        }

        if (methodHint) {
            if (ticked.length === 0) {
                methodHint.textContent = 'Tick at least one rep below to activate this rule.';
            } else if (ticked.length === 1) {
                methodHint.textContent = 'Only one rep ticked — every matching lead goes to them.';
            } else if (method === 'percentage') {
                methodHint.textContent = 'Active ticked reps must add up to 100%. Uses exact deficit balancing (never random).';
            } else if (method === 'fifo') {
                methodHint.textContent = 'Assigns to the next free rep. When all reps are busy, leads wait in the FIFS queue until someone completes a lead.';
            } else if (method === 'round_robin') {
                methodHint.textContent = 'Strict turn-by-turn rotation across active ticked reps.';
            } else {
                methodHint.textContent = 'Picks whichever ticked rep has received the fewest auto-routed leads today.';
            }
        }
    }

    function splitEqually() {
        const activeTicked = getTickedItems().filter((item) => {
            const id = item.getAttribute('data-member-id');
            return memberExtras[id]?.is_active !== false;
        });
        if (activeTicked.length === 0) return;
        const base = Math.floor(100 / activeTicked.length);
        let remainder = 100 - base * activeTicked.length;
        activeTicked.forEach((item) => {
            const weightIn = item.querySelector('[data-dist-user-weight]');
            const share = base + (remainder > 0 ? 1 : 0);
            if (remainder > 0) remainder--;
            if (weightIn) weightIn.value = String(share);
        });
        syncShareUi();
    }

    shareMethodSelect?.addEventListener('change', () => {
        if (shareMethodSelect.value === 'percentage') {
            const ticked = getTickedItems();
            const sum = ticked.reduce((acc, item) => acc + (parseInt(item.querySelector('[data-dist-user-weight]')?.value || '0', 10) || 0), 0);
            if (ticked.length > 0 && sum === 0) {
                splitEqually();
                return;
            }
        }
        syncShareUi();
    });
    splitEqualBtn?.addEventListener('click', splitEqually);

    userItems.forEach((item) => {
        const cb = item.querySelector('[data-dist-user-checkbox]');
        const weightIn = item.querySelector('[data-dist-user-weight]');
        cb?.addEventListener('change', () => {
            renderCapsList();
            if (shareMethodSelect?.value === 'percentage') {
                const ticked = getTickedItems();
                if (ticked.length === 1 && cb.checked && weightIn) {
                    weightIn.value = '100';
                }
            }
            syncShareUi();
        });
        weightIn?.addEventListener('input', syncShareUi);
    });

    userSearchInput?.addEventListener('input', () => {
        const q = userSearchInput.value.trim().toLowerCase();
        userItems.forEach((item) => {
            const hay = item.getAttribute('data-search') || '';
            item.hidden = q !== '' && !hay.includes(q);
        });
        syncShareUi();
    });

    function showFormError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg;
        errorBox.hidden = !msg;
    }

    function openModalWithRule(ruleData = null) {
        showFormError('');
        memberExtras = {};
        if (userSearchInput) {
            userSearchInput.value = '';
            userItems.forEach((i) => {
                i.hidden = false;
            });
        }

        if (ruleData) {
            modalTitle.textContent = 'Edit auto-assign rule';
            form.action = ruleData.update_url;
            methodInput.value = 'PATCH';
            nameInput.value = ruleData.name || '';
            fallbackCheckbox.checked = Boolean(ruleData.is_fallback);
            matchModeSelect.value = ruleData.match_mode || 'all';
            shareMethodSelect.value = ruleData.method || 'least_busy';
            fifoMaxInput.value = String(ruleData.fifo_max_active || 1);
            emailNotifyCheck.checked = Boolean(ruleData.send_email_notification);

            conditionsList.replaceChildren();
            const conds = Array.isArray(ruleData.conditions) && ruleData.conditions.length > 0
                ? ruleData.conditions
                : [{ field_key: 'source', operator: 'equals', value: '' }];
            conds.forEach((c) => createConditionRow(c));

            const targetMap = {};
            (ruleData.targets || []).forEach((t) => {
                targetMap[t.member] = t;
            });
            userItems.forEach((item) => {
                const id = item.getAttribute('data-member-id');
                const cb = item.querySelector('[data-dist-user-checkbox]');
                const wIn = item.querySelector('[data-dist-user-weight]');
                const t = targetMap[id];
                if (cb) cb.checked = Boolean(t);
                if (wIn) wIn.value = t ? String(t.weight ?? 0) : '0';
                if (t) {
                    memberExtras[id] = {
                        is_active: t.is_active !== false,
                        daily_cap: t.daily_cap ?? '',
                        monthly_cap: t.monthly_cap ?? '',
                    };
                }
            });
        } else {
            modalTitle.textContent = 'New auto-assign rule';
            form.action = storeUrl;
            methodInput.value = 'POST';
            nameInput.value = '';
            fallbackCheckbox.checked = false;
            matchModeSelect.value = 'all';
            shareMethodSelect.value = 'least_busy';
            fifoMaxInput.value = '1';
            emailNotifyCheck.checked = false;

            conditionsList.replaceChildren();
            createConditionRow({ field_key: 'source', operator: 'equals', value: '' });

            userItems.forEach((item) => {
                const cb = item.querySelector('[data-dist-user-checkbox]');
                const wIn = item.querySelector('[data-dist-user-weight]');
                if (cb) cb.checked = false;
                if (wIn) wIn.value = '0';
            });
        }

        syncConditionIndices();
        syncFallbackState();
        renderCapsList();
        syncShareUi();
        if (typeof modal.showModal === 'function') {
            modal.showModal();
        } else {
            modal.setAttribute('open', '');
        }
    }

    document.querySelectorAll('[data-dist-new-rule]').forEach((btn) => {
        btn.addEventListener('click', () => openModalWithRule(null));
    });

    root.querySelectorAll('[data-dist-edit-rule]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const id = btn.getAttribute('data-dist-edit-rule');
            if (id && rulesMap[id]) {
                openModalWithRule(rulesMap[id]);
            }
        });
    });

    // Serialize ticked reps cleanly into targets[i][...] before submit
    form.addEventListener('submit', (event) => {
        showFormError('');
        const ticked = getTickedItems();
        if (ticked.length === 0) {
            event.preventDefault();
            showFormError('Tick at least one active team member to receive leads.');
            return;
        }
        if (shareMethodSelect.value === 'percentage') {
            const activeTicked = ticked.filter((item) => memberExtras[item.getAttribute('data-member-id')]?.is_active !== false);
            if (activeTicked.length >= 2) {
                const sum = activeTicked.reduce((acc, item) => acc + (parseInt(item.querySelector('[data-dist-user-weight]')?.value || '0', 10) || 0), 0);
                if (sum !== 100) {
                    event.preventDefault();
                    showFormError(`Percentage shares for active reps must add up to 100% (currently ${sum}%). Click "Split equally" or adjust values.`);
                    return;
                }
            }
        }

        hiddenTargetsBox.replaceChildren();
        ticked.forEach((item, idx) => {
            const id = item.getAttribute('data-member-id');
            const weight = parseInt(item.querySelector('[data-dist-user-weight]')?.value || '0', 10) || 0;
            const extra = memberExtras[id] || { is_active: true, daily_cap: '', monthly_cap: '' };

            const fields = {
                member: id,
                weight: String(weight),
                is_active: extra.is_active === false ? '0' : '1',
                daily_cap: extra.daily_cap ?? '',
                monthly_cap: extra.monthly_cap ?? '',
            };
            Object.entries(fields).forEach(([k, v]) => {
                if ((k === 'daily_cap' || k === 'monthly_cap') && String(v).trim() === '') return;
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = `targets[${idx}][${k}]`;
                inp.value = String(v);
                hiddenTargetsBox.appendChild(inp);
            });
        });
    });

    // Dry-run simulator
    const simForm = document.querySelector('[data-dist-sim-form]');
    const simResult = document.querySelector('[data-dist-sim-result]');
    simForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!simulateUrl || !simResult) return;
        simResult.hidden = false;
        simResult.className = 'dist-sim-result';
        simResult.textContent = 'Evaluating rules…';
        try {
            const body = new FormData(simForm);
            const res = await fetch(simulateUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body,
                credentials: 'same-origin',
            });
            const data = await res.json();
            simResult.className = `dist-sim-result ${data.matched ? 'is-matched' : 'is-unmatched'}`;
            simResult.textContent = data.message || 'Done.';
        } catch {
            simResult.className = 'dist-sim-result is-unmatched';
            simResult.textContent = 'Could not evaluate rules. Please refresh and try again.';
        }
    });
}
