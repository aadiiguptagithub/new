import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readConfig } from '../src/config.mjs';
import { connect, formsAddress, setting, withSetting } from '../src/setup.mjs';

const EXAMPLE = 'WHATSAPP_BRIDGE_SECRET=\nWHATSAPP_BRIDGE_APP_URL=https://forms.example.com\nWHATSAPP_BRIDGE_PORT=18095\n';
const crm = (more = '') => `APP_URL=http://app.atelier.test:8000\nSINGLE_HOST=\nFORMS_HOST=forms.atelier.test\nDB_PASSWORD="a$1 b=c"\n${more}`;

test('a setting is read, changed in its place or added, and other lines stay', () => {
    assert.equal(setting('A=1\nB="two words"\n', 'B'), 'two words');
    assert.equal(setting('AB=1\n', 'B'), '');
    assert.equal(withSetting('A=1\nB=2\n', 'A', '$1'), 'A=$1\nB=2\n');
    assert.equal(withSetting('A=1', 'B', '2'), 'A=1\nB=2\n');
    assert.equal(withSetting('#A=1\r\nA=2\r\nC=3\r\n', 'A', '5').includes('#A=1'), true);
});

for (const [name, lines, expected] of [
    ['four hosts on this computer', crm(), 'http://forms.atelier.test:8000'],
    ['four hosts on a server', 'APP_URL=https://app.studio.com\nFORMS_HOST=forms.studio.com\n', 'https://forms.studio.com'],
    ['one address on a server', 'APP_URL=https://crm.studio.com\nSINGLE_HOST=crm.studio.com\nFORMS_HOST=forms.studio.com\n', 'https://crm.studio.com/forms'],
    ['one address on this computer', 'APP_URL=http://127.0.0.1:8000\nSINGLE_HOST=127.0.0.1\n', 'http://127.0.0.1:8000/forms'],
]) {
    test(`the bridge finds the CRM: ${name}`, () => {
        assert.equal(formsAddress(lines), expected);
        assert.equal(readConfig({ WHATSAPP_BRIDGE_SECRET: 'x'.repeat(32), WHATSAPP_BRIDGE_APP_URL: expected }).appUrl, expected);
    });
}

test('both sides get one new secret, and a second run changes nothing', () => {
    const first = connect(crm('WHATSAPP_ENABLED=false\nWHATSAPP_BRIDGE_URL=\nWHATSAPP_BRIDGE_SECRET=\n'), EXAMPLE);
    const secret = setting(first.crm, 'WHATSAPP_BRIDGE_SECRET');
    assert.ok(secret.length >= 32);
    assert.equal(setting(first.bridge, 'WHATSAPP_BRIDGE_SECRET'), secret);
    assert.equal(setting(first.crm, 'WHATSAPP_ENABLED'), 'true');
    assert.equal(setting(first.crm, 'WHATSAPP_BRIDGE_URL'), 'http://127.0.0.1:18095');
    assert.ok(first.crm.includes('DB_PASSWORD="a$1 b=c"\n'));
    assert.deepEqual(connect(first.crm, first.bridge), first);
});

test('a secret that is in use stays', () => {
    const used = 'u'.repeat(40);
    assert.equal(setting(connect(crm(), EXAMPLE.replace('SECRET=', `SECRET=${used}`)).crm, 'WHATSAPP_BRIDGE_SECRET'), used);
    assert.equal(setting(connect(crm(`WHATSAPP_BRIDGE_SECRET=${used}\n`), EXAMPLE).bridge, 'WHATSAPP_BRIDGE_SECRET'), used);
});

test('plain http is refused for every address that is not this computer', () => {
    for (const address of ['http://forms.studio.com', 'http://forms.studio.test.com', 'http://mytest', 'http://192.168.1.5']) {
        assert.throws(() => readConfig({ WHATSAPP_BRIDGE_SECRET: 'x'.repeat(32), WHATSAPP_BRIDGE_APP_URL: address }), /https/);
    }
});
