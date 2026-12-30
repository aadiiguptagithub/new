export function initializePublicQuotation() {
    const root = document.querySelector('[data-public-quotation]');
    if (!root) return;
    let token = location.hash.slice(1);
    // Opened by the studio from its own quotation page: shown the same, but not counted as a client view.
    let studioPreview = new URLSearchParams(location.search).has('preview');
    // The link's key leaves the address bar at once. It stays with this tab only, so a refresh still opens
    // the quotation (phones often reload a tab when the client comes back to it).
    const storeKey = `quotation-link:${location.pathname}`;
    try {
        if (/^[a-f0-9]{64}$/.test(token)) {
            sessionStorage.setItem(storeKey, JSON.stringify({ token, preview: studioPreview }));
        } else {
            const kept = JSON.parse(sessionStorage.getItem(storeKey) ?? 'null');
            token = typeof kept?.token === 'string' ? kept.token : '';
            studioPreview = kept?.preview === true;
        }
    } catch {
        // Storage is off (private mode): the link works until the page is refreshed.
    }
    history.replaceState(null, '', location.pathname);
    const forgetLink = () => {
        try {
            sessionStorage.removeItem(storeKey);
        } catch {
            // Nothing was kept.
        }
    };
    const status = root.querySelector('[data-quotation-status]');
    const heading = root.querySelector('[data-quotation-heading]');
    const downloadBtn = root.querySelector('[data-quotation-download]');
    const printBtn = root.querySelector('[data-quotation-print-public]');
    const skeleton = root.querySelector('[data-quotation-skeleton]');
    const remarkBox = root.querySelector('[data-quotation-remark]');
    const remarkForm = root.querySelector('[data-quotation-remark-form]');
    const remarkError = root.querySelector('[data-quotation-remark-error]');
    const remarkDone = root.querySelector('[data-quotation-remark-done]');
    const remarkText = remarkForm?.querySelector('textarea[name="remark"]');
    const remarkCount = root.querySelector('[data-quotation-remark-count]');
    const remarkSend = root.querySelector('[data-quotation-remark-send]');

    // The client's own notes, newest first. Text only: nothing a client typed is ever read as HTML.
    function showRemarks(items) {
        const history = root.querySelector('[data-quotation-remark-history]');
        const list = root.querySelector('[data-quotation-remark-list]');
        if (!history || !list) return;
        list.replaceChildren(...items.map((item) => {
            const row = document.createElement('li');
            row.className = 'public-quote-remark-item';
            const body = document.createElement('p');
            body.className = 'public-quote-remark-body';
            body.textContent = item.body;
            const meta = document.createElement('small');
            meta.className = 'public-quote-remark-meta';
            meta.textContent = [item.name, item.at].filter(Boolean).join(' · ');
            row.append(body, meta);
            return row;
        }));
        history.hidden = items.length === 0;
    }

    function remarkFailed(message) {
        if (!remarkError) return;
        remarkError.textContent = message;
        remarkError.hidden = false;
        remarkText?.setAttribute('aria-invalid', 'true');
    }
    const headers = { Authorization: `Bearer ${token}` };
    if (studioPreview) headers['X-Quotation-Preview'] = '1';
    let pdfAvailable = true;
    // The client's saved file carries the quotation number, not a generic name.
    let pdfName = 'quotation.pdf';

    async function open() {
        try {
            if (!/^[a-f0-9]{64}$/.test(token)) throw new Error('Invalid link');
            const response = await fetch(root.dataset.documentUrl, { method: 'POST', headers, credentials: 'omit', cache: 'no-store' });
            if (!response.ok) {
                // A revoked or replaced link is forgotten; a busy server (429, 5xx) may work on the next refresh.
                if (response.status < 500 && response.status !== 429) forgetLink();
                throw new Error('Unavailable');
            }
            pdfAvailable = response.headers.get('X-Pdf-Available') !== '0';
            const quoteNum = response.headers.get('X-Quotation-Number');
            const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
            const docEl = parsed.querySelector('.quotation-document');
            if (!docEl) throw new Error('Unavailable');
            // A colour the studio mixed itself; the ready-made themes are in the stylesheet.
            if (docEl.dataset.paperCustom) docEl.style.setProperty('--theme-custom', docEl.dataset.paperCustom);
            if (skeleton) skeleton.hidden = true;
            root.querySelector('[data-quotation-content]').replaceChildren(docEl);
            if (remarkBox) {
                showRemarks([...parsed.querySelectorAll('[data-quotation-remark-source] li')]
                    .map((row) => ({ body: row.textContent ?? '', name: row.dataset.remarkName ?? '', at: row.dataset.remarkAt ?? '' })));
                if (remarkForm) remarkForm.hidden = studioPreview;
                const previewNote = root.querySelector('[data-quotation-remark-preview]');
                if (previewNote) previewNote.hidden = !studioPreview;
                remarkBox.hidden = false;
            }
            if (heading && quoteNum) heading.textContent = `Quotation ${quoteNum}`;
            if (quoteNum) document.title = `${quoteNum} · A4 Quotation Proposal`;
            if (quoteNum && /^[A-Za-z0-9._-]{1,60}$/.test(quoteNum)) pdfName = `${quoteNum}.pdf`;
            status.textContent = response.headers.get('X-Quotation-Expired') === '1'
                ? 'This quotation has passed its "valid until" date. Please ask the studio to confirm or revise it.'
                : 'Verified private quotation link · A4 print-ready';
            if (printBtn) printBtn.hidden = false;
            if (downloadBtn) {
                downloadBtn.textContent = pdfAvailable ? 'Download PDF' : 'Save A4 PDF';
                downloadBtn.hidden = false;
            }
        } catch {
            if (skeleton) skeleton.hidden = true;
            status.textContent = 'This quotation link is invalid, expired, revoked or superseded. Please ask the studio for the latest link.';
        }
    }

    printBtn?.addEventListener('click', () => window.print());

    remarkText?.addEventListener('input', () => {
        if (remarkCount) remarkCount.textContent = `${remarkText.value.length} / ${remarkText.maxLength}`;
        if (remarkError) remarkError.hidden = true;
        remarkText.removeAttribute('aria-invalid');
        if (remarkDone) remarkDone.hidden = true;
    });

    remarkForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const remark = remarkText?.value.trim() ?? '';
        if (remark === '') {
            remarkFailed('Write the change you want before sending.');
            remarkText?.focus();
            return;
        }
        if (remarkSend) remarkSend.disabled = true;
        try {
            const response = await fetch(root.dataset.remarkUrl, {
                method: 'POST',
                headers: { ...headers, 'Content-Type': 'application/json', Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                body: JSON.stringify({ remark, name: remarkForm.querySelector('input[name="name"]')?.value.trim() || null }),
            });
            const result = await response.json().catch(() => ({}));
            if (response.status === 422) {
                remarkFailed(result.errors?.remark?.[0] ?? result.errors?.name?.[0] ?? 'Please check your note and try again.');
                return;
            }
            if (response.status === 429) {
                remarkFailed('Too many notes in a short time. Please wait a minute and send again.');
                return;
            }
            if (!response.ok) {
                remarkFailed('Your note could not be sent. This link may have been replaced; please ask the studio for the latest one.');
                return;
            }
            showRemarks(result.remarks ?? []);
            remarkText.value = '';
            if (remarkCount) remarkCount.textContent = `0 / ${remarkText.maxLength}`;
            if (remarkDone) remarkDone.hidden = false;
        } catch {
            remarkFailed('Your note could not be sent. Check your internet connection and try again.');
        } finally {
            if (remarkSend) remarkSend.disabled = false;
        }
    });

    downloadBtn?.addEventListener('click', async () => {
        if (!pdfAvailable) {
            window.print();
            return;
        }
        downloadBtn.disabled = true;
        // The first download after a design change makes the PDF, which takes a few seconds.
        const waiting = setTimeout(() => { downloadBtn.textContent = 'Preparing PDF…'; }, 600);
        try {
            const response = await fetch(root.dataset.downloadUrl, { method: 'POST', headers, credentials: 'omit', cache: 'no-store' });
            if (!response.ok) throw new Error('Unavailable');
            const url = URL.createObjectURL(await response.blob());
            const link = window.document.createElement('a');
            link.href = url;
            link.download = pdfName;
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch {
            window.print();
        } finally {
            clearTimeout(waiting);
            downloadBtn.textContent = 'Download PDF';
            downloadBtn.disabled = false;
        }
    });

    void open();
}
