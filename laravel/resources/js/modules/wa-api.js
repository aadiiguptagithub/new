const TOAST = 'wa-toast';

/** An answer the page can show. status 0 means the server was not reached, so nobody knows if the work was done. */
export class ApiError extends Error {
    constructor(message, { status = 0, code = '', errors = {} } = {}) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.errors = errors;
    }
}

const page = () => document.querySelector('[data-wa-page]');

/** @param {string} path below /api/v1/whatsapp, such as "templates/sync" */
export async function api(method, path, body = null, { signal } = {}) {
    const { waApi, waCsrf } = page().dataset;
    const isForm = body instanceof FormData;
    let response;
    try {
        response = await fetch(`${waApi}/${path}`, {
            method,
            signal,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method === 'GET' ? {} : { 'X-CSRF-TOKEN': waCsrf }),
                ...(body && !isForm ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body && !isForm ? JSON.stringify(body) : body,
        });
    } catch (error) {
        if (error.name === 'AbortError') throw error;
        throw new ApiError('The server did not answer. Check your internet connection, then try again.');
    }
    const answer = await response.json().catch(() => null);
    if (response.ok && answer) return answer;
    const known = {
        401: 'You are signed out. Reload the page and sign in again.',
        413: 'This file is too large. Choose a file up to 5 MB.',
        419: 'This page is too old. Reload it, then try again.',
        429: 'Too many requests at once. Wait a minute, then try again.',
    }[response.status];
    const message = known ?? (response.status >= 500 || !answer?.message ? 'Something went wrong on the server. Try again in a minute.' : answer.message);
    throw new ApiError(message, { status: response.status || 500, code: answer?.code, errors: answer?.errors ?? {} });
}

/** Path of a WhatsApp page, such as pageUrl("templates"). */
export const pageUrl = (path) => `${page().dataset.waPages}/${path}`;

/** Lets the server know a repeated request, so nothing is sent twice. Also works on plain http, unlike randomUUID. */
export function requestKey() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

/** Loads the page again, or another one, and shows the message there. */
export function goWith(toast, url = null) {
    try {
        sessionStorage.setItem(TOAST, JSON.stringify(toast));
    } catch {
        // Without storage only the message is lost.
    }
    if (url) location.assign(url);
    else location.reload();
}

export function takeToast() {
    try {
        const saved = sessionStorage.getItem(TOAST);
        sessionStorage.removeItem(TOAST);
        return saved ? JSON.parse(saved) : null;
    } catch {
        return null;
    }
}

/** Runs one task per button at a time and shows that it is busy. aria-disabled keeps the keyboard focus on it. */
export async function working(button, label, task) {
    if (button.getAttribute('aria-disabled') === 'true') return undefined;
    const before = [...button.childNodes];
    button.setAttribute('aria-disabled', 'true');
    button.setAttribute('aria-busy', 'true');
    if (label) button.replaceChildren(label);
    try {
        return await task();
    } finally {
        button.removeAttribute('aria-disabled');
        button.removeAttribute('aria-busy');
        if (label) button.replaceChildren(...before);
    }
}
