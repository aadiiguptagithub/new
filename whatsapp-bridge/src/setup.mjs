import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

/** The value of a setting in the text of an .env file, or '' when it is missing or empty. */
export const setting = (text, name) => (new RegExp(`^${name}=(.*)$`, 'm').exec(text)?.[1] ?? '').trim().replace(/^(["'])(.*)\1$/, '$2');

/** Changes one line, or adds it at the end, and leaves every other line as it is. */
export function withSetting(text, name, value) {
    const line = `${name}=${value}`;
    const place = new RegExp(`^${name}=.*$`, 'm');
    return place.test(text) ? text.replace(place, () => line) : `${text}${text === '' || text.endsWith('\n') ? '' : '\n'}${line}\n`;
}

/** Where the CRM takes calls of the bridge: the forms host, or /forms when one address serves everything. */
export function formsAddress(crm) {
    const app = new URL(setting(crm, 'APP_URL'));
    if (setting(crm, 'SINGLE_HOST')) return `${app.origin}/forms`;
    return `${app.protocol}//${setting(crm, 'FORMS_HOST') || app.hostname}${app.port ? `:${app.port}` : ''}`;
}

/** Gives both .env files the same secret and each other's address. A secret that is in use stays, so no phone has to be scanned again. */
export function connect(crm, bridge) {
    const secret = [bridge, crm].map((text) => setting(text, 'WHATSAPP_BRIDGE_SECRET')).find((value) => value.length >= 32) ?? randomBytes(48).toString('base64url');
    const port = setting(bridge, 'WHATSAPP_BRIDGE_PORT') || '18095';
    return {
        crm: [['WHATSAPP_ENABLED', 'true'], ['WHATSAPP_BRIDGE_URL', setting(crm, 'WHATSAPP_BRIDGE_URL') || `http://127.0.0.1:${port}`], ['WHATSAPP_BRIDGE_SECRET', secret]]
            .reduce((text, [name, value]) => withSetting(text, name, value), crm),
        bridge: [['WHATSAPP_BRIDGE_SECRET', secret], ['WHATSAPP_BRIDGE_APP_URL', formsAddress(crm)]]
            .reduce((text, [name, value]) => withSetting(text, name, value), bridge),
    };
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    const root = join(import.meta.dirname, '..');
    const crmFile = process.argv[2] ?? join(root, '..', 'laravel', '.env');
    const bridgeFile = join(root, '.env');
    if (!existsSync(crmFile)) {
        console.error(`There is no ${crmFile}. Set up the CRM first (INSTALL.md).`);
        process.exit(1);
    }
    const files = connect(readFileSync(crmFile, 'utf8'), readFileSync(existsSync(bridgeFile) ? bridgeFile : join(root, '.env.example'), 'utf8'));
    writeFileSync(bridgeFile, files.bridge, { mode: 0o600 });
    writeFileSync(crmFile, files.crm);
    console.log(`Ready. The bridge will call ${setting(files.bridge, 'WHATSAPP_BRIDGE_APP_URL')}. Start it with: npm start`);
}
