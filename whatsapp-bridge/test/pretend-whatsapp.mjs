import { EventEmitter } from 'node:events';

const closed = (statusCode) => ({ connection: 'close', lastDisconnect: { error: { output: { statusCode } }, date: new Date() } });

/** Stands in for WhatsApp in tests. It follows the order of events of Baileys: code, new login, restart, open. */
export function pretendWhatsApp({ qr = 'pretend-code' } = {}) {
    const sockets = [];
    const sent = [];
    const known = new Map();
    const makeSocket = (options) => {
        const ev = new EventEmitter();
        const { creds } = options.auth;
        const say = (update) => ev.emit('connection.update', update);
        const socket = {
            ev, options,
            get user() { return creds.me; },
            signalRepository: { lidMapping: { getPNForLID: async (lid) => known.get(lid) ?? null } },
            connect: async () => { setTimeout(() => (creds.me ? say({ connection: 'open' }) : say({ qr })), 5); },
            destroy: async () => { socket.gone = true; ev.removeAllListeners(); },
            logout: async () => { socket.loggedOut = true; say(closed(401)); },
            updateMediaMessage: async (message) => message,
            sendMessage: async (jid, content, { messageId }) => {
                if (socket.refuse) throw Object.assign(new Error('refused'), { output: { statusCode: 500 } });
                sent.push({ jid, content, id: messageId, from: creds.me.id });
                return { key: { remoteJid: jid, fromMe: true, id: messageId }, message: { conversation: content.text ?? '' }, messageTimestamp: Math.floor(Date.now() / 1000) };
            },
            /* What a test can make happen */
            scan: (phone, name = 'Studio phone') => {
                creds.me = { id: `${phone}:7@s.whatsapp.net`, name, lid: `${phone}99:7@lid` };
                ev.emit('creds.update', {});
                say({ isNewLogin: true });
                say(closed(515));
                setTimeout(() => say({ connection: 'open' }), 5);
            },
            drop: (statusCode) => say(closed(statusCode)),
            back: () => say({ connection: 'open' }),
            write: (message, type = 'notify') => ev.emit('messages.upsert', { type, messages: [{ messageTimestamp: Math.floor(Date.now() / 1000), pushName: 'Asha Verma', ...message }] }),
            update: (key, update) => ev.emit('messages.update', [{ key, update }]),
        };
        sockets.push(socket);
        return socket;
    };
    const download = async () => ({ mime: 'image/png', data: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64') });
    return { makeSocket, download, sockets, sent, known, last: () => sockets.at(-1) };
}
