import makeWASocket, { Browsers, downloadMediaMessage, extractMessageContent, getContentType, makeCacheableSignalKeyStore, toNumber } from 'baileys';
import pino from 'pino';
import { Refusal } from './numbers.mjs';

// Baileys writes phone numbers into its log, so it stays silent.
const silent = pino({ level: 'silent' });

/** A connection to the real WhatsApp. It asks for no history and does not show the person as online. */
export const makeSocket = ({ auth, ...rest }) => makeWASocket({
    ...rest,
    auth: { creds: auth.creds, keys: makeCacheableSignalKeyStore(auth.keys, silent) },
    logger: silent, browser: Browsers.appropriate('Chrome'), autoConnect: false, emitOwnEvents: false, markOnlineOnConnect: false,
    syncFullHistory: false, shouldSyncHistoryMessage: () => false, generateHighQualityLinkPreview: false,
});

export async function download(message, socket, maximum) {
    const content = extractMessageContent(message.message);
    const part = content?.[getContentType(content)];
    if (toNumber(part?.fileLength) > maximum) throw new Refusal(413, 'too_large', 'This file is too large to keep.');
    const parts = [];
    let size = 0;
    let stream;
    try {
        stream = await downloadMediaMessage(message, 'stream', {}, { logger: silent, reuploadRequest: socket.updateMediaMessage });
        for await (const chunk of stream) {
            size += chunk.length;
            if (size > maximum) throw new Refusal(413, 'too_large', 'This file is too large to keep.');
            parts.push(chunk);
        }
    } catch (error) {
        stream?.destroy();
        if (error instanceof Refusal) throw error;
        throw new Refusal(502, 'not_fetched', 'WhatsApp did not give this file.');
    }
    return { mime: (part?.mimetype ?? 'application/octet-stream').split(';')[0].trim(), data: Buffer.concat(parts) };
}
