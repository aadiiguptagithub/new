export function initializePreview() {
    const search = document.querySelector('[data-page-search]');
    const liveContainer = document.querySelector('[data-live-search-results]');
    if (search && search.dataset.searchBound !== '1') {
        search.dataset.searchBound = '1';
        let searchTimer = null;
        let searchController = null;
        const workspaceSearch = search.closest('.workspace-search');
        const pages = document.querySelector('[data-page-search-results]');
        const resultTemplate = workspaceSearch?.querySelector('[data-workspace-search-result]');
        const status = workspaceSearch?.querySelector('[data-workspace-search-status]');
        const showStatus = message => {
            (status ?? liveContainer).textContent = message;
        };

        workspaceSearch?.addEventListener('click', event => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.defaultPrevented) return;
            if (event.target.closest('.page-search-results a[href]')) workspaceSearch.close();
        });
        search.addEventListener('input', () => {
            const term = search.value.trim();
            const lower = term.toLowerCase();
            pages?.querySelectorAll('a').forEach(link => {
                link.hidden = !link.textContent.toLowerCase().includes(lower);
            });
            const hasPageMatch = () => Boolean(pages?.querySelector('a:not([hidden])'));
            if (workspaceSearch && pages) {
                pages.toggleAttribute('data-filtering', Boolean(term));
                pages.closest('.workspace-search-group').hidden = !hasPageMatch();
            }
            if (!liveContainer || !search.dataset.liveSearchUrl) {
                return;
            }
            window.clearTimeout(searchTimer);
            searchController?.abort();
            if (term.length < 2) {
                liveContainer.replaceChildren();
                if (status) showStatus(term ? 'Type at least 2 characters to search records.' : '');
                return;
            }
            liveContainer.replaceChildren();
            showStatus('Searching…');
            searchTimer = window.setTimeout(() => {
                searchController = new AbortController();
                const url = new URL(search.dataset.liveSearchUrl, window.location.origin);
                url.searchParams.set('q', term);
                fetch(url.toString(), {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: searchController.signal,
                })
                    .then(res => {
                        if (!res.ok) throw new Error('Search unavailable');
                        return res.json();
                    })
                    .then(data => {
                        if (search.value.trim() !== term) return;
                        const frag = document.createDocumentFragment();
                        (data.groups || []).forEach(group => {
                            const list = document.createElement(resultTemplate ? 'section' : 'div');
                            if (resultTemplate) list.className = 'workspace-search-group';
                            const heading = document.createElement(resultTemplate ? 'h3' : 'p');
                            if (!resultTemplate) heading.className = 'muted';
                            heading.textContent = group.label;
                            const rows = document.createElement('div');
                            if (resultTemplate) rows.className = 'page-search-results';
                            (group.items || []).forEach(item => {
                                const link = resultTemplate
                                    ? resultTemplate.content.firstElementChild.cloneNode(true)
                                    : document.createElement('a');
                                link.href = item.url;
                                if (resultTemplate) {
                                    link.querySelector('[data-search-result-title]').textContent = item.title;
                                    link.querySelector('[data-search-result-meta]').textContent = item.meta;
                                } else {
                                    link.textContent = item.title + ' · ' + item.meta;
                                }
                                rows.append(link);
                            });
                            if (!rows.childElementCount) return;
                            if (resultTemplate) {
                                list.append(heading, rows);
                                frag.append(list);
                            } else {
                                frag.append(heading, ...rows.children);
                            }
                        });
                        if (!frag.querySelector('a') && !hasPageMatch()) {
                            showStatus('No results found. Try another search.');
                        } else {
                            if (status) showStatus('');
                            liveContainer.replaceChildren(frag);
                        }
                    })
                    .catch(err => {
                        if (err?.name !== 'AbortError' && search.value.trim() === term) showStatus('Search unavailable. Please try again.');
                    });
            }, 220);
        });
    }
    const page = document.querySelector('[data-preview-page]');
    if (!page || page.dataset.previewBound === '1') return;
    page.dataset.previewBound = '1';
    const feedback = text => { page.querySelector('[data-preview-feedback]').textContent = text; };
    page.addEventListener('click', event => {
        const tab = event.target.closest('[data-preview-tab]');
        if (tab) {
            tab.closest('[data-preview-tabs]').querySelectorAll('button').forEach(button => button.setAttribute('aria-pressed', String(button === tab)));
            page.querySelectorAll('[data-preview-pane]').forEach(pane => { pane.hidden = pane.dataset.previewPane !== tab.dataset.previewTab; });
            const canvas = page.querySelector('.studio-browser');
            if (canvas) canvas.classList.toggle('studio-mobile', tab.dataset.previewTab === 'Mobile');
            feedback(`${tab.dataset.previewTab} · UI preview, backend pending.`);
        }
        const add = event.target.closest('[data-add-question]');
        if (add) add.closest('[data-question-builder]').querySelector('[data-question-rows]').append(add.closest('[data-question-builder]').querySelector('template').content.cloneNode(true));
        const remove = event.target.closest('[data-remove-question]');
        if (remove) remove.closest('.question-row').remove();
        const up = event.target.closest('[data-question-up]');
        if (up) { const row = up.closest('.question-row'); if (row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling); }
        if (event.target.closest('[data-preview-filter-clear]')) page.querySelectorAll('[data-preview-filter-controls] fieldset').forEach(group => { group.querySelector('input').checked = true; });
        if (event.target.closest('[data-preview-filter-apply]')) {
            const choices = [...page.querySelectorAll('[data-preview-filter-controls] input:checked')].map(input => input.value).filter(value => value !== 'All');
            feedback(`Preview selection: ${choices.join(', ') || 'All'}. Backend pending; no database filtering performed.`);
            page.querySelector('#preview-filters').close();
        }
    });
    const filterDrawer = page.querySelector('#preview-filters');
    filterDrawer?.addEventListener('close', () => page.querySelectorAll('[data-preview-filter-controls] fieldset').forEach(group => { group.querySelector('input').checked = true; }));
    page.addEventListener('change', event => {
        if (event.target.matches('[data-question-type]')) event.target.closest('.question-row').querySelector('[data-question-options]').hidden = !event.target.value.includes('choice');
    });
    page.addEventListener('input', event => {
        if (event.target.matches('[data-preview-search]')) feedback('Search preview only · Backend pending.');
        if (!event.target.closest('[data-widget-controls]')) return;
        if (event.target.type === 'color') page.querySelector('[data-widget-preview]').style.setProperty('--widget-accent', event.target.value);
        if (event.target.id === 'studio-3') page.querySelector('[data-widget-title]').textContent = event.target.value || 'Tell us about your project';
        if (event.target.id === 'studio-4') page.querySelector('[data-widget-button]').textContent = event.target.value || 'Get in touch';
    });
}
