import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { afterEach, beforeEach, test } from 'node:test';
import { startBridge } from '../src/bridge.mjs';
import { readConfig } from '../src/config.mjs';
import { isSigned, signature } from '../src/sign.mjs';
import { pretendWhatsApp } from './pretend-whatsapp.mjs';

const SECRET = 'a-test-secret-with-more-than-32-characters';
const A = '01JZZZZZZZZZZZZZZZZZZZZZZA';
const B = '01JZZZZZZZZZZZZZZZZZZZZZZB';
let folder; let crm; let events; let crmStatus; let bridge; let world; let config;

const until = async (check, what = 'the expected state') => {
    for (let i = 0; i < 300; i += 1) {
        const value = await check();
        if (value) return value;
        await new Promise((done) => { setTimeout(done, 10); });
    }
    throw new Error(`Waited too long for ${what}`);
};
const call = async (method, path, body, { secret = SECRET, time = String(Math.floor(Date.now() / 1000)) } = {}) => {
    const text = body ? JSON.stringify(body) : '';
    const answer = await fetch(`http://127.0.0.1:${bridge.port}${path}`, { method, body: text || undefined, headers: { 'X-Bridge-Time': time, 'X-Bridge-Signature': signature(secret, time, method, path, text) } });
    return { status: answer.status, type: answer.headers.get('x-file-type'), body: answer.headers.get('content-type') === 'application/json' ? await answer.json() : Buffer.from(await answer.arrayBuffer()) };
};
const changes = (field) => events.flatMap((event) => event.entry[0].changes).filter((change) => change.field === field).map((change) => change.value);
const state = async (id) => (await call('GET', `/sessions/${id}`)).body.state;
const start = async () => { bridge = await startBridge(config, { ...world, gap: () => 1, quietBreak: 30 }); };
const link = async (id = A, phone = '919000000001') => {
    await call('PUT', `/sessions/${id}`);
    await until(async () => await state(id) === 'qr', 'a code');
    world.last().scan(phone);
    await until(async () => await state(id) === 'connected', 'a connection');
    return world.last();
};
const text = (id, body, chat = '919812345678@s.whatsapp.net', key = {}) => ({ key: { remoteJid: chat, fromMe: false, id, ...key }, message: { conversation: body } });

beforeEach(async () => {
    folder = mkdtempSync(join(tmpdir(), 'wa-bridge-'));
    events = [];
    crmStatus = 200;
    crm = createServer(async (request, response) => {
        const parts = [];
        for await (const part of request) parts.push(part);
        const body = Buffer.concat(parts);
        assert.ok(isSigned(config.secret, { time: request.headers['x-bridge-time'], given: request.headers['x-bridge-signature'], method: 'POST', path: request.url, body }));
        if (crmStatus === 200) events.push(JSON.parse(body));
        response.writeHead(crmStatus).end();
    });
    await new Promise((ready) => { crm.listen(0, '127.0.0.1', ready); });
    world = pretendWhatsApp();
    config = { ...readConfig({ WHATSAPP_BRIDGE_SECRET: SECRET, WHATSAPP_BRIDGE_APP_URL: `http://127.0.0.1:${crm.address().port}`, WHATSAPP_BRIDGE_DATA: folder, WHATSAPP_BRIDGE_LOG: 'silent' }), port: 0 };
    await start();
});
afterEach(async () => {
    await bridge.stop();
    crm.closeAllConnections();
    await new Promise((done) => { crm.close(done); });
    rmSync(folder, { recursive: true, force: true });
});

test('settings that would be unsafe stop the start', () => {
    const good = { WHATSAPP_BRIDGE_SECRET: SECRET, WHATSAPP_BRIDGE_APP_URL: 'https://forms.example.com' };
    assert.equal(readConfig(good).host, '127.0.0.1');
    assert.throws(() => readConfig({ ...good, WHATSAPP_BRIDGE_SECRET: 'short' }), /32 characters/);
    assert.throws(() => readConfig({ ...good, WHATSAPP_BRIDGE_APP_URL: 'http://forms.example.com' }), /https/);
    assert.throws(() => readConfig({ ...good, WHATSAPP_BRIDGE_APP_URL: '' }), /missing/);
    assert.throws(() => readConfig({ ...good, WHATSAPP_BRIDGE_PORT: 'x' }), /number/);
});

test('unsigned, wrongly signed and old calls are refused', async () => {
    assert.equal((await fetch(`http://127.0.0.1:${bridge.port}/sessions`)).status, 401);
    assert.equal((await call('GET', '/sessions', null, { secret: `${SECRET}x` })).status, 401);
    assert.equal((await call('GET', '/sessions', null, { time: String(Math.floor(Date.now() / 1000) - 400) })).status, 401);
    assert.equal((await call('GET', '/sessions')).status, 200);
    assert.equal((await call('GET', '/other')).status, 404);
    assert.equal((await call('GET', `/sessions/${A}`)).status, 404);
});

test('a scan links the number and tells the CRM once', async () => {
    await call('PUT', `/sessions/${A}`);
    const shown = await until(async () => { const { body } = await call('GET', `/sessions/${A}`); return body.qr && body; });
    assert.match(shown.qr, /^data:image\/png;base64,/);
    assert.equal(shown.linked, false);
    await call('PUT', `/sessions/${A}`);
    assert.equal(world.sockets.length, 1);
    world.last().scan('919000000001');
    const linked = await until(async () => { const { body } = await call('GET', `/sessions/${A}`); return body.state === 'connected' && body; });
    assert.deepEqual([linked.phone, linked.name, linked.linked, linked.qr], ['919000000001', 'Studio phone', true, null]);
    await until(() => changes('device').length === 1);
    assert.equal(changes('device')[0].phone, '919000000001');
    assert.equal(changes('device')[0].metadata.phone_number_id, A);
});

test('a code nobody scans ends, and a new one can be asked for', async () => {
    await call('PUT', `/sessions/${A}`);
    await until(async () => await state(A) === 'qr');
    world.last().drop(408);
    assert.equal(await state(A), 'expired');
    await call('PUT', `/sessions/${A}`);
    await until(async () => await state(A) === 'qr');
    assert.equal(world.sockets.length, 2);
    assert.equal(changes('device').length, 0);
});

test('messages, replies from the phone and receipts reach the CRM in order; groups and old messages do not', async () => {
    const phone = await link();
    world.known.set('55501@lid', '919812345678@s.whatsapp.net');
    phone.write(text('M1', 'First', '55501@lid'));
    phone.write(text('M2', 'Second', '55501@lid', { remoteJidAlt: '919812345678@s.whatsapp.net' }));
    phone.write(text('M3', 'Hidden number', '55502@lid'));
    phone.write(text('G1', 'Group', '120363000000000000@g.us'));
    phone.write({ ...text('O1', 'Old'), messageTimestamp: 1600000000 }, 'append');
    phone.write({ key: text('P1', '').key, message: { protocolMessage: { type: 0 } } });
    phone.write(text('E1', 'Typed on the phone', undefined, { fromMe: true }), 'append');
    await until(() => changes('message_echoes').length === 1);
    const messages = changes('messages').flatMap((value) => value.messages ?? []);
    assert.deepEqual(messages.map((message) => [message.text.body, message.from, message.from_user_id]), [['First', '919812345678', '55501@lid'], ['Second', '919812345678', '55501@lid'], ['Hidden number', undefined, '55502@lid']]);
    assert.equal(messages[0].id, `${A}.t.M1`);
    assert.equal(changes('message_echoes')[0].message_echoes[0].to, '919812345678');
    assert.equal(changes('messages')[0].contacts[0].profile.name, 'Asha Verma');
});

test('files, places, contacts and reactions keep what the CRM needs', async () => {
    const phone = await link();
    const key = (id) => ({ remoteJid: '919812345678@s.whatsapp.net', fromMe: false, id });
    phone.write({ key: key('I1'), message: { ephemeralMessage: { message: { imageMessage: { mimetype: 'image/png', caption: 'Hall', fileLength: 70 } } } } });
    phone.write({ key: key('D1'), message: { documentWithCaptionMessage: { message: { documentMessage: { mimetype: 'application/pdf', fileName: 'plan.pdf' } } } } });
    phone.write({ key: key('L1'), message: { locationMessage: { degreesLatitude: 19.07, degreesLongitude: 72.87, name: 'Site' } } });
    phone.write({ key: key('C1'), message: { contactMessage: { displayName: 'Ravi', vcard: 'BEGIN:VCARD\nTEL;type=CELL;waid=919800000000:+91 98000 00000\nEND:VCARD' } } });
    phone.write({ key: key('R1'), message: { reactionMessage: { text: '👍' } } });
    phone.write({ key: key('X1'), message: { orderMessage: { orderId: '1' } } });
    const found = await until(() => { const all = changes('messages').map((value) => value.messages[0]); return all.length === 6 && all; });
    assert.deepEqual(found.map((message) => message.type), ['image', 'document', 'location', 'contacts', 'reaction', 'unsupported']);
    assert.equal(found[0].image.caption, 'Hall');
    assert.equal(found[1].document.filename, 'plan.pdf');
    assert.equal(found[3].contacts[0].phones[0].phone, '+91 98000 00000');
    const file = await call('GET', `/sessions/${A}/files/${found[0].image.id}`);
    assert.deepEqual([file.status, file.type, file.body.subarray(1, 4).toString()], [200, 'image/png', 'PNG']);
    assert.equal((await call('GET', `/sessions/${A}/files/${A}.t.NONE`)).status, 404);
});

test('one reference sends once, also when two calls overlap or the first try failed', async () => {
    const phone = await link();
    const message = { ref: 'reference-1', to: '919812345678', type: 'text', text: 'Hello' };
    const answers = await Promise.all([call('POST', `/sessions/${A}/messages`, message), call('POST', `/sessions/${A}/messages`, message)]);
    answers.push(await call('POST', `/sessions/${A}/messages`, message));
    assert.deepEqual(answers.map((answer) => answer.status), [201, 201, 201]);
    assert.equal(new Set(answers.map((answer) => answer.body.id)).size, 1);
    assert.equal(world.sent.length, 1);
    assert.equal(world.sent[0].jid, '919812345678@s.whatsapp.net');

    phone.refuse = true;
    const failed = await call('POST', `/sessions/${A}/messages`, { ...message, ref: 'reference-2' });
    assert.deepEqual([failed.status, failed.body.code], [502, 'not_sent']);
    phone.refuse = false;
    assert.equal((await call('POST', `/sessions/${A}/messages`, { ...message, ref: 'reference-2' })).status, 201);
    assert.equal(world.sent.length, 2);

    const key = { remoteJid: message.to, fromMe: true, id: world.sent[0].id };
    phone.update({ ...key, remoteJid: '919812345678@s.whatsapp.net' }, { status: 4 });
    // The copy of our own message is not a reply typed on the phone.
    phone.write(text(world.sent[0].id, 'Hello', undefined, { fromMe: true }), 'append');
    const report = await until(() => changes('messages').flatMap((value) => value.statuses ?? [])[0]);
    assert.deepEqual([report.status, report.id, report.biz_opaque_callback_data], ['read', answers[0].body.id, 'reference-1']);
    assert.equal(changes('message_echoes').length, 0);
});

test('files are sent with their name and wrong calls are refused', async () => {
    await link();
    const file = { name: 'plan.pdf', mime: 'application/pdf', data: Buffer.from('%PDF-1.4').toString('base64') };
    assert.equal((await call('POST', `/sessions/${A}/messages`, { ref: 'reference-3', recipient: '55502@lid', type: 'document', text: 'Plan', file })).status, 201);
    assert.deepEqual([world.sent[0].jid, world.sent[0].content.fileName, world.sent[0].content.document.toString()], ['55502@lid', 'plan.pdf', '%PDF-1.4']);
    for (const wrong of [{ to: '12' }, { recipient: '1203@g.us' }, { type: 'sticker' }, { text: '' }, { ref: '1' }]) {
        assert.equal((await call('POST', `/sessions/${A}/messages`, { ref: 'reference-4', to: '919812345678', type: 'text', text: 'x', ...wrong, ...(wrong.recipient ? { to: undefined } : {}) })).status, 422);
    }
});

test('events wait on disk while the CRM is away and survive a restart', async () => {
    crmStatus = 503;
    await link();
    world.last().write(text('W1', 'While you were away'));
    await until(() => bridge.store.waiting() === 2);
    await bridge.stop();
    crmStatus = 200;
    await start();
    await until(() => changes('messages').length === 1, 'the waiting message');
    assert.equal(changes('messages')[0].messages[0].text.body, 'While you were away');
    await until(async () => await state(A) === 'connected', 'the number after a restart');
});

test('short breaks are quiet, long ones are reported, and coming back too', async () => {
    const phone = await link();
    phone.drop(428);
    phone.back();
    await new Promise((done) => { setTimeout(done, 60); });
    assert.deepEqual(changes('device').map((value) => value.state), ['connected']);
    phone.drop(428);
    assert.equal((await call('POST', `/sessions/${A}/messages`, { ref: 'reference-5', to: '919812345678', type: 'text', text: 'x' })).status, 409);
    await until(() => changes('device').length === 2);
    phone.back();
    await until(() => changes('device').length === 3);
    assert.deepEqual(changes('device').map((value) => value.state), ['connected', 'offline', 'connected']);
});

test('a phone that removes the link has to be scanned again; a ban is named', async () => {
    (await link()).drop(401);
    await until(() => changes('device').at(-1)?.state === 'logged_out');
    assert.equal(await state(A), 'logged_out');
    await call('PUT', `/sessions/${A}`);
    await until(async () => await state(A) === 'qr', 'a fresh code');
    assert.equal(world.last().user, undefined);
    (await link(B, '919000000002')).drop(403);
    await until(() => changes('device').at(-1)?.state === 'blocked');
    assert.equal(await state(B), 'blocked');
});

test('numbers do not mix, and removing one forgets it completely', async () => {
    const first = await link(A, '919000000001');
    const second = await link(B, '919000000002');
    first.write(text('SAME', 'For A'));
    second.write(text('SAME', 'For B'));
    await until(() => changes('messages').length === 2);
    assert.deepEqual(changes('messages').map((value) => [value.metadata.phone_number_id, value.messages[0].text.body]).sort(), [[A, 'For A'], [B, 'For B']]);
    await call('POST', `/sessions/${B}/messages`, { ref: 'reference-6', to: '919812345678', type: 'text', text: 'From B' });
    assert.match(world.sent[0].from, /^919000000002/);
    assert.equal((await call('DELETE', `/sessions/${A}`)).status, 200);
    assert.equal(first.loggedOut, true);
    assert.equal((await call('GET', `/sessions/${A}`)).status, 404);
    assert.equal((await call('GET', '/sessions')).body.sessions.length, 1);
});

test('nothing readable is left on the disk', async () => {
    const phone = await link();
    crmStatus = 503;
    phone.write(text('S1', 'A very private sentence'));
    await until(() => bridge.store.waiting() === 1);
    const bytes = Buffer.concat(['bridge.sqlite', 'bridge.sqlite-wal'].map((name) => readFileSync(join(folder, name)))).toString('latin1');
    for (const secret of ['A very private sentence', 'Asha Verma', '919000000001', 'noiseKey']) assert.equal(bytes.includes(secret), false, secret);
});

test('a number that cannot be opened keeps no other number from connecting, and a new code repairs it', async () => {
    await link(A, '919000000001');
    await link(B, '919000000002');
    await until(() => changes('device').length === 2);
    const damage = (sql) => { const db = new DatabaseSync(join(folder, 'bridge.sqlite')); db.exec(sql); db.close(); };
    await bridge.stop();
    damage(`UPDATE sessions SET creds = x'${'00'.repeat(60)}' WHERE id = '${A}'`);
    await start();
    await until(async () => await state(B) === 'connected', 'the other number');
    assert.equal(await state(A), 'unreadable');
    await until(() => changes('device').some((value) => value.state === 'unreadable' && value.metadata.phone_number_id === A), 'the news for the CRM');
    await call('PUT', `/sessions/${A}`);
    await until(async () => await state(A) === 'qr', 'a fresh code');
    world.last().scan('919000000001');
    await until(async () => await state(A) === 'connected', 'the repaired number');
});

test('another secret opens nothing, and the right one brings numbers and waiting messages back', async () => {
    const phone = await link();
    await until(() => changes('device').length === 1);
    crmStatus = 503;
    phone.write(text('K1', 'Sealed with the first secret'));
    await until(() => bridge.store.waiting() === 1);
    await bridge.stop();
    const right = config;
    // The CRM takes nothing meanwhile: this is about what stays on the disk.
    config = { ...right, secret: `${SECRET}-changed` };
    bridge = await startBridge(config, { ...world, gap: () => 1, quietBreak: 30 });
    assert.equal((await call('GET', `/sessions/${A}`, null, { secret: config.secret })).body.state, 'unreadable');
    assert.equal(bridge.store.aside(), 1);
    assert.equal(bridge.store.message(A, 'K1', false), undefined);
    await bridge.stop();
    config = right;
    crmStatus = 200;
    await start();
    await until(async () => await state(A) === 'connected', 'the number with the right secret');
    await until(() => changes('messages').length === 1, 'the waiting message');
    assert.equal(changes('messages')[0].messages[0].text.body, 'Sealed with the first secret');
});

test('one event that cannot be opened does not hold up the ones behind it', async () => {
    const phone = await link();
    await until(() => changes('device').length === 1);
    crmStatus = 503;
    for (const id of ['H1', 'H2', 'H3']) phone.write(text(id, id));
    await until(() => bridge.store.waiting() === 3);
    await bridge.stop();
    const db = new DatabaseSync(join(folder, 'bridge.sqlite'));
    db.exec(`UPDATE events SET body = x'${'00'.repeat(60)}' WHERE seq = (SELECT MIN(seq) FROM events)`);
    db.close();
    crmStatus = 200;
    await start();
    await until(() => changes('messages').length === 2, 'the messages behind it');
    assert.deepEqual(changes('messages').map((value) => value.messages[0].text.body), ['H2', 'H3']);
    assert.equal(bridge.store.aside(), 1);
});
