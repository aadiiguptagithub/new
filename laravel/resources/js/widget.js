// The hosted enquiry page (/widget/…, /enquiry/…): the only script a visitor loads there.
import { clearableChoices, startWizard } from './widget/wizard.js';

const PLACEHOLDER = /^\{\{?[^}]+\}?\}$/;

/** Where the visitor came from: the page the form sits in, the first page, the referrer and the ad click values. */
function fillAttribution(form) {
    const inIframe = window.self !== window.top;
    const referrer = document.referrer || '';
    const params = new URLSearchParams(window.location.search);
    const [page, title, landing, from] = ['page-url', 'page-title', 'landing-page', 'referrer'].map(name => form.querySelector(`[data-widget-${name}]`));

    page.value ||= (inIframe && referrer ? referrer : window.location.href).slice(0, 1200);
    title.value = document.title.slice(0, 160);
    landing.value ||= page.value;
    if (!inIframe) from.value ||= referrer.slice(0, 1200);
    form.querySelectorAll('[data-widget-attr]').forEach(input => {
        const key = input.dataset.widgetAttr;
        const value = (params.get(key) || '').trim();
        // An ad placeholder the ad platform did not fill in ({{campaign.name}}) says nothing.
        if (PLACEHOLDER.test(input.value.trim())) input.value = '';
        if (!input.value && value && !PLACEHOLDER.test(value)) input.value = value.slice(0, /clid|braid|fbc|fbp/i.test(key) ? 500 : 200);
    });
}

/** One click sends one enquiry; coming back with the browser's Back button gives the button back. */
function sendOnce(form) {
    const button = form.querySelector('.pw-send');
    const busy = on => {
        button.disabled = on;
        button.setAttribute('aria-busy', String(on));
    };
    form.addEventListener('submit', () => busy(true));
    window.addEventListener('pageshow', () => busy(false));
}

const form = document.querySelector('[data-widget-hosted-form]');
if (form) {
    fillAttribution(form);
    if (form.matches('[data-wizard]')) startWizard(form);
    clearableChoices(form);
    sendOnce(form);
}
document.querySelector('[data-widget-errors], .pw-thanks')?.focus();
