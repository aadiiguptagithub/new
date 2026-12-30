import { icon } from './wa-dom';

function nextUuid() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = Math.trunc(Math.random() * 16);
        const v = c === 'x' ? r : (r & 0x3) | 0x8;
        return v.toString(16);
    });
}

function sentTicks() {
    const ticks = document.createElement('span');
    ticks.className = 'sc-ticks';
    ticks.setAttribute('aria-hidden', 'true');
    ticks.append(icon('ticks'));
    return ticks;
}

function buildAttachment(attachment) {
    const link = document.createElement('a');
    link.className = attachment.image ? 'sc-file' : 'sc-file is-doc';
    link.href = String(attachment.url);
    if (attachment.image) {
        link.target = '_blank';
        link.rel = 'noopener';
        link.setAttribute('aria-label', `Open ${attachment.name}`);
        const image = document.createElement('img');
        image.src = String(attachment.url);
        image.alt = String(attachment.name);
        link.append(image);
    } else {
        link.setAttribute('download', '');
        const name = document.createElement('span');
        name.textContent = String(attachment.name);
        const size = document.createElement('small');
        size.textContent = String(attachment.size || '');
        link.append(name, size);
    }
    return link;
}

function buildMessageItem(message, isWorkspace, companyLabel) {
    const isMine = isWorkspace ? !message.from_support : Boolean(message.from_support);
    const li = document.createElement('li');
    li.className = `sc-msg ${isMine ? 'is-mine' : 'is-theirs'}`;
    li.dataset.messageId = String(message.id);

    const bubble = document.createElement('div');
    bubble.className = 'sc-bubble';

    const sender = document.createElement('span');
    sender.className = 'sc-sender';
    const actorName = message.sender_name || (message.from_support ? 'Platform support' : (companyLabel || 'Customer workspace'));
    sender.textContent = isMine
        ? `You · ${actorName}`
        : (message.from_support ? `Platform Support · ${actorName}` : `${companyLabel || 'Studio'} · ${actorName}`);

    const text = document.createElement('p');
    text.className = 'sc-text';
    text.textContent = String(message.body ?? '');

    const file = message.attachment ? buildAttachment(message.attachment) : null;

    const meta = document.createElement('div');
    meta.className = 'sc-meta';
    const time = document.createElement('time');
    if (message.created_at) time.setAttribute('datetime', String(message.created_at));
    time.textContent = String(message.time_label || message.created_at || 'Just now');
    meta.append(time);

    if (isMine) {
        meta.append(sentTicks());
    }

    bubble.append(sender);
    if (file) bubble.append(file);
    if (text.textContent !== '') bubble.append(text);
    bubble.append(meta);
    li.append(bubble);
    return li;
}

export function initializeSupportUpdates(signal) {
    const root = document.querySelector('[data-support-updates]');
    if (!root || root.dataset.supportBound === '1') return;
    root.dataset.supportBound = '1';

    const isWorkspace = root.dataset.supportPanel === 'workspace';
    const scrollBox = root.querySelector('[data-support-scroll]');
    const msgList = root.querySelector('[data-support-msg-list]');
    const unreadEl = root.querySelector('[data-support-unread]');
    const readInput = root.querySelector('[data-support-read-input]');
    const replyForm = root.querySelector('[data-support-reply-form]');
    const threadId = root.dataset.supportThreadId || '';
    const activeLink = threadId ? document.querySelector(`[data-thread-public-id="${CSS.escape(threadId)}"]`) : null;
    const companyChip = activeLink?.querySelector('.sc-company-chip')?.textContent?.trim() || '';

    const scrollToBottom = () => {
        if (scrollBox) {
            scrollBox.scrollTop = scrollBox.scrollHeight;
        }
    };

    scrollToBottom();

    const acknowledgeRead = async (messageId) => {
        const readUrl = root.dataset.supportRead;
        const csrf = root.dataset.supportCsrf;
        if (!readUrl || !csrf || !messageId || Number(messageId) <= 0) return;
        try {
            const res = await fetch(readUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ message: Number(messageId) }),
                signal: AbortSignal.timeout(5000),
            });
            if (res.ok) {
                if (unreadEl) unreadEl.textContent = '0 unread';
                activeLink?.querySelector('[data-thread-unread]')?.remove();
            }
        } catch {
            // Non-blocking read receipt sync.
        }
    };

    const appendMessageIfNew = (message) => {
        if (!msgList || !message?.id) return false;
        if (msgList.querySelector(`[data-message-id="${CSS.escape(String(message.id))}"]`)) {
            return false;
        }
        msgList.append(buildMessageItem(message, isWorkspace, companyChip));
        const nextLast = Math.max(Number(root.dataset.supportLast || '0'), Number(message.id));
        root.dataset.supportLast = String(nextLast);
        if (readInput) readInput.value = String(nextLast);

        const snippetEl = activeLink?.querySelector('.sc-thread-snippet');
        if (snippetEl) {
            const isMine = isWorkspace ? !message.from_support : Boolean(message.from_support);
            const prefix = isMine ? 'You: ' : (isWorkspace ? 'Support: ' : 'Client: ');
            const raw = String(message.body || message.attachment?.name || '').replace(/\s+/g, ' ').trim();
            snippetEl.textContent = prefix + (raw.length > 56 ? `${raw.slice(0, 53)}...` : raw);
            if (isMine) snippetEl.prepend(sentTicks());
        }
        return true;
    };

    if (unreadEl && Number.parseInt(unreadEl.textContent || '0', 10) > 0 && Number(root.dataset.supportLast || '0') > 0 && !document.hidden) {
        const ackTimer = setTimeout(() => {
            if (!document.hidden && root.isConnected) {
                void acknowledgeRead(Number(root.dataset.supportLast || '0'));
            }
        }, 1200);
        signal?.addEventListener('abort', () => clearTimeout(ackTimer), { once: true });
    }

    if (replyForm) {
        const textarea = replyForm.querySelector('textarea[name="body"]');
        const keyInput = replyForm.querySelector('input[name="request_key"]');
        const submitBtn = replyForm.querySelector('button[type="submit"]');
        const fileInput = replyForm.querySelector('[data-support-file]');
        const fileChip = replyForm.querySelector('[data-support-file-chip]');
        const errorEl = replyForm.querySelector('[data-support-error]');
        const maxFileBytes = 5 * 1024 * 1024;
        let isSubmitting = false;

        const showError = (message) => {
            if (!errorEl) return;
            errorEl.textContent = message;
            errorEl.hidden = message === '';
        };
        const syncFile = () => {
            const file = fileInput?.files?.[0];
            if (file && file.size > maxFileBytes) {
                fileInput.value = '';
                showError('The file must be 5 MB or smaller.');
            } else if (file) {
                showError('');
            }
            const chosen = fileInput?.files?.[0];
            if (!fileChip) return;
            fileChip.hidden = !chosen;
            const nameEl = fileChip.querySelector('[data-support-file-name]');
            if (nameEl) nameEl.textContent = chosen ? chosen.name : '';
        };
        fileInput?.addEventListener('change', syncFile, { signal });
        fileChip?.querySelector('[data-support-file-clear]')?.addEventListener('click', () => {
            fileInput.value = '';
            syncFile();
            textarea?.focus();
        }, { signal });
        // A copied screenshot can be pasted straight into the message box.
        textarea?.addEventListener('paste', (event) => {
            const pasted = [...(event.clipboardData?.files ?? [])].find((file) => /^image\/(png|jpeg|webp)$/.test(file.type));
            if (!pasted || !fileInput) return;
            event.preventDefault();
            const transfer = new DataTransfer();
            transfer.items.add(pasted);
            fileInput.files = transfer.files;
            syncFile();
        }, { signal });

        textarea?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                if (!isSubmitting && (textarea.value.trim() !== '' || fileInput?.files?.length)) {
                    replyForm.requestSubmit();
                }
            }
        }, { signal });

        replyForm.addEventListener('submit', async (event) => {
            if (isSubmitting) {
                event.preventDefault();
                return;
            }
            if (!textarea || !keyInput) return;
            const body = textarea.value.trim();
            if (body === '' && !fileInput?.files?.length) {
                event.preventDefault();
                showError('Type a message or attach a file.');
                return;
            }
            const csrf = root.dataset.supportCsrf || replyForm.querySelector('input[name="_token"]')?.value || '';
            if (!csrf) return;

            event.preventDefault();
            isSubmitting = true;
            const originalLabel = submitBtn?.textContent || 'Send reply';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Sending…';
            }
            textarea.readOnly = true;
            showError('');
            const payloadForm = new FormData();
            payloadForm.set('body', body);
            payloadForm.set('request_key', keyInput.value);
            if (fileInput?.files?.length) payloadForm.set('attachment', fileInput.files[0]);

            try {
                const res = await fetch(replyForm.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: payloadForm,
                });

                if (res.status === 409) {
                    location.reload();
                    return;
                }
                if (res.status === 422 || res.status === 413) {
                    const problem = await res.json().catch(() => null);
                    showError(Object.values(problem?.errors ?? {}).flat()[0] || problem?.message || 'This message could not be sent.');
                    return;
                }
                if (!res.ok) {
                    replyForm.submit();
                    return;
                }

                const payload = await res.json();
                if (payload?.message) {
                    appendMessageIfNew(payload.message);
                    scrollToBottom();
                }
                if (typeof payload?.revision === 'number') {
                    root.querySelectorAll('[data-support-revision-input]').forEach((input) => {
                        input.value = String(payload.revision);
                    });
                }
                textarea.value = '';
                if (fileInput) {
                    fileInput.value = '';
                    syncFile();
                }
                keyInput.value = nextUuid();
                document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
            } catch {
                replyForm.submit();
                return;
            } finally {
                isSubmitting = false;
                textarea.readOnly = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = originalLabel;
                }
                textarea.focus();
            }
        }, { signal });
    }

    let pending = false;
    const poll = async () => {
        if (document.hidden || pending || !root.isConnected) return;
        pending = true;
        try {
            const url = new URL(root.dataset.supportUpdates, location.origin);
            url.searchParams.set('after', root.dataset.supportLast || '0');
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: AbortSignal.timeout(5000),
            });
            if (!response.ok) return;
            const data = await response.json();
            if (unreadEl && typeof data.unread === 'number') {
                unreadEl.textContent = `${data.unread} unread`;
            }
            if (typeof data.revision === 'number') {
                root.querySelectorAll('[data-support-revision-input]').forEach((input) => {
                    input.value = String(data.revision);
                });
            }
            if (Array.isArray(data.messages) && data.messages.length > 0) {
                let added = false;
                for (const msg of data.messages) {
                    if (appendMessageIfNew(msg)) {
                        added = true;
                    }
                }
                if (added) {
                    scrollToBottom();
                    document.dispatchEvent(new CustomEvent('panel:invalidate-cache'));
                    if (Number(data.unread || 0) > 0 && !document.hidden) {
                        void acknowledgeRead(Number(root.dataset.supportLast || '0'));
                    }
                }
            }
            const paymentCard = root.querySelector('[data-support-payment]');
            if (paymentCard && data.payment && data.payment !== paymentCard.dataset.supportPayment) {
                paymentCard.dataset.supportPayment = String(data.payment);
                const refreshBtn = root.querySelector('[data-support-refresh]');
                if (refreshBtn) refreshBtn.hidden = false;
            }
            if (data.state && root.dataset.supportState && data.state !== root.dataset.supportState) {
                root.dataset.supportState = String(data.state);
                const refreshBtn = root.querySelector('[data-support-refresh]');
                if (refreshBtn) refreshBtn.hidden = false;
            }
        } catch {
            // Next interval retries safely without losing typed composer draft.
        } finally {
            pending = false;
        }
    };

    const timer = setInterval(poll, 7000);
    const stop = () => clearInterval(timer);
    window.addEventListener('pagehide', stop, { once: true });
    signal?.addEventListener('abort', stop, { once: true });
}
