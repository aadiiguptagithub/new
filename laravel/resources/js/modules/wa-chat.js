import { ApiError, api, pageUrl, requestKey, working } from './wa-api';
import { avatar, button, el, fileSize, formatText, icon, renderPhone } from './wa-dom';
import { field, setError, setHeaderZone, showProblem, validate } from './wa-forms';

const ZONE = 'Asia/Kolkata';
const DAY = 86400000;
const POLL = 5000;
const POLL_AFTER_ERROR = 15000;
const LEAD = { lead: 'Lead', undecided: 'Undecided', not_lead: 'Not a lead' };
const STATUS = { sending: ['clock', 'Sending'], sent: ['check', 'Sent'], delivered: ['ticks', 'Delivered'], read: ['ticks', 'Read'], failed: ['warning', 'Not sent'] };
const TYPES = { image: ['image', 'Photo'], video: ['play', 'Video'], document: ['file', 'Document'], voice: ['sound', 'Voice message'], location: ['pin', 'Location'], template: ['template', 'Template'] };
const PRIORITY = [['high', 'High'], ['medium', 'Medium'], ['low', 'Low']];

const dayKey = (date) => new Date(date).toLocaleDateString('en-CA', { timeZone: ZONE });
const clock = (date) => new Date(date).toLocaleTimeString('en-IN', { timeZone: ZONE, hour: 'numeric', minute: '2-digit' });
function dayLabel(date) {
    if (dayKey(date) === dayKey(Date.now())) return 'Today';
    if (dayKey(date) === dayKey(Date.now() - DAY)) return 'Yesterday';
    return new Date(date).toLocaleDateString('en-IN', { timeZone: ZONE, day: 'numeric', month: 'short', ...(dayKey(date).slice(0, 4) === dayKey(Date.now()).slice(0, 4) ? {} : { year: 'numeric' }) });
}

/** Changes only what differs, so a playing voice message or the scroll place is not lost. */
function place(parent, nodes) {
    const keep = new Set(nodes);
    for (const child of [...parent.children]) if (!keep.has(child)) child.remove();
    nodes.forEach((node, index) => { if (parent.children[index] !== node) parent.insertBefore(node, parent.children[index] ?? null); });
}

export function initializeChat(root, signal, notify) {
    const source = root.querySelector('[data-wa-chat-data]');
    if (!source) return;
    // solo: the page of one lead. It shows that chat only, without the list.
    // client: whose chat a list asked for. limited: the BOQ team and site visitors, who chat with their clients and decide nothing about the lead.
    const { channels, staff, stages, templates, plans, manages, leads, solo, client, limited } = JSON.parse(source.textContent);
    const find = (selector) => root.querySelector(selector);
    const inbox = find('[data-wa-inbox]');
    const list = find('[data-wa-chat-list]');
    const thread = find('[data-wa-messages]');
    const input = find('[data-wa-input]');
    const composer = find('[data-wa-composer]');
    const send = find('[data-wa-send]');
    const jump = find('[data-wa-jump]');
    const filters = find('[data-wa-chat-filters]');
    const info = find('[data-wa-info]');
    const attachmentBox = find('[data-wa-attachment]');
    const leadDialog = document.getElementById('wa-add-lead');
    const templateDialog = document.getElementById('wa-chat-templates');
    const headerZone = find('[data-wa-template-media] [data-wa-dropzone]');
    /** Unsent text by chat id. */
    const drafts = new Map();
    /** Messages on their way to the server, or lost on it, by chat id. */
    const outbox = new Map();
    const nodes = new Map();

    let items = [];
    let counts = { all: 0 };
    let more = false;
    let page = 1;
    let version = '';
    let current = null;
    let filter = 'all';
    let attachment = null;
    let noteForced = false;
    let writes = 0;
    let epoch = 0;
    let listTurn = 0;
    let openTurn = 0;
    let timer = 0;
    let infoShown = '';
    let chosenTemplate = null;
    let templateKey = '';
    let leadKey = '';
    let stopped = false;

    const url = (chat, rest = '') => `conversations/${chat}${rest}`;
    const mediaUrl = (id, download = false) => pageUrl(`media/${id}${download ? '?download=1' : ''}`);
    const compact = () => inbox.clientWidth < 1080;
    const single = () => inbox.clientWidth < 640;
    const onScreen = () => !document.hidden && !(single() && inbox.dataset.view === 'list');
    const nearEnd = () => thread.scrollHeight - thread.scrollTop - thread.clientHeight < 80;
    const toEnd = () => { thread.scrollTop = thread.scrollHeight; jump.hidden = true; };
    const windowLeft = (chat) => (chat.window_ends_at ? new Date(chat.window_ends_at) - Date.now() : 0);
    const isLinked = (chat) => chat.channel.type === 'qr';
    const waiting = (chat) => outbox.get(chat.public_id) ?? [];
    const query = (extra = {}) => {
        const values = { channel: find('[data-wa-channel]').value, filter, search: find('[data-wa-chat-search]').value.trim(), ...extra };
        return new URLSearchParams(Object.entries(values).filter(([, value]) => value !== '' && value !== null));
    };
    /** Why this chat cannot get a free reply right now, or null when it can. */
    const blocked = (chat) => {
        const { name, status, type } = chat.channel;
        if (!plans[type]) return { title: 'WhatsApp is not in your plan', text: 'You can read this chat and write notes.' };
        if (status === 'paused') return { title: `${name} is paused`, text: 'Resume it in Connections to send messages.' };
        if (status !== 'connected') return { title: `${name} is not connected`, text: status === 'connecting' ? 'Finish its setup in Connections to send messages.' : 'Reconnect it in Connections to send messages.' };
        // Only Meta's API closes a chat after 24 hours.
        if (!isLinked(chat) && windowLeft(chat) <= 0) return { title: 'The 24-hour window has closed', text: 'Send an approved template to start the chat again.', template: true };
        return null;
    };

    const tick = (status) => {
        const [name, label] = STATUS[status] ?? STATUS.sent;
        return el('span', { class: 'wa-tick', 'data-status': status }, icon(name), el('span', { class: 'sr-only' }, label));
    };

    function live(state, text) {
        const box = find('[data-wa-live]');
        if (box.dataset.state === state && box.textContent.trim() === text) return;
        box.dataset.state = state;
        box.querySelector('[role="status"]').textContent = text;
    }

    /* Chat list */

    function renderList() {
        for (const chip of filters.children) {
            chip.setAttribute('aria-pressed', String(chip.dataset.filter === filter));
            chip.querySelector('span').textContent = counts[chip.dataset.filter] ?? 0;
        }
        const focused = document.activeElement?.closest?.('.wa-chat')?.dataset.id;
        const rows = items.map(listItem);
        if (!rows.length) rows.push(el('li', { class: 'wa-list-none' }, counts.all ? 'No chats match this search and filter.' : limited ? 'No chats yet. The chats with your clients appear here.' : 'No chats yet. New messages to your numbers appear here.'));
        if (more) rows.push(el('li', { class: 'wa-list-more' }, button('Show more chats', { size: 'sm', 'data-wa-more': true })));
        list.replaceChildren(...rows);
        if (focused) list.querySelector(`[data-id="${focused}"]`)?.focus();
    }

    function listItem(chat) {
        const { last } = chat;
        const [typeIcon, typeName] = TYPES[last.type] ?? [];
        const active = chat.public_id === current?.public_id;
        const today = last.at && dayKey(last.at) === dayKey(Date.now());
        return el('li', {}, el('button', { type: 'button', class: 'wa-chat', 'data-id': chat.public_id, 'data-unread': chat.unread > 0, 'aria-current': active ? 'true' : null },
            avatar(chat.contact_name),
            el('span', { class: 'wa-chat-name' }, chat.contact_name),
            last.at ? el('time', { datetime: last.at }, today ? clock(last.at) : dayLabel(last.at)) : el('span'),
            el('span', { class: 'wa-chat-text' },
                last.direction === 'out' && last.status ? tick(last.status) : null,
                typeIcon ? icon(typeIcon) : null,
                el('span', {}, `${last.direction === 'note' ? 'Note: ' : ''}${formatText(last.text ?? '').textContent || typeName || ''}`)),
            chat.unread ? el('span', { class: 'wa-unread' }, String(chat.unread), el('span', { class: 'sr-only' }, ' unread')) : el('span'),
            el('span', { class: 'wa-chat-tags' },
                limited ? null : el('span', { 'data-tone': chat.lead_state }, chat.stage ? `Lead, ${chat.stage.name}` : LEAD[chat.lead_state]),
                limited ? null : el('span', {}, chat.assignee?.name ?? 'Unassigned'),
                channels.length > 1 ? el('span', {}, chat.channel.name) : null)));
    }

    /** A chat opened from another page may stand further down in the list. */
    const showActive = () => list.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' });

    /** Loads the first part of the list, or the next one. */
    async function loadList(next = false) {
        listTurn += 1;
        const mine = listTurn;
        list.setAttribute('aria-busy', 'true');
        try {
            const answer = await api('GET', `conversations?${query({ page: next ? page + 1 : 1 })}`, null, { signal });
            if (mine !== listTurn) return;
            const known = new Set(items.map((chat) => chat.public_id));
            page = next ? page + 1 : 1;
            items = next ? [...items, ...answer.items.filter((chat) => !known.has(chat.public_id))] : answer.items;
            ({ more, counts, version } = answer);
            renderList();
            live('live', 'Live');
        } catch (error) {
            if (error.name === 'AbortError' || mine !== listTurn) return;
            if (next) notify({ title: 'Could not load more chats', text: error.message, tone: 'error' });
            else {
                list.replaceChildren(el('li', { class: 'wa-list-none' }, el('p', {}, error.message), button('Try again', { size: 'sm', iconName: 'refresh', 'data-wa-reload': true })));
                live('off', 'Offline');
            }
        } finally {
            if (mine === listTurn) list.removeAttribute('aria-busy');
        }
    }

    /* Messages */

    function photo(id, label) {
        const view = el('button', { type: 'button', class: 'wa-msg-photo', 'aria-label': label ? `Open photo: ${label}` : 'Open photo' }, el('img', { src: mediaUrl(id), alt: '', loading: 'lazy' }));
        view.addEventListener('click', () => {
            const image = find('[data-wa-photo]');
            image.src = mediaUrl(id);
            image.alt = label || 'Photo from the chat';
            document.getElementById('wa-photo').showModal();
        });
        return view;
    }

    function fileNode(message) {
        const { file } = message;
        const box = (name, title, note, tag = 'div', attributes = {}) => el(tag, { class: 'wa-msg-file', ...attributes }, icon(name), el('span', {}, el('strong', {}, title), note ? el('span', { class: 'wa-hint' }, note) : null));
        if (file.state === 'pending') return box('clock', 'Getting the file', 'It appears here in a moment.');
        if (file.state === 'failed') {
            const node = box('warning', file.name || TYPES[message.type]?.[1] || 'File', file.problem || 'This file could not be saved. Open it in WhatsApp on your phone, or ask for it again.');
            if (!file.can_fetch) return node;
            const again = button('Fetch again', { size: 'sm', iconName: 'refresh' });
            again.addEventListener('click', () => void retrySaved(message.id, again, 'fetch'));
            return el('div', { class: 'wa-msg-failed-file' }, node, again);
        }
        const kind = (file.mime ?? '').split('/')[0];
        if (['image/jpeg', 'image/png', 'image/webp'].includes(file.mime)) return photo(message.id, message.text);
        if (file.mime === 'video/mp4') return el('video', { class: 'wa-msg-player', src: mediaUrl(message.id), controls: true, preload: 'metadata', 'aria-label': message.text || 'Video' });
        if (kind === 'audio' && file.mime !== 'audio/amr') return el('audio', { class: 'wa-msg-player', src: mediaUrl(message.id), controls: true, preload: 'none', 'aria-label': 'Voice message' });
        return box('file', file.name || 'Document', file.size ? `${file.size}, download` : 'Download', 'a', { href: mediaUrl(message.id, true), download: '' });
    }

    function placeNode({ place: at }) {
        return el('a', { class: 'wa-msg-file', href: `https://www.google.com/maps?q=${encodeURIComponent(`${at.latitude},${at.longitude}`)}`, target: '_blank', rel: 'noopener noreferrer' },
            icon('pin'), el('span', {}, el('strong', {}, at.name || 'Location'), el('span', { class: 'wa-hint' }, 'Open in Google Maps')));
    }

    function messageNode(message, first) {
        const note = message.direction === 'note';
        const node = el('div', { class: 'wa-msg', 'data-direction': message.direction, 'data-type': message.file && /^image\//.test(message.file.mime ?? '') && message.file.state === 'ready' ? 'image' : message.type, 'data-first': first, 'data-new': message.fresh });
        node.append(el('span', { class: 'sr-only' }, message.direction === 'in' ? `${current.contact_name}: ` : note ? '' : `${message.author}: `));
        if (note) node.append(el('span', { class: 'wa-msg-note' }, `Note from ${message.author}. Only your team can see this.`));
        if (message.type === 'template') node.append(el('span', { class: 'wa-msg-template' }, icon('template'), `Template ${message.template ?? ''}`));
        if (message.file) node.append(fileNode(message));
        if (message.local?.file) node.append(message.local.media ? el('span', { class: 'wa-msg-photo' }, el('img', { src: message.local.media, alt: '' }))
            : el('div', { class: 'wa-msg-file' }, icon('file'), el('span', {}, el('strong', {}, message.local.file.name), el('span', { class: 'wa-hint' }, fileSize(message.local.file.size)))));
        if (message.place) node.append(placeNode(message));
        if (message.text) {
            const text = el('span', { class: 'wa-msg-text' });
            text.append(formatText(message.text));
            node.append(text);
        }
        node.append(el('span', { class: 'wa-msg-meta' }, el('time', { datetime: message.at }, clock(message.at)), message.from_phone ? el('span', {}, 'from the phone') : null, message.direction === 'out' && message.status ? tick(message.status) : null));
        return node;
    }

    function failedNode(message) {
        const retry = message.can_retry || message.local ? button('Try again', { size: 'sm', iconName: 'refresh' }) : null;
        retry?.addEventListener('click', () => { if (message.local) void deliver(message.local); else void retrySaved(message.id, retry); });
        return el('div', { class: 'wa-msg-failed' }, el('span', {}, message.error || 'Message not sent'), retry);
    }

    /** Builds a node once and keeps it until what it shows changes. */
    function kept(key, state, make) {
        const sign = JSON.stringify(state);
        const old = nodes.get(key);
        if (old?.sign === sign) return old.node;
        const node = make();
        nodes.set(key, { sign, node });
        return node;
    }

    function renderThread({ end = false } = {}) {
        const stay = !end && !nearEnd();
        const top = thread.scrollTop;
        const shown = [];
        const used = new Set();
        const add = (key, state, make) => { used.add(key); shown.push(kept(key, state, make)); };
        const locals = waiting(current).map((local) => ({ id: local.key, direction: local.kind === 'note' ? 'note' : 'out', type: 'text', text: local.text, at: local.at, author: 'You', status: local.kind === 'note' ? null : local.status, error: local.error, local }));
        if (current.more) add('older', true, () => button('Show earlier messages', { size: 'sm', class: 'wa-btn wa-btn-outline wa-btn-sm wa-older', 'data-wa-older': true }));
        let previous = null;
        for (const message of [...current.messages, ...locals]) {
            const newDay = !previous || dayKey(previous.at) !== dayKey(message.at);
            if (newDay) add(`day-${dayKey(message.at)}`, dayLabel(message.at), () => el('p', { class: 'wa-day' }, dayLabel(message.at)));
            const first = newDay || previous.direction !== message.direction;
            const { local, ...state } = message;
            add(message.id, [state, first, local?.status], () => messageNode(message, first));
            if (message.status === 'failed' || local?.status === 'failed') add(`${message.id}-failed`, [message.error, message.can_retry], () => failedNode(message));
            previous = message;
        }
        for (const key of [...nodes.keys()]) if (!used.has(key)) nodes.delete(key);
        const grew = shown.length > thread.childElementCount;
        place(thread, shown);
        if (stay) { thread.scrollTop = top; if (grew) jump.hidden = false; } else toEnd();
    }

    function renderHead() {
        const number = channels.length > 1 ? `, ${current.channel.name}` : '';
        find('[data-wa-who]').replaceChildren(avatar(current.contact_name), el('div', {}, el('h2', {}, current.contact_name),
            el('p', {}, `${current.phone ?? (current.username ? `@${current.username}, no phone shared` : 'No phone shared')}${number}`)));
        const block = blocked(current);
        find('[data-wa-template-button]').hidden = isLinked(current) || Boolean(block && !block.template);
        find('[data-wa-decide]').hidden = limited || current.lead_state !== 'undecided';
    }

    function renderComposer() {
        const block = blocked(current);
        if (block && composer.dataset.mode === 'reply') {
            composer.dataset.mode = 'note';
            noteForced = true;
        } else if (!block && noteForced) {
            // Goes back to replying only when no note is half written, so a note is never sent to the contact.
            if (!input.value.trim()) composer.dataset.mode = 'reply';
            noteForced = false;
        }
        const note = composer.dataset.mode === 'note';
        const left = windowLeft(current);
        const hours = Math.floor(left / 3600000);
        const line = find('[data-wa-window]');
        find('[data-wa-closed]').hidden = !block;
        find('[data-wa-closed-title]').textContent = block?.title ?? '';
        find('[data-wa-closed-text]').textContent = block?.text ?? '';
        find('[data-wa-closed-template]').hidden = !block?.template;
        line.hidden = Boolean(block) || isLinked(current);
        line.dataset.tone = left < 7200000 ? 'warning' : '';
        line.textContent = `You can reply freely for ${hours ? `${hours} h ` : ''}${Math.max(0, Math.floor((left % 3600000) / 60000))} min more.`;
        for (const mode of composer.querySelectorAll('[data-wa-mode]')) {
            mode.setAttribute('aria-pressed', String(mode.dataset.waMode === composer.dataset.mode));
            mode.disabled = Boolean(block) && mode.dataset.waMode === 'reply';
        }
        input.placeholder = note ? 'Write a note for your team' : 'Type a message';
        find('[data-wa-attach]').disabled = note;
        find('[popovertarget="wa-quick"]').disabled = note;
        send.setAttribute('aria-label', note ? 'Save note' : 'Send message');
        send.disabled = !input.value.trim() && !(attachment && !note);
        attachmentBox.hidden = !attachment || note;
    }

    /* Contact details */

    function choose(id, label, options, value, field) {
        const select = el('select', { id }, options.map(([key, text]) => el('option', { value: key, selected: key === value }, text)));
        select.addEventListener('change', () => { void change({ [field]: select.value || null }, select); });
        return el('div', { class: 'wa-field' }, el('label', { for: id }, label), select);
    }

    function renderInfo() {
        if (limited) return;
        const chat = current;
        const sign = JSON.stringify([chat.public_id, chat.contact_name, chat.phone, chat.lead_state, chat.stage, chat.priority, chat.assignee, chat.lead, chat.lead_won, chat.opted_out, chat.photos]);
        if (sign === infoShown) return;
        infoShown = sign;
        const focused = info.contains(document.activeElement) ? document.activeElement.id : '';
        const optOut = el('input', { type: 'checkbox', role: 'switch', id: 'wa-info-opt', checked: chat.opted_out });
        optOut.addEventListener('change', () => { void change({ opted_out: optOut.checked }, optOut); });
        const facts = { Requirement: chat.lead?.requirement, City: chat.lead?.city, Email: chat.lead?.email, Number: chat.channel.name };
        // Someone who left the team keeps their chats until another person takes over.
        const owners = [['', 'Unassigned'], ...staff.map((person) => [person.public_id, person.name])];
        if (chat.assignee && !owners.some(([key]) => key === chat.assignee.public_id)) owners.push([chat.assignee.public_id, chat.assignee.name]);
        info.replaceChildren(
            el('header', {}, el('h2', {}, 'Contact details'), button('Close contact details', { variant: 'ghost', iconName: 'close', iconOnly: true, 'data-wa-info-close': true })),
            el('div', { class: 'wa-info-who' }, avatar(chat.contact_name, 'lg'), el('strong', {}, chat.contact_name),
                el('span', { class: 'wa-hint' }, chat.phone ?? (chat.username ? `@${chat.username}` : 'No phone shared')),
                el('span', { class: 'wa-status', 'data-tone': chat.opted_out ? 'danger' : 'success' }, icon(chat.opted_out ? 'ban' : 'check'), chat.opted_out ? 'Opted out of marketing' : 'Accepts marketing')),
            el('section', { class: 'wa-info-section' },
                el('div', { class: 'wa-inline' }, el('span', { class: 'wa-tag' }, LEAD[chat.lead_state]),
                    chat.lead_state === 'lead' ? button('Not a lead', { size: 'sm', 'data-wa-not-lead': true }) : button('Add as lead', { size: 'sm', iconName: 'add', 'data-dialog-open': 'wa-add-lead' }),
                    // Somebody whose work was won is a client. New work of theirs is a lead of its own.
                    chat.lead_won ? button('New enquiry', { size: 'sm', iconName: 'add', 'data-dialog-open': 'wa-add-lead' }) : null,
                    chat.lead ? el('a', { class: 'wa-btn wa-btn-outline wa-btn-sm', href: `${leads}/${chat.lead.reference}` }, icon('external'), 'Open lead') : null),
                chat.stage ? choose('wa-info-stage', 'Lead stage', stages.map((stage) => [stage.public_id, stage.name]), chat.stage.public_id, 'stage') : null,
                choose('wa-info-priority', 'Priority', PRIORITY, chat.priority, 'priority'),
                choose('wa-info-owner', 'Assigned to', owners, chat.assignee?.public_id ?? '', 'assignee')),
            el('section', { class: 'wa-info-section' }, el('dl', {}, Object.entries(facts).filter(([name, value]) => value || name === 'Number').map(([name, value]) => el('div', {}, el('dt', {}, name), el('dd', {}, value))))),
            ...(chat.photos.length ? [el('section', { class: 'wa-info-section' }, el('h3', {}, 'Photos'), el('div', { class: 'wa-media' }, chat.photos.map((id) => photo(id, ''))))] : []),
            el('section', { class: 'wa-info-section' }, el('label', { class: 'wa-switch', for: 'wa-info-opt' }, el('span', {}, el('strong', {}, 'Opted out'), el('span', { class: 'wa-hint' }, 'Leave out of campaigns')), optOut)));
        if (focused) document.getElementById(focused)?.focus();
    }

    function showInfo(shown, focus = true) {
        inbox.dataset.info = shown ? 'open' : 'closed';
        find('[data-wa-info-toggle]').setAttribute('aria-expanded', String(shown));
        if (focus) (shown ? find('[data-wa-info-close]') : find('[data-wa-info-toggle]'))?.focus();
    }

    /* State from the server */

    /** Takes the newest state of the open chat. Earlier messages that were loaded before stay. */
    function take(chat, options = {}) {
        if (current?.public_id === chat.public_id) {
            const first = chat.messages[0]?.id;
            const at = current.messages.findIndex((message) => message.id === first);
            const known = new Set(current.messages.map((message) => message.id));
            for (const message of chat.messages) if (!known.has(message.id)) message.fresh = true;
            // The end of the old list has to meet the new one. Otherwise something in between would be missing.
            current = at > 0 ? { ...chat, messages: [...current.messages.slice(0, at), ...chat.messages], more: current.more } : chat;
            renderHead();
            renderThread(options);
            renderComposer();
            renderInfo();
            if (chat.unread && onScreen()) void markRead();
        }
        const index = items.findIndex((item) => item.public_id === chat.public_id);
        if (index >= 0) {
            items[index] = { ...items[index], ...chat, messages: undefined };
            items.sort((a, b) => new Date(b.last.at ?? 0) - new Date(a.last.at ?? 0));
        }
        renderList();
    }

    async function markRead() {
        const chat = current;
        chat.unread = 0;
        const item = items.find((entry) => entry.public_id === chat.public_id);
        if (item?.unread) { item.unread = 0; counts.unread = Math.max(0, counts.unread - 1); }
        renderList();
        try {
            await api('POST', url(chat.public_id, '/read'), null, { signal });
        } catch {
            // The next feed answer shows it as unread again.
        }
    }

    /** Runs one change on the server. The feed is ignored meanwhile, so old state never overwrites the new one. */
    async function write(task) {
        writes += 1;
        epoch += 1;
        try {
            return await task();
        } finally {
            writes -= 1;
            epoch += 1;
            plan(400);
        }
    }

    async function change(fields, control = null) {
        const chat = current;
        control?.setAttribute('aria-busy', 'true');
        try {
            const { data } = await write(() => api('PATCH', url(chat.public_id), fields));
            take(data);
            return true;
        } catch (error) {
            notify({ title: 'Not saved', text: Object.values(error.errors ?? {})[0]?.[0] ?? error.message, tone: 'error' });
            // Puts the real value back into the field.
            infoShown = '';
            if (current === chat) renderInfo();
            return false;
        } finally {
            control?.removeAttribute('aria-busy');
        }
    }

    function plan(delay) {
        clearTimeout(timer);
        if (!stopped && !signal.aborted) timer = setTimeout(() => { void poll(); }, delay);
    }

    async function poll() {
        if (document.hidden || writes || !version) { plan(POLL); return; }
        const mine = epoch;
        const turn = listTurn;
        const chat = current?.public_id ?? null;
        try {
            const answer = await api('GET', `conversations/feed?${query({ version, chat })}`, null, { signal });
            live('live', 'Live');
            // The person did something meanwhile: this answer is about an older state.
            if (mine !== epoch || turn !== listTurn) { plan(400); return; }
            if (answer.changed) {
                const fresh = new Set(answer.items.map((item) => item.public_id));
                items = page > 1 ? [...answer.items, ...items.filter((item) => !fresh.has(item.public_id))] : answer.items;
                if (page === 1) more = answer.more;
                ({ counts, version } = answer);
                if (answer.chat && answer.chat.public_id === current?.public_id) take(answer.chat);
                else renderList();
            } else if (current) renderComposer();
            plan(POLL);
        } catch (error) {
            if (error.name === 'AbortError') return;
            if (error.status === 401 || error.status === 419) {
                stopped = true;
                live('off', 'Signed out');
                notify({ title: 'Chats stopped updating', text: error.message, tone: 'error' });
                return;
            }
            if (error.status === 404 && chat && chat === current?.public_id) {
                closeChat();
                notify({ title: 'This chat is no longer shared with you', tone: 'error' });
                plan(400);
                return;
            }
            live('off', 'Reconnecting');
            plan(POLL_AFTER_ERROR);
        }
    }

    /* Opening a chat */

    function keepDraft() {
        // The mode is kept with the text, so a private note never comes back as a reply.
        if (current) drafts.set(current.public_id, { text: input.value, mode: composer.dataset.mode, forced: noteForced, file: attachment });
    }

    function closeChat() {
        keepDraft();
        current = null;
        infoShown = '';
        delete inbox.dataset.chat;
        showInfo(false, false);
        if (solo) return;
        inbox.dataset.view = 'list';
        history.replaceState(history.state, '', pageUrl('chats'));
        renderList();
    }

    async function open(id, { focus = false } = {}) {
        openTurn += 1;
        const mine = openTurn;
        thread.setAttribute('aria-busy', 'true');
        let data;
        try {
            ({ data } = await api('GET', url(id), null, { signal }));
        } catch (error) {
            if (error.name !== 'AbortError' && mine === openTurn) {
                notify({ title: 'Could not open this chat', text: error.status === 404 ? 'It was deleted, or its number is not shared with you.' : error.message, tone: 'error' });
                if (!current && !solo) inbox.dataset.view = 'list';
            }
            return;
        } finally {
            if (mine === openTurn) thread.removeAttribute('aria-busy');
        }
        if (mine !== openTurn) return;
        keepDraft();
        const first = !current;
        const draft = drafts.get(id) ?? { text: '', mode: 'reply', forced: false, file: null };
        current = data;
        nodes.clear();
        inbox.dataset.chat = id;
        inbox.dataset.view = 'thread';
        composer.dataset.mode = draft.mode;
        noteForced = draft.forced;
        input.value = draft.text;
        setAttachment(draft.file);
        renderHead();
        renderInfo();
        if (first && !compact() && !solo && !limited) showInfo(true, false);
        renderThread({ end: true });
        renderList();
        if (first) showActive();
        if (!solo) history.replaceState(history.state, '', `${pageUrl('chats')}?chat=${id}`);
        if (current.unread && onScreen()) void markRead();
        if (focus && single()) thread.focus();
        else if (focus) input.focus();
    }

    /** Opens the chat of a lead nobody wrote to yet. The first message is then a template. */
    async function startChat(control) {
        await working(control, 'Opening…', async () => {
            try {
                const { chat } = await api('POST', `conversations/lead/${(solo ?? client).lead}`, null, { signal });
                await open(chat, { focus: true });
            } catch (error) {
                if (error.name !== 'AbortError') notify({ title: 'Chat not opened', text: error.message, tone: 'error' });
            }
        });
    }

    async function loadOlder(control) {
        const chat = current;
        await working(control, 'Loading…', async () => {
            try {
                const { data } = await api('GET', `${url(chat.public_id)}?before=${chat.messages[0].id}`, null, { signal });
                if (current?.public_id !== chat.public_id) return;
                const height = thread.scrollHeight - thread.scrollTop;
                current.messages = [...data.messages, ...current.messages];
                current.more = data.more;
                renderThread();
                // The message being read stays where it was.
                thread.scrollTop = thread.scrollHeight - height;
            } catch (error) {
                if (error.name !== 'AbortError') notify({ title: 'Could not load earlier messages', text: error.message, tone: 'error' });
            }
        });
    }

    /* Sending */

    function setAttachment(value) {
        attachment = value;
        attachmentBox.replaceChildren(...(value ? [value.media ? el('img', { src: value.media, alt: '' }) : icon('file'),
            el('div', {}, value.file.name, el('span', { class: 'wa-hint' }, fileSize(value.file.size))),
            button('Remove attachment', { variant: 'ghost', iconName: 'close', iconOnly: true, 'data-wa-attachment-remove': true })] : []));
        renderComposer();
    }

    async function deliver(local) {
        const redraw = (options) => { if (current?.public_id === local.chat) renderThread(options); };
        local.status = 'sending';
        local.error = null;
        redraw({ end: true });
        const data = new FormData();
        data.append('kind', local.kind);
        if (local.text) data.append('text', local.text);
        if (local.file) data.append('file', local.file);
        // The same key on a second try, so a message that did arrive is not sent twice.
        data.append('request_key', local.key);
        const drop = () => outbox.set(local.chat, (outbox.get(local.chat) ?? []).filter((item) => item !== local));
        try {
            const answer = await write(() => api('POST', url(local.chat, '/messages'), data));
            drop();
            take(answer.data, { end: true });
        } catch (error) {
            if (!(error instanceof ApiError)) throw error;
            if (error.status === 0 || error.status >= 500 || error.status === 429) {
                local.status = 'failed';
                local.error = error.message;
                redraw();
                return;
            }
            // The server refused it, so the text goes back to where it can be changed.
            drop();
            redraw();
            if (current?.public_id === local.chat) {
                if (!input.value.trim()) input.value = local.text;
                if (local.file && !attachment) setAttachment({ file: local.file, media: local.media });
                renderComposer();
            } else drafts.set(local.chat, { text: local.text, mode: local.kind, forced: false, file: local.file ? { file: local.file, media: local.media } : null });
            notify({ title: local.kind === 'note' ? 'Note not saved' : 'Message not sent', text: Object.values(error.errors)[0]?.[0] ?? error.message, tone: 'error' });
        }
    }

    /** Sends a message once more ('retry'), or asks WhatsApp again for a file that did not arrive ('fetch'). */
    async function retrySaved(id, control, action = 'retry') {
        const chat = current;
        const sending = action === 'retry';
        await working(control, sending ? 'Sending…' : 'Fetching…', async () => {
            try {
                take((await write(() => api('POST', url(chat.public_id, `/messages/${id}/${action}`)))).data);
                thread.focus();
            } catch (error) {
                notify({ title: sending ? 'Message not sent' : 'File not fetched', text: error.message, tone: 'error' });
            }
        });
    }

    function submit() {
        if (!current) return;
        const note = composer.dataset.mode === 'note';
        if (!note && blocked(current)) { renderComposer(); return; }
        const text = input.value.trim();
        const file = note ? null : attachment;
        if (!text && !file) return;
        if (file && text.length > 1024) { notify({ title: 'Text is too long for a file', text: 'Text sent with a file can have up to 1,024 characters.', tone: 'error' }); return; }
        const local = { chat: current.public_id, kind: note ? 'note' : 'reply', text, file: file?.file ?? null, media: file?.media ?? null, key: requestKey(), at: new Date().toISOString(), status: 'sending', error: null };
        outbox.set(local.chat, [...waiting(current), local]);
        input.value = '';
        if (file) setAttachment(null);
        else renderComposer();
        input.focus();
        void deliver(local);
    }

    function takeFile(file) {
        if (!file || !current || composer.dataset.mode === 'note') return;
        const allowed = /\.(jpe?g|png|pdf|xlsx|docx)$/i.test(file.name);
        if (!allowed || file.size > 5 * 1048576 || file.size === 0) {
            notify({ title: 'File not attached', text: allowed ? 'Choose a file up to 5 MB that is not empty.' : 'Choose a JPG, PNG, PDF, Excel or Word file.', tone: 'error' });
            return;
        }
        if (!file.type.startsWith('image/')) { setAttachment({ file, media: null }); input.focus(); return; }
        const chat = current.public_id;
        // The content policy blocks blob: images, so the preview uses a data: address.
        const reader = new FileReader();
        reader.addEventListener('load', () => {
            if (chat !== current?.public_id) return;
            setAttachment({ file, media: reader.result });
            input.focus();
        });
        reader.readAsDataURL(file);
    }

    function type(text) {
        const room = input.maxLength - input.value.length + (input.selectionEnd - input.selectionStart);
        if (text.length > room) { notify({ title: 'Message is full', text: 'A message can have up to 4,096 characters. Shorten it first.', tone: 'error' }); return; }
        input.setRangeText(text, input.selectionStart, input.selectionEnd, 'end');
        input.focus();
        renderComposer();
    }

    /* Templates */

    const templateValues = () => Object.fromEntries([...find('[data-wa-template-values]').querySelectorAll('input')].map((item) => [item.dataset.variable, item.value.trim()]));

    function showTemplates() {
        chosenTemplate = null;
        const account = channels.find((channel) => channel.public_id === current.channel.public_id)?.waba_id;
        const usable = templates.filter((template) => template.waba_id === account);
        const box = find('[data-wa-template-list]');
        box.hidden = false;
        find('[data-wa-template-fill]').hidden = true;
        box.replaceChildren(...usable.map((template) => {
            const stopped = template.category === 'marketing' && current.opted_out;
            const item = el('button', { type: 'button', class: 'wa-method', disabled: stopped }, el('span', { class: 'wa-number-icon' }, icon('template')),
                el('span', {}, el('strong', {}, template.name), el('span', {}, stopped ? 'This contact opted out of marketing messages.' : template.body)), stopped ? null : icon('forward'));
            item.addEventListener('click', () => fillTemplate(template));
            return item;
        }));
        if (!usable.length) {
            box.replaceChildren(el('p', { class: 'wa-list-none' }, 'This number has no approved template yet.', manages ? el('br') : null, manages ? el('a', { href: pageUrl('templates') }, 'Go to Templates') : null));
        }
    }

    function previewTemplate() {
        if (!chosenTemplate) return;
        const image = headerZone.querySelector('[data-wa-drop-image]');
        renderPhone(templateDialog.querySelector('[data-wa-phone-screen]'), { ...chosenTemplate, headerText: chosenTemplate.header_text, image: image.hidden || chosenTemplate.header !== 'image' ? '' : image.src, samples: templateValues() });
    }

    function fillTemplate(template) {
        chosenTemplate = template;
        templateKey = requestKey();
        const box = find('[data-wa-template-values]');
        box.replaceChildren(...template.variables.map((at) => field(`wa-chat-var-${at}`, `Text for {{${at}}}`,
            { name: `values.${at}`, maxlength: 500, 'data-variable': at, 'data-wa-rule': 'required', placeholder: template.samples[at] ? `Such as ${template.samples[at]}` : null })));
        box.hidden = template.variables.length === 0;
        const media = ['image', 'video', 'document'].includes(template.header);
        find('[data-wa-template-media]').hidden = !media;
        headerZone.waClear();
        setHeaderZone(headerZone, media ? template.header : '', template.header_file ?? '');
        find('[data-wa-template-list]').hidden = true;
        find('[data-wa-template-fill]').hidden = false;
        previewTemplate();
        (box.querySelector('input') ?? find('[data-wa-template-send]')).focus();
    }

    async function sendTemplate(control) {
        const template = chosenTemplate;
        const chat = current;
        const media = ['image', 'video', 'document'].includes(template.header);
        if (!validate(find('[data-wa-template-values]'))) return;
        if (media && !template.header_file && !headerZone.waFile) {
            headerZone.querySelector('[data-wa-drop-error]').textContent = 'Add the file for the header of this template.';
            headerZone.querySelector('input').focus();
            return;
        }
        const data = new FormData();
        data.append('template', template.public_id);
        data.append('request_key', templateKey);
        for (const [at, value] of Object.entries(templateValues())) data.append(`values[${at}]`, value);
        if (media && headerZone.waFile) data.append('file', headerZone.waFile);
        await working(control, 'Sending…', async () => {
            try {
                const answer = await write(() => api('POST', url(chat.public_id, '/template'), data));
                templateDialog.close();
                take(answer.data, { end: true });
            } catch (error) {
                showProblem(templateDialog, error, notify, 'Template not sent');
            }
        });
    }

    async function saveLead(control) {
        const chat = current;
        const get = (name) => leadDialog.querySelector(`[name="${name}"]`).value.trim();
        await working(control, 'Adding…', async () => {
            try {
                const { data } = await write(() => api('POST', url(chat.public_id, '/lead'), { name: get('name'), phone: get('phone') || null, requirement: get('requirement') || null, assignee: get('assignee') || null, request_key: leadKey }));
                leadDialog.close();
                take(data);
                notify({ title: 'Lead added', text: `${data.contact_name} is in your leads now.` });
            } catch (error) {
                showProblem(leadDialog, error, notify, 'Lead not added');
            }
        });
    }

    root.addEventListener('click', (event) => {
        const on = (selector) => event.target.closest(selector);
        const row = on('.wa-chat');
        if (row) void open(row.dataset.id, { focus: true });
        const chip = on('[data-wa-chat-filters] button');
        if (chip) { filter = chip.dataset.filter; renderList(); void loadList(); }
        if (on('[data-wa-reload]')) void loadList();
        const start = on('[data-wa-start]');
        if (start) void startChat(start);
        const next = on('[data-wa-more]');
        if (next) void working(next, 'Loading…', () => loadList(true));
        if (!current) return;
        const older = on('[data-wa-older]');
        if (older) void loadOlder(older);
        if (on('[data-wa-to-list]')) { inbox.dataset.view = 'list'; list.querySelector('[aria-current]')?.focus(); }
        if (on('[data-wa-info-toggle]')) showInfo(inbox.dataset.info !== 'open');
        if (on('[data-wa-info-close]')) showInfo(false);
        if (on('[data-wa-send]')) submit();
        if (on('[data-wa-jump]')) { toEnd(); thread.focus(); }
        if (on('[data-wa-attach]')) find('[data-wa-file]').click();
        if (on('[data-wa-attachment-remove]')) { setAttachment(null); input.focus(); }
        const mode = on('[data-wa-mode]');
        if (mode) { composer.dataset.mode = mode.dataset.waMode; noteForced = false; renderComposer(); input.focus(); }
        const picked = on('[data-wa-emoji] button, [data-wa-quick] button');
        if (picked) type(picked.textContent);
        const notLead = on('[data-wa-not-lead]');
        if (notLead) {
            void working(notLead, '', async () => {
                if (await change({ not_lead: true })) notify({ title: 'Marked as not a lead', text: 'The chat stays here. You can add it as a lead later.' });
            });
        }
        if (on('[data-dialog-open="wa-chat-templates"]')) showTemplates();
        if (on('[data-wa-template-back]')) showTemplates();
        const sendButton = on('[data-wa-template-send]');
        if (sendButton) void sendTemplate(sendButton);
        if (on('[data-dialog-open="wa-add-lead"]')) {
            leadKey = requestKey();
            const values = { name: /^[+@]/.test(current.contact_name) ? '' : current.contact_name, phone: current.phone ?? '', requirement: '', assignee: current.assignee?.public_id ?? '' };
            for (const [name, value] of Object.entries(values)) {
                const control = leadDialog.querySelector(`[name="${name}"]`);
                control.value = value;
                setError(control, '');
            }
        }
        const save = on('[data-wa-save-lead]');
        if (save && validate(leadDialog)) void saveLead(save);
    }, { signal });

    templateDialog.addEventListener('input', previewTemplate, { signal });
    templateDialog.addEventListener('wa:file', previewTemplate, { signal });
    input.addEventListener('input', () => { if (current) renderComposer(); }, { signal });
    input.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return;
        event.preventDefault();
        submit();
    }, { signal });
    input.addEventListener('paste', (event) => {
        if (event.clipboardData.files.length) { event.preventDefault(); takeFile(event.clipboardData.files[0]); }
    }, { signal });
    find('[data-wa-file]').addEventListener('change', (event) => { takeFile(event.target.files[0]); event.target.value = ''; }, { signal });
    thread.addEventListener('dragover', (event) => { event.preventDefault(); thread.dataset.over = ''; }, { signal });
    thread.addEventListener('dragleave', () => { delete thread.dataset.over; }, { signal });
    thread.addEventListener('drop', (event) => { event.preventDefault(); delete thread.dataset.over; takeFile(event.dataTransfer.files[0]); }, { signal });
    thread.addEventListener('scroll', () => { jump.hidden = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 200; }, { signal, passive: true });
    let typing = 0;
    find('[data-wa-chat-search]').addEventListener('input', () => { clearTimeout(typing); typing = setTimeout(() => { void loadList(); }, 300); }, { signal });
    find('[data-wa-channel]').addEventListener('change', () => { void loadList(); }, { signal });
    info.addEventListener('keydown', (event) => { if (event.key === 'Escape' && compact()) showInfo(false); }, { signal });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) return;
        plan(100);
        if (current?.unread && onScreen()) void markRead();
    }, { signal });
    signal.addEventListener('abort', () => { clearTimeout(timer); clearTimeout(typing); }, { once: true });

    const asked = new URLSearchParams(location.search);
    const wanted = (solo ?? client)?.chat ?? asked.get('chat');
    if (!solo && [...filters.children].some((chip) => chip.dataset.filter === asked.get('filter'))) filter = asked.get('filter');
    void loadList().then(() => { showActive(); plan(POLL); });
    if (wanted) void open(wanted);
}
