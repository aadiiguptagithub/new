import { createCipheriv, createDecipheriv, hkdfSync, randomBytes } from 'node:crypto';
import { chmodSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { BufferJSON, initAuthCreds, proto } from 'baileys';

const DAY = 86400000;
const KEEP_MESSAGES = 14 * DAY;
const KEEP_EVENTS = 7 * DAY;

const SCHEMA = `
CREATE TABLE IF NOT EXISTS sessions (id TEXT PRIMARY KEY, creds BLOB, state TEXT NOT NULL, linked_at INTEGER, created_at INTEGER NOT NULL) STRICT;
CREATE TABLE IF NOT EXISTS signal_keys (session TEXT NOT NULL, type TEXT NOT NULL, id TEXT NOT NULL, value BLOB NOT NULL, PRIMARY KEY (session, type, id)) STRICT, WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS messages (session TEXT NOT NULL, id TEXT NOT NULL, mine INTEGER NOT NULL, value BLOB NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (session, id, mine)) STRICT;
CREATE INDEX IF NOT EXISTS messages_at ON messages (at);
CREATE TABLE IF NOT EXISTS sends (session TEXT NOT NULL, ref TEXT NOT NULL, message TEXT NOT NULL, done INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL, PRIMARY KEY (session, ref)) STRICT;
CREATE INDEX IF NOT EXISTS sends_message ON sends (session, message);
CREATE TABLE IF NOT EXISTS events (seq INTEGER PRIMARY KEY AUTOINCREMENT, session TEXT NOT NULL, body BLOB NOT NULL, tries INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL, at INTEGER NOT NULL) STRICT;
CREATE INDEX IF NOT EXISTS events_session ON events (session, seq);
`;

/** Everything the bridge has to remember. Values are sealed, so a copy of the file alone opens no WhatsApp account. */
export class Store {
    #db;
    #key;
    #statements = new Map();

    constructor(folder, secret) {
        mkdirSync(folder, { recursive: true, mode: 0o700 });
        const file = join(folder, 'bridge.sqlite');
        this.#key = Buffer.from(hkdfSync('sha256', secret, 'atelier-whatsapp-bridge', 'stored values', 32));
        this.#db = new DatabaseSync(file);
        chmodSync(file, 0o600);
        this.#db.exec('PRAGMA journal_mode = WAL; PRAGMA synchronous = NORMAL; PRAGMA busy_timeout = 5000; PRAGMA secure_delete = ON;');
        this.#db.exec(SCHEMA);
    }

    close() { this.#db.close(); }

    #run(sql, ...values) { return this.#statement(sql).run(...values); }
    #get(sql, ...values) { return this.#statement(sql).get(...values); }
    #all(sql, ...values) { return this.#statement(sql).all(...values); }
    #statement(sql) {
        if (!this.#statements.has(sql)) this.#statements.set(sql, this.#db.prepare(sql));
        return this.#statements.get(sql);
    }
    #together(work) {
        this.#db.exec('BEGIN IMMEDIATE');
        try {
            work();
            this.#db.exec('COMMIT');
        } catch (error) {
            this.#db.exec('ROLLBACK');
            throw error;
        }
    }

    /** The place of a value is sealed with it, so a value cannot be moved to another number. */
    #seal(place, value) {
        const iv = randomBytes(12);
        const cipher = createCipheriv('aes-256-gcm', this.#key, iv).setAAD(Buffer.from(place));
        const body = Buffer.concat([cipher.update(JSON.stringify(value, BufferJSON.replacer), 'utf8'), cipher.final()]);
        return Buffer.concat([iv, cipher.getAuthTag(), body]);
    }
    #open(place, sealed) {
        const bytes = Buffer.from(sealed);
        const decipher = createDecipheriv('aes-256-gcm', this.#key, bytes.subarray(0, 12)).setAAD(Buffer.from(place)).setAuthTag(bytes.subarray(12, 28));
        return JSON.parse(Buffer.concat([decipher.update(bytes.subarray(28)), decipher.final()]).toString('utf8'), BufferJSON.reviver);
    }
    /** Like #open, for values the bridge can do without: one that is damaged or sealed with another secret counts as missing. */
    #openOr(fallback, place, sealed) {
        try { return this.#open(place, sealed); } catch { return fallback; }
    }

    /* Sessions */

    sessions() { return this.#all('SELECT id, state, linked_at FROM sessions ORDER BY created_at'); }
    session(id) { return this.#get('SELECT id, state, linked_at FROM sessions WHERE id = ?', id); }
    add(id) { this.#run('INSERT INTO sessions (id, state, created_at) VALUES (?, ?, ?) ON CONFLICT (id) DO NOTHING', id, 'starting', Date.now()); }
    setState(id, state) { this.#run('UPDATE sessions SET state = ? WHERE id = ?', state, id); }
    setLinked(id) { this.#run('UPDATE sessions SET linked_at = ? WHERE id = ? AND linked_at IS NULL', Date.now(), id); }

    /** Forgets the WhatsApp account but keeps the session, so the same number can be scanned again. */
    forgetAccount(id) {
        this.#together(() => {
            this.#run('UPDATE sessions SET creds = NULL, linked_at = NULL WHERE id = ?', id);
            this.#run('DELETE FROM signal_keys WHERE session = ?', id);
        });
    }
    remove(id) {
        this.#together(() => {
            for (const table of ['signal_keys', 'messages', 'sends', 'events']) this.#run(`DELETE FROM ${table} WHERE session = ?`, id);
            this.#run('DELETE FROM sessions WHERE id = ?', id);
        });
    }

    /** The sign-in state in the form Baileys expects. Throws when the saved one cannot be opened. */
    auth(id) {
        const place = `creds|${id}`;
        const saved = this.#get('SELECT creds FROM sessions WHERE id = ?', id)?.creds;
        const creds = saved ? this.#open(place, saved) : initAuthCreds();
        const at = (type, key) => `key|${id}|${type}|${key}`;
        const revive = (type, value) => (type === 'app-state-sync-key' ? proto.Message.AppStateSyncKeyData.fromObject(value) : value);
        const run = (...values) => this.#run(...values);
        const each = (sql, ...values) => this.#all(sql, ...values);
        const open = (...values) => this.#openOr(undefined, ...values);
        // A closed connection may still try to save. Its keys must not mix with those of the next one.
        let released = false;
        return {
            creds,
            release: () => { released = true; },
            save: () => { if (!released) this.#run('UPDATE sessions SET creds = ? WHERE id = ?', this.#seal(place, creds), id); },
            keys: {
                get: async (type, keys) => {
                    const found = {};
                    for (const key of keys) {
                        const row = this.#get('SELECT value FROM signal_keys WHERE session = ? AND type = ? AND id = ?', id, type, key);
                        const value = row && open(at(type, key), row.value);
                        if (value !== undefined) found[key] = revive(type, value);
                    }
                    return found;
                },
                set: async (data) => {
                    if (released) return;
                    this.#together(() => {
                        for (const [type, values] of Object.entries(data)) {
                            for (const [key, value] of Object.entries(values ?? {})) {
                                if (value === null || value === undefined) run('DELETE FROM signal_keys WHERE session = ? AND type = ? AND id = ?', id, type, key);
                                else run('INSERT INTO signal_keys (session, type, id, value) VALUES (?, ?, ?, ?) ON CONFLICT (session, type, id) DO UPDATE SET value = excluded.value', id, type, key, this.#seal(at(type, key), value));
                            }
                        }
                    });
                },
                clear: async () => { run('DELETE FROM signal_keys WHERE session = ?', id); },
                async* list(type) {
                    for (const row of each('SELECT id, value FROM signal_keys WHERE session = ? AND type = ?', id, type)) {
                        const value = open(at(type, row.id), row.value);
                        if (value !== undefined) yield [row.id, revive(type, value)];
                    }
                },
                async* listIds(type) {
                    for (const row of each('SELECT id FROM signal_keys WHERE session = ? AND type = ?', id, type)) yield row.id;
                },
            },
        };
    }

    /* Recent messages: needed to send one again when a phone could not open it, and to fetch files. */

    keepMessage(session, message) {
        const { id, fromMe } = message.key;
        const mine = fromMe ? 1 : 0;
        const bytes = Buffer.from(proto.WebMessageInfo.encode(proto.WebMessageInfo.fromObject(message)).finish()).toString('base64');
        this.#run('INSERT INTO messages (session, id, mine, value, at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (session, id, mine) DO UPDATE SET value = excluded.value',
            session, id, mine, this.#seal(`message|${session}|${id}|${mine}`, bytes), Date.now());
    }
    message(session, id, fromMe) {
        const mine = fromMe ? 1 : 0;
        const row = this.#get('SELECT value FROM messages WHERE session = ? AND id = ? AND mine = ?', session, id, mine);
        const bytes = row && this.#openOr(undefined, `message|${session}|${id}|${mine}`, row.value);
        return bytes === undefined ? undefined : proto.WebMessageInfo.decode(Buffer.from(bytes, 'base64'));
    }

    /* Sends: one reference of the CRM always keeps one WhatsApp message id. */

    claimSend(session, ref, message) {
        this.#run('INSERT INTO sends (session, ref, message, at) VALUES (?, ?, ?, ?) ON CONFLICT (session, ref) DO NOTHING', session, ref, message, Date.now());
        const row = this.#get('SELECT message, done FROM sends WHERE session = ? AND ref = ?', session, ref);
        return { message: row.message, done: row.done === 1 };
    }
    finishSend(session, ref) { this.#run('UPDATE sends SET done = 1 WHERE session = ? AND ref = ?', session, ref); }
    refOf(session, message) { return this.#get('SELECT ref FROM sends WHERE session = ? AND message = ?', session, message)?.ref; }

    /* Events waiting for the CRM */

    addEvent(session, body) { this.#run('INSERT INTO events (session, body, next_at, at) VALUES (?, ?, 0, ?)', session, this.#seal(`event|${session}`, body), Date.now()); }
    /** An event that cannot be opened is set aside (tries -1), so it never holds up the ones behind it. */
    nextEvent(session) {
        for (;;) {
            const row = this.#get('SELECT seq, body, tries, next_at FROM events WHERE session = ? AND tries >= 0 ORDER BY seq LIMIT 1', session);
            const body = row && this.#openOr(undefined, `event|${session}`, row.body);
            if (!row) return undefined;
            if (body !== undefined) return { seq: row.seq, body, tries: row.tries, nextAt: row.next_at };
            this.#run('UPDATE events SET tries = -1 WHERE seq = ?', row.seq);
        }
    }
    /** After a restart the secret may be the right one again. */
    retryAside() { return this.#run('UPDATE events SET tries = 0 WHERE tries < 0').changes; }
    sessionsWithEvents() { return this.#all('SELECT DISTINCT session FROM events WHERE tries >= 0').map((row) => row.session); }
    delayEvent(seq, tries, nextAt) { this.#run('UPDATE events SET tries = ?, next_at = ? WHERE seq = ?', tries, nextAt, seq); }
    dropEvent(seq) { this.#run('DELETE FROM events WHERE seq = ?', seq); }
    waiting() { return this.#get('SELECT COUNT(*) AS total FROM events WHERE tries >= 0').total; }
    aside() { return this.#get('SELECT COUNT(*) AS total FROM events WHERE tries < 0').total; }

    tidy() {
        this.#run('DELETE FROM messages WHERE at < ?', Date.now() - KEEP_MESSAGES);
        this.#run('DELETE FROM sends WHERE at < ?', Date.now() - KEEP_MESSAGES);
        this.#run('DELETE FROM events WHERE at < ?', Date.now() - KEEP_EVENTS);
    }
}
