import { randomUUID } from 'node:crypto';
import { request as plain } from 'node:http';
import { request as secure } from 'node:https';
import { isLocalName } from './config.mjs';
import { signature } from './sign.mjs';

/** Answers after which a repeat cannot help: the number is gone or the call itself is wrong. */
const FINAL = new Set([400, 404, 410, 413, 422]);

/** Hands events to the CRM, one after the other for each number, and keeps them until the CRM has confirmed. */
export class Outbox {
    #store;
    #config;
    #log;
    #busy = new Set();
    #timers = new Map();
    #stopped = false;

    constructor(store, config, log) {
        this.#store = store;
        this.#config = config;
        this.#log = log;
    }

    start() {
        this.#store.retryAside();
        for (const session of this.#store.sessionsWithEvents()) this.#work(session);
        const aside = this.#store.aside();
        if (aside > 0) this.#log.warn({ aside }, 'some waiting events cannot be opened; was WHATSAPP_BRIDGE_SECRET changed?');
    }

    stop() {
        this.#stopped = true;
        for (const timer of this.#timers.values()) clearTimeout(timer);
    }

    add(session, field, value) {
        this.#store.addEvent(session, JSON.stringify({
            object: 'whatsapp_link', event: randomUUID(),
            entry: [{ id: session, changes: [{ field, value: { metadata: { phone_number_id: session }, ...value } }] }],
        }));
        this.#work(session);
    }

    #work(session) {
        if (this.#busy.has(session) || this.#stopped) return;
        this.#busy.add(session);
        clearTimeout(this.#timers.get(session));
        void this.#drain(session).catch((error) => this.#log.error({ session, reason: error.message }, 'events could not be read')).finally(() => {
            this.#busy.delete(session);
            // One can arrive in the moment between the last look and now.
            if (!this.#stopped && this.#store.nextEvent(session)?.nextAt <= Date.now()) this.#later(session, 0);
        });
    }

    #later(session, delay) {
        clearTimeout(this.#timers.get(session));
        this.#timers.set(session, setTimeout(() => this.#work(session), delay));
    }

    async #drain(session) {
        for (let event = this.#store.nextEvent(session); event && !this.#stopped; event = this.#store.nextEvent(session)) {
            const wait = event.nextAt - Date.now();
            if (wait > 0) { this.#later(session, wait); return; }
            const status = await this.#post(session, event.body);
            if (this.#stopped) return;
            if (status >= 200 && status < 300) this.#store.dropEvent(event.seq);
            else if (FINAL.has(status)) {
                this.#log.warn({ session, status }, 'the CRM refused an event for good');
                this.#store.dropEvent(event.seq);
            } else {
                const tries = event.tries + 1;
                const pause = Math.min(300, 2 ** Math.min(tries, 9)) * 1000;
                this.#log.warn({ session, status, tries }, 'the CRM did not take an event; trying again later');
                this.#store.delayEvent(event.seq, tries, Date.now() + pause);
            }
        }
    }

    #post(session, body) {
        const url = new URL(`${this.#config.appUrl}/webhooks/whatsapp-link/${session}`);
        const time = String(Math.floor(Date.now() / 1000));
        const isHere = isLocalName(url.hostname);
        return new Promise((done) => {
            const call = (url.protocol === 'https:' ? secure : plain)(url, {
                method: 'POST', timeout: 30000,
                // These names are this computer, also where Node cannot look them up.
                ...(isHere ? { lookup: (name, options, back) => (options.all ? back(null, [{ address: '127.0.0.1', family: 4 }]) : back(null, '127.0.0.1', 4)) } : {}),
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Content-Length': Buffer.byteLength(body), 'X-Bridge-Time': time, 'X-Bridge-Signature': signature(this.#config.secret, time, 'POST', url.pathname, body) },
            }, (answer) => { answer.resume(); answer.on('end', () => done(answer.statusCode)); answer.on('error', () => done(0)); });
            call.on('timeout', () => call.destroy());
            call.on('error', () => done(0));
            call.end(body);
        });
    }
}
