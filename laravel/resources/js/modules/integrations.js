let globalBound = false;
let pollingMeta = false;

async function pollMeta() {
    const marker = document.querySelector('[data-meta-live]');
    if (!marker || pollingMeta || document.hidden) return;
    pollingMeta = true;
    try {
        const url = marker.dataset.metaLive;
        const response = await fetch(url, {
            cache: 'no-store',
            headers: { Accept: 'application/json', 'X-Meta-Ping': '1', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!response.ok || response.redirected) return;
        const { latest, pages } = await response.json();
        if (!marker.isConnected) return;
        document.querySelectorAll('[data-meta-fetch]').forEach((form) => {
            const batch = pages?.[form.dataset.metaFetch];
            if (!batch || form.dataset.submitting) return;
            const button = form.querySelector('button');
            if (!button.disabled || form.dataset.fetching) {
                button.disabled = !batch.done;
                if (batch.done) delete form.dataset.fetching;
                else form.dataset.fetching = '1';
            }
            form.closest('.intg-fb-page-block').querySelector('[data-meta-progress]').textContent = !batch.done
                ? batch.stalled
                    ? 'Not started yet (0 / ' + batch.total + '). Keep this page open for a minute.'
                    : 'Fetching… ' + batch.processed + ' / ' + batch.total
                : batch.failed ? 'Some requests failed. Check Meta access and retry.' : 'Fetch complete · duplicates skipped';
        });
        const scope = marker.nextElementSibling;
        if (latest === marker.dataset.latest || !scope?.matches('[data-intg-delivery-scope]')) return;
        const body = scope.querySelector('.card-body');
        if (!body || body.querySelector('details[open]')) return;
        const fresh = await fetch(url, { cache: 'no-store' });
        if (!fresh.ok || fresh.redirected || !marker.isConnected) return;
        const doc = new DOMParser().parseFromString(await fresh.text(), 'text/html');
        const next = doc.querySelector('[data-meta-live] + [data-intg-delivery-scope] .card-body');
        if (!next || body.querySelector('details[open]') || body.contains(document.activeElement)) return;
        body.replaceWith(next);
        scope.querySelector('[data-intg-delivery-filter]')?.dispatchEvent(new Event('change'));
        marker.dataset.latest = latest;
        document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
    } catch {
        // Keep the current table on transient failures and retry on the next tick.
    } finally {
        pollingMeta = false;
    }
}

async function fetchMetaHistory(event) {
    const form = event.target.closest('form[data-meta-fetch]');
    if (!form || !document.querySelector('[data-meta-live]')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    const button = form.querySelector('button');
    if (button.disabled) return;
    button.disabled = true;
    form.dataset.submitting = '1';
    const progress = form.closest('.intg-fb-page-block').querySelector('[data-meta-progress]');
    progress.textContent = 'Starting fetch…';
    try {
        const response = await fetch(form.action, {
            method: 'POST', body: new FormData(form),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await response.json();
        if (response.status !== 202) {
            button.disabled = false;
            progress.textContent = data.errors?.meta?.[0] || 'Could not start fetch. Check your connection and retry.';
            return;
        }
        form.dataset.fetching = '1';
        progress.textContent = 'Queued · existing leads will be skipped';
        document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
    } catch {
        button.disabled = false;
        progress.textContent = 'Could not confirm the fetch. Please retry.';
    } finally {
        delete form.dataset.submitting;
    }
    void pollMeta();
}

function activateTab(tabBtn) {
    const tabList = tabBtn.closest('[role="tablist"]');
    const id = tabBtn.dataset.intgTabTarget;
    let host = tabList?.parentElement || document;
    if (id && !host.querySelector(`[data-intg-tab-pane="${CSS.escape(id)}"]`)) {
        host = tabBtn.closest('[data-intg-lab-root], dialog, .drawer, .card') || document;
    }
    const btns = [...(tabList || host).querySelectorAll('[data-intg-tab-target]')];
    const ids = new Set(btns.map((b) => b.dataset.intgTabTarget));
    btns.forEach((b) => {
        b.classList.toggle('is-active', b === tabBtn);
        b.setAttribute('aria-selected', String(b === tabBtn));
    });
    host.querySelectorAll('[data-intg-tab-pane]').forEach((p) => {
        if (ids.has(p.dataset.intgTabPane)) {
            p.hidden = p.dataset.intgTabPane !== id;
        }
    });
}

function selectLabConnector(key, updateHash = false) {
    if (!key) return;
    const root = document.querySelector('[data-intg-lab-root]');
    if (!root) return;
    const targetPane = root.querySelector(`[data-lab-connector-pane="${CSS.escape(key)}"]`);
    if (!targetPane) return;

    root.querySelectorAll('[data-lab-connector-pane]').forEach((pane) => {
        pane.hidden = pane !== targetPane;
    });

    let activeTitle = '';
    root.querySelectorAll('[data-lab-select]').forEach((btn) => {
        const active = btn.dataset.labSelect === key;
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-selected', String(active));
        if (active) {
            activeTitle = btn.dataset.labTitle || '';
        }
    });

    const pillName = document.querySelector('[data-lab-active-name]');
    if (pillName && activeTitle) {
        pillName.textContent = activeTitle;
    }

    if (updateHash) {
        const u = new URL(location.href);
        u.searchParams.set('connector', key);
        u.hash = `laravel-${key}`;
        history.replaceState(null, '', u);
    }
}

function syncLabHash(rawHash = location.hash, scrollTop = false) {
    const root = document.querySelector('[data-intg-lab-root]');
    if (!root) return;
    let key = '';
    if (rawHash && rawHash.startsWith('#laravel-')) {
        key = rawHash.slice(9);
    }
    if (!key) {
        const params = new URLSearchParams(location.search);
        key = params.get('connector') || root.dataset.labInitial || '';
    }
    if (key) {
        selectLabConnector(key, false);
        if (scrollTop) {
            window.scrollTo({ top: 0, behavior: 'auto' });
        }
    }
}

export function initializeIntegrations() {
    void pollMeta();
    const grid = document.querySelector('[data-intg-grid]');
    if (grid && grid.dataset.bound !== '1') {
        grid.dataset.bound = '1';
        let cat = 'all';
        let conn = false;
        let q = '';
        const cards = [...grid.querySelectorAll('[data-intg-card]')];
        const wCard = document.querySelector('[data-intg-widgets-card]');
        const empty = document.querySelector('[data-intg-empty]');
        const sInp = document.querySelector('[data-intg-search]');
        const cBtn = document.querySelector('[data-intg-connected-only]');

        const sync = () => {
            let n = 0;
            cards.forEach((c) => {
                const ok = (cat === 'all' || c.dataset.category === cat)
                    && (!conn || c.dataset.connected === '1')
                    && (!q || (c.dataset.search || '').includes(q));
                c.hidden = !ok;
                if (ok) n++;
            });
            if (wCard) {
                wCard.hidden = cat !== 'all' && cat !== 'widgets';
                if (!wCard.hidden && cat === 'widgets') n++;
            }
            if (empty) empty.hidden = n > 0;
        };

        document.querySelectorAll('[data-intg-cat]').forEach((b) => b.addEventListener('click', () => {
            cat = b.dataset.intgCat || 'all';
            document.querySelectorAll('[data-intg-cat]').forEach((x) => x.classList.toggle('is-active', x === b));
            sync();
        }));
        sInp?.addEventListener('input', () => {
            q = sInp.value.trim().toLowerCase();
            sync();
        });
        cBtn?.addEventListener('click', () => {
            conn = !conn;
            cBtn.setAttribute('aria-pressed', String(conn));
            cBtn.classList.toggle('is-active', conn);
            sync();
        });
    }

    const dBtn = document.querySelector('[data-intg-delivery-toggle]');
    if (dBtn && dBtn.dataset.bound !== '1') {
        dBtn.dataset.bound = '1';
        const ch = document.querySelector('[data-intg-channels-panel]');
        const dl = document.querySelector('[data-intg-deliveries-panel]');
        if (ch && dl) {
            dBtn.addEventListener('click', () => {
                const show = dl.hidden;
                dl.hidden = !show;
                ch.hidden = show;
                dBtn.setAttribute('aria-pressed', String(show));
                dBtn.classList.toggle('button-primary', show);
                const u = new URL(location.href);
                if (show) u.searchParams.set('tab', 'deliveries');
                else u.searchParams.delete('tab');
                history.replaceState(null, '', u);
            });
        }
    }

    syncLabHash(location.hash, Boolean(location.hash && location.hash.startsWith('#laravel-')));

    document.querySelectorAll('[data-intg-delivery-filter]').forEach((selectEl) => {
        if (selectEl.dataset.bound === '1') return;
        selectEl.dataset.bound = '1';
        const scope = selectEl.closest('[data-intg-delivery-scope]') || selectEl.closest('.card') || document;
        const applyFilter = () => {
            const wanted = selectEl.value || 'all';
            scope.querySelectorAll('[data-intg-delivery-row]').forEach((row) => {
                const st = row.dataset.deliveryStatus || '';
                const matchSent = wanted === 'sent' && (st === 'sent' || st === 'validated');
                const matchFailed = wanted === 'failed' && (st === 'failed' || st === 'rejected');
                const ok = wanted === 'all' || st === wanted || matchSent || matchFailed;
                row.hidden = !ok;
            });
        };
        selectEl.addEventListener('change', applyFilter);
    });

    document.querySelectorAll('[data-intg-scope-group]').forEach((group) => {
        if (group.dataset.bound === '1') return;
        group.dataset.bound = '1';
        const chips = group.querySelector('[data-intg-selected-sources]');
        const radios = [...group.querySelectorAll('input[type="radio"][name="lead_scope"]')];
        const syncScope = () => {
            const checked = radios.find((r) => r.checked);
            if (chips) {
                chips.hidden = checked?.value !== 'selected_sources';
            }
        };
        radios.forEach((r) => r.addEventListener('change', syncScope));
        syncScope();
    });

    if (!globalBound) {
        globalBound = true;
        document.addEventListener('submit', fetchMetaHistory, true);
        window.setInterval(pollMeta, 12000);
        document.addEventListener('visibilitychange', pollMeta);
        window.addEventListener('hashchange', () => syncLabHash(location.hash, true));
        document.addEventListener('change', (e) => {
            const autoEl = e.target?.closest?.('[data-intg-autosubmit]');
            if (autoEl && autoEl.form) {
                autoEl.form.requestSubmit ? autoEl.form.requestSubmit() : autoEl.form.submit();
            }
        });
        document.addEventListener('click', (e) => {
            const labPill = e.target?.closest?.('[data-lab-select]');
            if (labPill) {
                selectLabConnector(labPill.dataset.labSelect || '', true);
                return;
            }

            const formsToggle = e.target?.closest?.('[data-intg-forms-toggle]');
            if (formsToggle) {
                const pageId = formsToggle.dataset.intgFormsToggle || '';
                const drawer = pageId ? document.querySelector(`[data-intg-page-forms="${CSS.escape(pageId)}"]`) : null;
                if (drawer) {
                    const opening = drawer.hidden;
                    drawer.hidden = !opening;
                    formsToggle.setAttribute('aria-expanded', String(opening));
                    formsToggle.classList.toggle('is-active', opening);
                }
                return;
            }

            const eyeBtn = e.target?.closest?.('[data-intg-secret-toggle]');
            if (eyeBtn) {
                const wrap = eyeBtn.closest('.intg-secret-input-wrap');
                const inp = wrap?.querySelector('input');
                if (inp) {
                    const reveal = inp.type === 'password';
                    inp.type = reveal ? 'text' : 'password';
                    eyeBtn.textContent = reveal ? 'Hide' : 'Show';
                    eyeBtn.setAttribute('aria-pressed', String(reveal));
                }
                return;
            }

            const confirmBtn = e.target?.closest?.('[data-intg-confirm]');
            if (confirmBtn) {
                const msg = confirmBtn.dataset.intgConfirm || 'Are you sure?';
                if (!window.confirm(msg)) {
                    e.preventDefault();
                    return;
                }
            }

            const hashLink = e.target?.closest?.('a[href^="#laravel-"]');
            if (hashLink) {
                syncLabHash(hashLink.getAttribute('href') || '');
            }

            const tabBtn = e.target?.closest?.('[data-intg-tab-target]');
            if (tabBtn) {
                activateTab(tabBtn);
                return;
            }

            const runBtn = e.target?.closest?.('[data-lab-run]');
            if (runBtn) {
                const labId = runBtn.dataset.labRun;
                const card = runBtn.closest('[data-lab-card]');
                const out = card?.querySelector('[data-lab-outcome]');
                const st = card?.querySelector('[data-lab-status]');
                const side = document.querySelector(`[data-lab-badge="${labId}"]`);
                if (out) out.hidden = false;
                if (st) {
                    st.textContent = 'Lab verified';
                    st.className = 'intg-pill-badge is-processed';
                }
                if (side && !side.textContent.includes('Verified')) {
                    side.textContent += ' · Verified';
                }
            }
        });
    }
}
