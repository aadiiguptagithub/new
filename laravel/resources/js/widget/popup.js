// The popup form on the studio's own website, inside a shadow root so that the website's styles and ours do not meet.
// PublicWidgetController::popupScript sends it as one script with the form's settings (cfg), wizard.js and form.js.
import { drawFields, drawShell, drawThanks } from './form.js';
import { clearableChoices, startWizard } from './wizard.js';

export function startPopup(cfg) {
    const csSrc = document.currentScript && document.currentScript.src ? document.currentScript.src : '';
    if (csSrc) {
        try {
            const su = new URL(csSrc, window.location.href);
            cfg.submitUrl = su.origin + new URL(cfg.submitUrl, su.origin).pathname;
            cfg.hostedUrl = su.origin + new URL(cfg.hostedUrl, su.origin).pathname;
        } catch { /* the addresses the server gave stay */ }
    }
    window.AtelierPopups = window.AtelierPopups || {};
    if (window.AtelierPopups[cfg.id]) return;

    const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
        const r = Math.random() * 16 | 0;
        return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
    }));
    const renderedAt = Math.floor(Date.now() / 1000);
    const ATTR_KEYS = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_term', 'utm_content',
        'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'ttclid', 'li_fat_id',
        'gad_source', 'gad_campaignid',
        'campaign_id', 'campaignid', 'campaign_name',
        'ad_group_id', 'adgroupid', 'adgroupname',
        'ad_set_id', 'adset_id', 'adsetid', 'ad_set_name', 'adset_name',
        'ad_id', 'ad_name', 'creative',
        'keyword', 'term', 'matchtype', 'network', 'device', 'devicemodel',
        'target', 'placement', 'site_source_name', 'extension', 'fbclid'
    ];
    const IGNORE_QUERY = /^(?:_token|csrf|nonce|password|passwd|secret|token|code|state|page|per_page|tab|view|sort|submitted|preview|s|p|replytocom|ver)$/i;
    function readCookie(name) {
        const m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : '';
    }
    function capturePageAttribution() {
        const storeKey = 'abq_widget_attr';
        let saved = {};
        try { saved = JSON.parse(localStorage.getItem(storeKey) || '{}') || {}; } catch { /* a browser without storage */ }
        if (saved._exp && Date.now() > saved._exp) saved = {};
        const params = new URLSearchParams(window.location.search || '');
        const allowedSet = {};
        ATTR_KEYS.forEach(function (k) {
            allowedSet[k.toLowerCase()] = true;
            const v = (params.get(k) || '').trim();
            if (v && !/^\{\{?[^}]+\}?\}$/.test(v)) {
                const maxLen = /clid|braid|fbc|fbp/i.test(k) ? 500 : 200;
                saved[k] = v.slice(0, maxLen);
            }
        });
        let customParams = {};
        if (saved.custom_params) {
            try { customParams = JSON.parse(saved.custom_params) || {}; } catch { /* starts empty */ }
        }
        let customCount = Object.keys(customParams).length;
        params.forEach(function (val, key) {
            const ck = (key || '').trim();
            const cv = (val || '').trim();
            if (!ck || !cv || /^\{\{?[^}]+\}?\}$/.test(cv)) return;
            if (allowedSet[ck.toLowerCase()] || IGNORE_QUERY.test(ck) || /password|secret|token|nonce|csrf/i.test(ck)) return;
            if (customCount < 25 || Object.prototype.hasOwnProperty.call(customParams, ck)) {
                if (!Object.prototype.hasOwnProperty.call(customParams, ck)) customCount++;
                customParams[ck.slice(0, 64)] = cv.slice(0, 200);
            }
        });
        if (Object.keys(customParams).length > 0) {
            saved.custom_params = JSON.stringify(customParams).slice(0, 2400);
        }
        if (!saved.landing_page) saved.landing_page = window.location.href.slice(0, 1200);
        if (!saved.referrer && document.referrer) saved.referrer = document.referrer.slice(0, 1200);
        const fbc = readCookie('_fbc');
        const fbp = readCookie('_fbp');
        if (fbc) saved.fbc = fbc.slice(0, 550);
        else if (saved.fbclid && !saved.fbc) saved.fbc = ('fb.1.' + Date.now() + '.' + saved.fbclid).slice(0, 550);
        if (fbp) saved.fbp = fbp.slice(0, 240);
        saved._exp = Date.now() + 7776000000;
        try { localStorage.setItem(storeKey, JSON.stringify(saved)); } catch { /* a browser without storage */ }
        return saved;
    }
    const pageAttr = capturePageAttribution();
    // "_exp" is the expiry date of the browser's own store. Sent along, it made the server refuse every enquiry.
    const sentAttr = Object.assign({}, pageAttr);
    delete sentAttr._exp;

    let dialog = null;

    function mount() {
        if (dialog) return;
        const host = document.createElement('div');
        host.setAttribute('data-atelier-widget-host', cfg.id);
        const shadow = host.attachShadow({ mode: 'open' });
        const style = document.createElement('style');
        style.textContent = ':host { all: initial; }' + cfg.css;

        dialog = document.createElement('dialog');
        dialog.className = 'pw-dialog';
        dialog.setAttribute('aria-labelledby', 'pw-title');
        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'pw-close';
        closeBtn.setAttribute('aria-label', 'Close popup');
        closeBtn.textContent = '×';
        closeBtn.addEventListener('click', close);
        const scroller = document.createElement('div');
        scroller.className = 'pw-scroll';
        const frame = document.createElement('div');
        frame.className = 'pw-frame';
        const { shell, body } = drawShell(cfg);
        Object.entries(cfg.vars).forEach(([name, value]) => shell.style.setProperty(name, value));

        const alertEl = document.createElement('div');
        alertEl.className = 'pw-error-note';
        alertEl.setAttribute('role', 'alert');
        alertEl.hidden = true;
        const form = document.createElement('form');
        const hpInput = document.createElement('input');
        Object.assign(hpInput, { type: 'text', name: 'website_url', tabIndex: -1, autocomplete: 'off', hidden: true });
        hpInput.setAttribute('aria-hidden', 'true');
        form.append(hpInput);
        const submitBtn = drawFields(form, cfg);
        const showStep = cfg.steps.length > 0 ? startWizard(form, scroller) : null;
        clearableChoices(form);

        // The enquiry cannot go from this page: the hosted form opens in a new tab, and a link stays in the popup
        // for a browser that blocks the tab. What was typed stays in the popup.
        function offerHosted() {
            let link = cfg.hostedUrl;
            try {
                const hosted = new URL(cfg.hostedUrl);
                hosted.searchParams.set('page_url', window.location.href.slice(0, 1200));
                link = hosted.toString();
            } catch { /* the plain address works too */ }
            window.open(link, '_blank', 'noopener');
            const a = document.createElement('a');
            a.href = link;
            a.target = '_blank';
            a.rel = 'noopener';
            a.textContent = 'Open the enquiry form';
            alertEl.textContent = 'Your enquiry could not be sent from this page. ';
            alertEl.append(a);
            alertEl.hidden = false;
            alertEl.scrollIntoView({ block: 'nearest' });
        }
        form.addEventListener('submit', async function (ev) {
            ev.preventDefault();
            alertEl.hidden = true;
            submitBtn.disabled = true;
            const fd = new FormData(form);
            const answers = {};
            cfg.fields.forEach(function (f) {
                const v = fd.get('answers[' + f.key + ']');
                if (v !== null && String(v).trim() !== '') answers[f.key] = String(v).trim();
            });
            try {
                const res = await fetch(cfg.submitUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({
                        name: String(fd.get('name') || '').trim(),
                        phone: String(fd.get('phone') || '').trim(),
                        email: String(fd.get('email') || '').trim() || null,
                        consent: fd.get('consent') ? '1' : '',
                        request_key: uuid(),
                        _rendered_at: renderedAt,
                        page_url: window.location.href.slice(0, 1200),
                        page_title: (document.title || '').slice(0, 160),
                        landing_page: pageAttr.landing_page || window.location.href.slice(0, 1200),
                        referrer: pageAttr.referrer || (document.referrer || '').slice(0, 1200),
                        attribution: sentAttr,
                        answers: answers,
                    }),
                });
                if (res.status === 403) {
                    offerHosted();
                    return;
                }
                const data = await res.json();
                if (!res.ok) {
                    const [key, messages] = Object.entries(data.errors || {})[0] || ['', []];
                    // "answers.field_2" is the field answers[field_2]: its step opens again.
                    if (showStep) showStep(key.replace(/^answers\.(.+)$/, 'answers[$1]'));
                    throw new Error(messages[0] || data.message || 'Please check your details.');
                }
                const thanks = drawThanks(cfg.success);
                body.replaceChildren(thanks);
                thanks.focus();
            } catch (err) {
                // A website that is not on the form's list never sees the 403: the browser refuses the request
                // itself and fetch fails. The visitor gets the hosted form, not "Failed to fetch".
                if (err instanceof TypeError) {
                    offerHosted();
                    return;
                }
                alertEl.textContent = err instanceof Error ? err.message : 'Could not submit enquiry.';
                alertEl.hidden = false;
                // The message sits above the first field; on a phone the visitor is at the button far below it.
                alertEl.scrollIntoView({ block: 'nearest' });
            } finally {
                submitBtn.disabled = false;
            }
        });

        body.append(alertEl, form);
        frame.append(shell);
        scroller.append(frame);
        dialog.append(closeBtn, scroller);
        // Only a click on the dimmed page around the card closes it, not letting go there after selecting text.
        dialog.addEventListener('mousedown', function (e) {
            if (e.target === dialog) close();
        });
        // Esc closes a dialog by itself.
        dialog.addEventListener('close', function () {
            document.documentElement.style.overflow = '';
        });
        shadow.append(style, dialog);

        if (cfg.triggerMode === 'floating') {
            const fab = document.createElement('button');
            fab.type = 'button';
            fab.className = 'pw-fab';
            fab.textContent = cfg.triggerLabel;
            fab.style.setProperty('--pw-accent', cfg.colors.accent);
            fab.style.setProperty('--pw-btn-ink', cfg.colors.btn_ink);
            fab.addEventListener('click', open);
            shadow.append(fab);
        }
        document.body.append(host);
        // The dialog is as wide as the design wants to be; its CSS is known once the popup is on the page.
        dialog.style.setProperty('--pw-popup-width', getComputedStyle(shell).getPropertyValue('--pw-width'));
    }

    function open() {
        mount();
        if (dialog.open) return;
        dialog.showModal();
        document.documentElement.style.overflow = 'hidden';
    }

    function close() {
        if (dialog) dialog.close();
    }

    document.addEventListener('click', function (e) {
        const t = e.target.closest('[data-atelier-popup], a[href="#atelier-popup"], a[href="#book-consultation"], .atelier-popup-trigger');
        if (!t) return;
        const targetKey = t.getAttribute('data-atelier-popup');
        if (targetKey && targetKey !== '' && targetKey !== cfg.id && targetKey !== cfg.friendly && targetKey !== cfg.slug) return;
        e.preventDefault();
        open();
    });

    function init() {
        if (cfg.triggerMode === 'floating') mount();
        if (cfg.triggerMode === 'timer' && !sessionStorage.getItem('atelier_popup_shown_' + cfg.id)) {
            setTimeout(function () {
                sessionStorage.setItem('atelier_popup_shown_' + cfg.id, '1');
                open();
            }, 4000);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    const api = { open: open, close: close };
    window.AtelierPopups[cfg.id] = api;
    window.AtelierPopup = window.AtelierPopup || api;
}
