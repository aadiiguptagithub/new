import { isAbsolute, join } from 'node:path';

const root = join(import.meta.dirname, '..');
const whole = (value, fallback, low, high) => {
    const number = Number(value ?? fallback);
    if (!Number.isInteger(number) || number < low || number > high) throw new Error(`A number between ${low} and ${high} is expected, not "${value}".`);
    return number;
};
/** Names that are reserved for this computer. They never belong to a site on the internet. */
export const isLocalName = (host) => /(^|\.)(localhost|test)$/.test(host);
const isLocal = (host) => isLocalName(host) || host === '127.0.0.1' || host === '[::1]';

/** Reads and checks the settings, so a wrong one stops the start instead of failing later. */
export function readConfig(env) {
    const secret = env.WHATSAPP_BRIDGE_SECRET ?? '';
    if (secret.length < 32) throw new Error('WHATSAPP_BRIDGE_SECRET needs at least 32 characters. Use the same value as in the CRM.');
    let app;
    try {
        app = new URL(env.WHATSAPP_BRIDGE_APP_URL ?? '');
    } catch {
        throw new Error('WHATSAPP_BRIDGE_APP_URL is missing. It is the public forms address of the CRM, such as https://forms.example.com');
    }
    if (app.protocol !== 'https:' && !(app.protocol === 'http:' && isLocal(app.hostname))) throw new Error('WHATSAPP_BRIDGE_APP_URL has to start with https://');
    const data = env.WHATSAPP_BRIDGE_DATA || 'data';
    return {
        secret,
        // With one address for everything the forms are at /forms.
        appUrl: app.origin + app.pathname.replace(/\/+$/, ''),
        host: env.WHATSAPP_BRIDGE_HOST || '127.0.0.1',
        port: whole(env.WHATSAPP_BRIDGE_PORT || undefined, 18095, 1, 65535),
        folder: isAbsolute(data) ? data : join(root, data),
        maximumSessions: whole(env.WHATSAPP_BRIDGE_MAX_NUMBERS || undefined, 100, 1, 1000),
        logLevel: env.WHATSAPP_BRIDGE_LOG || 'info',
    };
}
