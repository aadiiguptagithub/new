import { DisconnectReason, defaultReconnectPolicy, generateMessageIDV2, isJidBroadcast, isJidGroup, isJidNewsletter, toNumber } from 'baileys';
import QRCode from 'qrcode';
import { digits, isPerson, person, publicId, readPublicId, shape, statusName } from './shape.mjs';

/** A short break in the connection is normal and not worth a warning. */
const QUIET_BREAK = 120000;
const SIGNED_OUT = new Set([DisconnectReason.loggedOut, DisconnectReason.multideviceMismatch]);
const BLOCKED = new Set([402, 403, 406]);
const OUTDATED = new Set([405, 409]);
const STOP = new Set([...SIGNED_OUT, ...BLOCKED, ...OUTDATED, DisconnectReason.connectionReplaced]);
const WAITING = new Set(['starting', 'qr', 'linking']);

/** A refusal the CRM can explain. */
export class Refusal extends Error {
    constructor(status, code, message) {
        super(message);
        this.status = status;
        this.code = code;
    }
}

/** Every linked number and its connection to WhatsApp. */
export class Numbers {
    #live = new Map();
    #options;

    /** @param options store, outbox, log, makeSocket(auth, getMessage), download(message, socket, maximum), maximumSessions, gap, quietBreak */
    constructor(options) {
        this.#options = { gap: () => 700 + Math.random() * 800, quietBreak: QUIET_BREAK, ...options };
    }

    /** After a restart every linked number connects again; half-finished links are dropped. */
    resume() {
        const { store } = this.#options;
        let delay = 0;
        for (const { id, state, linked_at: linkedAt } of store.sessions()) {
            if (!linkedAt) {
                if (WAITING.has(state)) store.setState(id, 'expired');
            } else if (!['logged_out', 'blocked'].includes(state)) {
                // One number that cannot be opened must not keep the others from connecting.
                let live;
                try { live = this.#prepare(id); } catch (error) { this.#unreadable(id, error); continue; }
                // Not all at the same moment, so many numbers do not look like an attack.
                live.starter = setTimeout(() => this.#open(live), delay);
                delay += 400;
            }
        }
    }

    list() { return this.#options.store.sessions().map(({ id }) => this.#describe(id)); }

    async show(id) {
        this.#known(id);
        const qr = this.#live.get(id)?.qr;
        return { ...this.#describe(id), qr: qr ? await QRCode.toDataURL(qr, { errorCorrectionLevel: 'M', margin: 2, width: 528 }) : null };
    }

    /** Connects a number, or shows a new code when it is not linked (any more). */
    start(id) {
        const { store, maximumSessions } = this.#options;
        if (!store.session(id)) {
            if (store.sessions().length >= maximumSessions) throw new Refusal(409, 'full', 'This bridge has no room for another number.');
            store.add(id);
        }
        const running = this.#live.get(id);
        if (running && ['starting', 'qr', 'linking', 'connected'].includes(running.state)) return this.#describe(id);
        this.#close(id);
        if (['logged_out', 'unreadable'].includes(store.session(id).state)) store.forgetAccount(id);
        let live;
        try {
            live = this.#prepare(id);
        } catch (error) {
            // The saved link is of no use any more; a new code is.
            this.#options.log.warn({ session: id, reason: error.name }, 'a saved link cannot be opened; a new code is asked for');
            store.forgetAccount(id);
            live = this.#prepare(id);
        }
        this.#open(live);
        return this.#describe(id);
    }

    /** Removes the link on the phone as well, when WhatsApp can be reached. */
    async remove(id) {
        const live = this.#live.get(id);
        if (live?.state === 'connected') await Promise.race([live.socket.logout().catch(() => {}), new Promise((done) => { setTimeout(done, 5000); })]);
        this.#close(id);
        this.#options.store.remove(id);
    }

    async send(id, { ref, to, recipient, type, text, file }) {
        const { store } = this.#options;
        this.#known(id);
        const live = this.#live.get(id);
        if (live?.state !== 'connected') throw new Refusal(409, 'not_connected', 'This number is not connected to WhatsApp right now.');
        const jid = to ? `${to}@s.whatsapp.net` : recipient;
        // Two calls with one reference share one send.
        if (live.sending.has(ref)) return live.sending.get(ref);
        const task = live.line.then(async () => {
            const claim = store.claimSend(id, ref, generateMessageIDV2(live.socket.user?.id));
            if (claim.done) return { id: publicId(id, { fromMe: true, id: claim.message }) };
            if (live.state !== 'connected') throw new Refusal(409, 'not_connected', 'This number is not connected to WhatsApp right now.');
            const content = type === 'text' ? { text, linkPreview: null }
                : type === 'image' ? { image: file.data, mimetype: file.mime, caption: text || undefined }
                    : { document: file.data, mimetype: file.mime, fileName: file.name, caption: text || undefined };
            let sent;
            try {
                sent = await live.socket.sendMessage(jid, content, { messageId: claim.message });
            } catch (error) {
                this.#options.log.warn({ session: id, code: error?.output?.statusCode }, 'a message was not sent');
                throw new Refusal(502, 'not_sent', 'WhatsApp did not take this message. Try again.');
            }
            store.finishSend(id, ref);
            if (sent?.message) store.keepMessage(id, sent);
            return { id: publicId(id, { fromMe: true, id: claim.message }) };
        });
        live.sending.set(ref, task);
        live.line = task.catch(() => {}).then(() => new Promise((done) => { setTimeout(done, this.#options.gap()); }));
        void task.catch(() => {}).finally(() => live.sending.delete(ref));
        return task;
    }

    async file(id, messageId, maximum) {
        this.#known(id);
        const key = readPublicId(id, messageId);
        const message = key && this.#options.store.message(id, key.id, key.fromMe);
        if (!message) throw new Refusal(404, 'no_file', 'This file is no longer available.');
        const live = this.#live.get(id);
        if (!live?.socket) throw new Refusal(409, 'not_connected', 'This number is not connected to WhatsApp right now.');
        return this.#options.download(message, live.socket, maximum);
    }

    /** Shuts down. Keys that WhatsApp changed in the last moment are still saved. */
    close() { for (const id of [...this.#live.keys()]) this.#close(id, true); }

    #known(id) { if (!this.#options.store.session(id)) throw new Refusal(404, 'unknown', 'This number is not known here.'); }

    #describe(id) {
        const live = this.#live.get(id);
        const saved = this.#options.store.session(id);
        const me = live?.auth.creds.me;
        return { id, state: live?.state ?? saved.state, linked: Boolean(saved.linked_at), phone: me && saved.linked_at ? digits(me.id) : null, name: me?.verifiedName ?? me?.name ?? null };
    }

    /** The saved link cannot be opened, for example because the secret was changed. It is kept: the right secret may come back. */
    #unreadable(id, error) {
        const { store, outbox, log } = this.#options;
        log.error({ session: id, reason: error.name }, 'the saved link of a number cannot be opened; was WHATSAPP_BRIDGE_SECRET changed?');
        store.setState(id, 'unreadable');
        outbox.add(id, 'device', { state: 'unreadable' });
    }

    #prepare(id) {
        const live = { id, state: 'starting', qr: null, socket: null, auth: this.#options.store.auth(id), line: Promise.resolve(), arriving: Promise.resolve(), sending: new Map(), quiet: null, starter: null, told: null };
        this.#live.set(id, live);
        this.#options.store.setState(id, 'starting');
        return live;
    }

    #open(live) {
        const { store, log } = this.#options;
        const { id, auth } = live;
        const socket = this.#options.makeSocket({
            auth,
            reconnect: (context) => (context.statusCode !== undefined && STOP.has(context.statusCode) ? false : defaultReconnectPolicy(context)),
            shouldIgnoreJid: (jid) => Boolean(isJidGroup(jid) || isJidBroadcast(jid) || isJidNewsletter(jid)),
            getMessage: async (key) => store.message(id, key.id, key.fromMe)?.message ?? undefined,
        });
        live.socket = socket;
        const mine = (work) => async (value) => {
            // A late event of a closed connection must not touch the new one.
            if (this.#live.get(id) !== live || live.socket !== socket) return;
            try {
                await work(value);
            } catch (error) {
                log.error({ session: id, reason: error.name }, 'an event of WhatsApp could not be used');
            }
        };
        socket.ev.on('creds.update', mine(() => auth.save()));
        socket.ev.on('connection.update', mine((update) => this.#connection(live, update)));
        // Looking up a phone number takes a moment, so messages wait in line and keep their order.
        const inOrder = (work) => (value) => { live.arriving = live.arriving.then(() => work(value)); };
        socket.ev.on('messages.upsert', inOrder(mine(async ({ messages }) => { for (const message of messages) await this.#message(live, message); })));
        socket.ev.on('messages.update', inOrder(mine(async (updates) => { for (const update of updates) await this.#update(live, update); })));
        // The reason also arrives as connection.update; an unhandled rejection would stop the whole bridge.
        socket.connect().catch(() => {});
    }

    #close(id, saveKeys = false) {
        const live = this.#live.get(id);
        if (!live) return;
        if (!saveKeys) live.auth.release();
        this.#live.delete(id);
        clearTimeout(live.quiet);
        clearTimeout(live.starter);
        if (live.socket) Promise.resolve(live.socket.destroy()).catch(() => {});
    }

    #enter(live, state) {
        if (live.state === state) return;
        live.state = state;
        this.#options.store.setState(live.id, state);
        this.#options.log.info({ session: live.id, state }, 'number changed');
    }

    /** Tells the CRM about a lasting change, once. */
    #tell(live, state, more = {}) {
        if (live.told === state) return;
        live.told = state;
        this.#options.outbox.add(live.id, 'device', { state, ...more });
    }

    #connection(live, { connection, lastDisconnect, qr, isNewLogin }) {
        const { store, quietBreak } = this.#options;
        if (qr) {
            live.qr = qr;
            this.#enter(live, 'qr');
        }
        if (isNewLogin) {
            live.qr = null;
            this.#enter(live, 'linking');
        }
        if (connection === 'open') {
            live.qr = null;
            clearTimeout(live.quiet);
            live.quiet = null;
            live.auth.save();
            store.setLinked(live.id);
            this.#enter(live, 'connected');
            const { phone, name } = this.#describe(live.id);
            this.#tell(live, 'connected', { phone, name });
        }
        if (connection !== 'close') return;
        const code = lastDisconnect?.error?.output?.statusCode;
        if (code === DisconnectReason.restartRequired) return;
        const hadCode = live.qr !== null || live.state === 'qr';
        live.qr = null;
        if (!live.auth.creds.me) {
            this.#enter(live, hadCode ? 'expired' : 'failed');
            this.#rest(live);
        } else if (SIGNED_OUT.has(code)) {
            this.#enter(live, 'logged_out');
            this.#tell(live, 'logged_out');
            this.#rest(live);
            store.forgetAccount(live.id);
        } else if (STOP.has(code)) {
            const state = BLOCKED.has(code) ? 'blocked' : OUTDATED.has(code) ? 'outdated' : 'replaced';
            this.#enter(live, state);
            this.#tell(live, state);
            this.#rest(live);
        } else {
            this.#enter(live, 'offline');
            live.quiet ??= setTimeout(() => this.#tell(live, 'offline'), quietBreak);
        }
    }

    /** The connection is over for good; the state stays readable in the store. */
    #rest(live) { this.#close(live.id); }

    async #message(live, message) {
        const { store, outbox } = this.#options;
        const { key } = message;
        if (!key?.id || !isPerson(key.remoteJid) || !message.message) return;
        // Only what arrives after linking. Everything older stays on the phone.
        const linkedAt = store.session(live.id)?.linked_at ?? Date.now();
        if (toNumber(message.messageTimestamp) * 1000 < linkedAt - 60000) return;
        if (key.fromMe && store.refOf(live.id, key.id)) return;
        const shaped = shape(live.id, message);
        if (!shaped) return;
        const who = await person(key, async (lid) => live.socket.signalRepository?.lidMapping?.getPNForLID(lid) ?? null);
        const me = live.auth.creds.me;
        if ((!who.phone && !who.lid) || who.phone === digits(me?.id ?? '') || (who.lid && me?.lid && digits(who.lid) === digits(me.lid))) return;
        store.keepMessage(live.id, message);
        if (key.fromMe) {
            outbox.add(live.id, 'message_echoes', { message_echoes: [{ ...shaped, to: who.phone ?? undefined, to_user_id: who.lid ?? undefined }] });
        } else {
            outbox.add(live.id, 'messages', {
                contacts: [{ wa_id: who.phone ?? undefined, user_id: who.lid ?? undefined, profile: { name: message.verifiedBizName || message.pushName || '' } }],
                messages: [{ ...shaped, from: who.phone ?? undefined, from_user_id: who.lid ?? undefined }],
            });
        }
    }

    async #update(live, { key, update }) {
        if (!key?.id || !isPerson(key.remoteJid)) return;
        // A message that could not be opened at first arrives here once the phone has sent it again.
        if (update.message && !update.message.editedMessage && update.messageTimestamp) await this.#message(live, { ...update, key: { ...key, ...update.key } });
        const status = key.fromMe && update.status !== undefined && update.status !== null ? statusName(update.status) : null;
        if (!status) return;
        this.#options.outbox.add(live.id, 'messages', { statuses: [{
            id: publicId(live.id, key), status, timestamp: String(Math.floor(Date.now() / 1000)),
            biz_opaque_callback_data: this.#options.store.refOf(live.id, key.id),
            ...(status === 'failed' ? { errors: [{ title: 'WhatsApp did not deliver this message.' }] } : {}),
        }] });
    }
}
