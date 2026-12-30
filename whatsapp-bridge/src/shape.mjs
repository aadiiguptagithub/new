import { isLidUser, isPnUser, jidNormalizedUser, normalizeMessageContent, toNumber, WAMessageStatus } from 'baileys';

const MEDIA = { imageMessage: 'image', videoMessage: 'video', ptvMessage: 'video', audioMessage: 'audio', documentMessage: 'document', stickerMessage: 'sticker' };
/** Parts that only help the apps talk to each other. A person never sees them. */
const SILENT = new Set(['protocolMessage', 'senderKeyDistributionMessage', 'messageContextInfo', 'keepInChatMessage', 'pinInChatMessage', 'encReactionMessage', 'pollUpdateMessage', 'editedMessage',
    'secretEncryptedMessage', 'messageHistoryBundle', 'messageHistoryNotice', 'associatedChildMessage', 'deviceSentMessage', 'fastRatchetKeySenderKeyDistributionMessage']);
const STATUS = { [WAMessageStatus.ERROR]: 'failed', [WAMessageStatus.SERVER_ACK]: 'sent', [WAMessageStatus.DELIVERY_ACK]: 'delivered', [WAMessageStatus.READ]: 'read', [WAMessageStatus.PLAYED]: 'read' };

export const digits = (jid) => jidNormalizedUser(jid).split('@')[0];
export const isPerson = (jid) => Boolean(isPnUser(jid) || isLidUser(jid));

/** Two numbers of one company can write to each other, so an id also names the number and the side. */
export const publicId = (session, key) => `${session}.${key.fromMe ? 'm' : 't'}.${key.id}`;
export const readPublicId = (session, value) => {
    const [owner, side, ...rest] = String(value).split('.');
    return owner === session && ['m', 't'].includes(side) && rest.length ? { fromMe: side === 'm', id: rest.join('.') } : null;
};

/** Phone number and hidden id of the other person. Newer chats only carry the hidden id (LID). */
export async function person(key, lookUp) {
    const known = [key.remoteJid, key.remoteJidAlt].filter(Boolean);
    const lid = known.find((jid) => isLidUser(jid));
    const phone = known.find((jid) => isPnUser(jid)) ?? (lid ? await lookUp(lid).catch(() => null) : null);
    return { phone: phone ? digits(phone) : null, lid: lid ? jidNormalizedUser(lid) : null };
}

const card = (contact) => ({
    name: { formatted_name: contact.displayName ?? '' },
    phones: [{ phone: /TEL[^:\n]*:([+\d][\d\s().-]*)/.exec(contact.vcard ?? '')?.[1].trim() ?? '' }],
});

/** The message in the shape of Meta's webhook, or null when there is nothing to show. */
export function shape(session, message) {
    const content = normalizeMessageContent(message.message);
    if (!content) return null;
    const type = Object.keys(content).find((key) => content[key] !== null && content[key] !== undefined && !SILENT.has(key));
    if (!type) return null;
    const part = content[type];
    const id = publicId(session, message.key);
    const base = { id, timestamp: String(toNumber(message.messageTimestamp) || Math.floor(Date.now() / 1000)) };
    const text = (body) => ({ ...base, type: 'text', text: { body } });
    if (type in MEDIA) {
        const kind = MEDIA[type];
        return { ...base, type: kind, [kind]: { id, mime_type: (part.mimetype ?? '').split(';')[0], caption: part.caption || undefined, filename: part.fileName || undefined } };
    }
    switch (type) {
        case 'conversation': return part ? text(part) : null;
        case 'extendedTextMessage': return part.text ? text(part.text) : null;
        case 'locationMessage':
        case 'liveLocationMessage': return { ...base, type: 'location', location: { latitude: part.degreesLatitude ?? 0, longitude: part.degreesLongitude ?? 0, name: part.name || undefined, address: part.address || part.caption || undefined } };
        case 'contactMessage': return { ...base, type: 'contacts', contacts: [card(part)] };
        case 'contactsArrayMessage': return { ...base, type: 'contacts', contacts: (part.contacts ?? []).map(card) };
        case 'reactionMessage': return { ...base, type: 'reaction', reaction: { emoji: part.text ?? '' } };
        case 'buttonsResponseMessage':
        case 'templateButtonReplyMessage': return text(part.selectedDisplayText || 'Button pressed');
        case 'listResponseMessage': return text(part.title || 'List answered');
        case 'interactiveResponseMessage': return text(part.body?.text || 'Form answered');
        case 'pollCreationMessage':
        case 'pollCreationMessageV2':
        case 'pollCreationMessageV3': return text(`Poll: ${part.name ?? ''}\n${(part.options ?? []).map((option) => `- ${option.optionName}`).join('\n')}`);
        default: return { ...base, type: 'unsupported' };
    }
}

export const statusName = (status) => STATUS[status] ?? null;
