import { showToast } from './toast';
import { api, goWith, pageUrl, takeToast, working } from './wa-api';
import { button, el, fileSize } from './wa-dom';
import { bindRules, bindTabs, initializeCampaign, initializeConnect, initializeTemplate } from './wa-forms';

const MB = 1024 * 1024;
const REFRESH = 10000;

/** Success messages use the app toast. An error is announced at once and gets the error style. */
export function notify({ title, text = '', tone = 'success' }) {
    showToast({ title, text, duration: tone === 'error' ? 9000 : 5000 });
    if (tone !== 'error') return;
    const toast = [...document.querySelectorAll('[data-toast-root] [data-toast]')].at(-1);
    toast?.classList.add('toast-error');
    toast?.setAttribute('role', 'alert');
}

function bindTable(table, signal) {
    const rows = [...table.querySelectorAll('[data-wa-row]')];
    const chips = [...table.querySelectorAll('[data-wa-filter]')];
    const search = table.querySelector('[data-wa-search]');
    const scroller = table.querySelector('.wa-table-scroll');
    const none = table.querySelector('[data-wa-none]');
    const count = table.querySelector('[data-wa-count]');
    const pager = table.querySelector('[data-wa-pager]');
    const size = table.querySelector('[data-wa-size]');
    let page = 0;

    const drawPager = (pages) => {
        const focused = document.activeElement?.closest('[data-wa-pager]') === pager ? document.activeElement.dataset : null;
        const numbers = [...Array(pages).keys()].filter((i) => i === 0 || i === pages - 1 || Math.abs(i - page) <= 1);
        const items = numbers.flatMap((i, at) => [
            at && i - numbers[at - 1] > 1 ? el('span', { 'aria-hidden': 'true' }, '…') : null,
            button(String(i + 1), { 'data-goto': i, 'aria-label': `Page ${i + 1}`, 'aria-current': i === page ? 'page' : null }),
        ]).filter(Boolean);
        // aria-disabled keeps keyboard focus on the arrow at the first and last page.
        const arrow = (step, label, off) => button(label, { iconName: 'forward', iconOnly: true, 'data-step': step, 'aria-disabled': off ? 'true' : null });
        pager.replaceChildren(arrow(-1, 'Previous page', page === 0), ...items, arrow(1, 'Next page', page >= pages - 1));
        pager.hidden = pages === 1;
        if (focused) pager.querySelector(focused.step ? `[data-step="${focused.step}"]` : '[aria-current]')?.focus();
    };
    const render = () => {
        const filter = chips.find((chip) => chip.getAttribute('aria-pressed') === 'true')?.dataset.waFilter ?? 'all';
        const words = search.value.trim().toLowerCase();
        const matches = rows.filter((row) => (filter === 'all' || row.dataset.filter === filter)
            && row.dataset.search.toLowerCase().includes(words));
        const pageSize = Number(size.value);
        const pages = Math.max(1, Math.ceil(matches.length / pageSize));
        page = Math.min(Math.max(page, 0), pages - 1);
        const start = page * pageSize;
        const visible = new Set(matches.slice(start, start + pageSize));
        for (const row of rows) row.hidden = !visible.has(row);
        scroller.hidden = matches.length === 0;
        none.hidden = matches.length > 0;
        rows.forEach((row) => row.removeAttribute('data-last'));
        matches[start + visible.size - 1]?.setAttribute('data-last', '');
        drawPager(pages);
        count.textContent = matches.length ? `Showing ${start + 1} to ${start + visible.size} of ${matches.length}` : 'No matches';
    };
    const choose = (chip) => {
        for (const item of chips) item.setAttribute('aria-pressed', String(item === chip));
        page = 0;
        render();
    };

    size.addEventListener('change', () => { page = 0; render(); }, { signal });
    search.addEventListener('input', () => { page = 0; render(); }, { signal });
    table.addEventListener('click', (event) => {
        const chip = event.target.closest('[data-wa-filter]');
        if (chip) choose(chip);
        const move = event.target.closest('[data-step], [data-goto]');
        if (move && move.getAttribute('aria-disabled') !== 'true') {
            page = move.dataset.goto ? Number(move.dataset.goto) : page + Number(move.dataset.step);
            render();
        }
        if (event.target.closest('[data-wa-reset]')) {
            search.value = '';
            choose(chips[0]);
            search.focus();
        }
    }, { signal });
    render();
}

/** The menu sits in the top layer, so the scrolling table cannot cut it off. */
function bindMenu(menu, signal) {
    const button = document.querySelector(`[popovertarget="${CSS.escape(menu.id)}"]`);
    if (!button) return;
    const close = () => { if (menu.matches(':popover-open')) menu.hidePopover(); };
    menu.addEventListener('toggle', (event) => {
        const open = event.newState === 'open';
        button.setAttribute('aria-expanded', String(open));
        if (!open) return;
        const anchor = button.getBoundingClientRect();
        const { width, height } = menu.getBoundingClientRect();
        const left = anchor.right - width < 8 ? anchor.left : anchor.right - width;
        const below = anchor.bottom + 4;
        menu.style.top = `${Math.max(8, below + height > innerHeight - 8 ? anchor.top - height - 4 : below)}px`;
        menu.style.left = `${Math.max(8, Math.min(left, innerWidth - width - 8))}px`;
        menu.dataset.placed = '';
        menu.querySelector('a, button:not(:disabled)')?.focus();
    }, { signal });
    menu.addEventListener('click', (event) => {
        if (event.target.closest('a, button')) close();
    }, { signal });
    button.setAttribute('aria-expanded', 'false');
    button.closest('.wa-table-scroll')?.addEventListener('scroll', close, { signal, passive: true });
    window.addEventListener('scroll', close, { signal, passive: true });
    window.addEventListener('resize', close, { signal });
}

function accepts(input, file) {
    const name = file.name.toLowerCase();
    return input.accept.split(',').map((item) => item.trim().toLowerCase()).some((item) => {
        if (item.startsWith('.')) return name.endsWith(item);
        return item.endsWith('/*') ? file.type.startsWith(item.slice(0, -1)) : file.type === item;
    });
}

function bindDropzone(zone, signal) {
    const input = zone.querySelector('input[type="file"]');
    const target = zone.querySelector('[data-wa-drop-target]');
    const panel = zone.querySelector('[data-wa-drop-file]');
    const image = zone.querySelector('[data-wa-drop-image]');
    const icon = zone.querySelector('[data-wa-drop-icon]');
    const error = zone.querySelector('[data-wa-drop-error]');
    const maxMb = Number(zone.dataset.maxMb) || 5;
    let current = null;

    // A dropped file never reaches input.files, so the page scripts read it from here.
    Object.defineProperty(zone, 'waFile', { configurable: true, get: () => current });

    const tell = (ready) => zone.dispatchEvent(new CustomEvent('wa:file', { bubbles: true, detail: ready }));
    const clear = () => {
        current = null;
        input.value = '';
        image.removeAttribute('src');
        image.hidden = true;
        panel.hidden = true;
        target.hidden = false;
        tell(false);
    };
    zone.waClear = () => { if (current) clear(); error.textContent = ''; input.removeAttribute('aria-invalid'); };
    const fail = (message) => {
        clear();
        error.textContent = message;
        input.setAttribute('aria-invalid', 'true');
    };
    const take = (file) => {
        if (!file) return;
        if (!accepts(input, file)) return fail(`${file.name} is not a supported file type. Choose another file.`);
        if (file.size > maxMb * MB) return fail(`${file.name} is larger than ${maxMb} MB. Choose a smaller file.`);
        if (file.size === 0) return fail(`${file.name} is empty. Choose another file.`);
        current = file;
        error.textContent = '';
        input.removeAttribute('aria-invalid');
        zone.querySelector('[data-wa-drop-name]').textContent = file.name;
        zone.querySelector('[data-wa-drop-size]').textContent = fileSize(file.size);
        const picture = file.type.startsWith('image/');
        image.hidden = true;
        icon.toggleAttribute('hidden', picture);
        target.hidden = true;
        panel.hidden = false;
        if (picture) {
            // The content policy blocks blob: images, so the preview uses a data: address.
            const reader = new FileReader();
            reader.addEventListener('load', () => {
                if (current !== file) return;
                image.src = reader.result;
                image.hidden = false;
                tell(true);
            });
            reader.readAsDataURL(file);
        }
        if (!picture) tell(true);
        if (document.activeElement === input) panel.querySelector('[data-wa-drop-remove]').focus();
    };

    input.addEventListener('change', () => take(input.files[0]), { signal });
    zone.addEventListener('dragover', (event) => {
        event.preventDefault();
        if (!input.disabled) zone.dataset.over = '';
    }, { signal });
    zone.addEventListener('dragleave', (event) => {
        if (!zone.contains(event.relatedTarget)) delete zone.dataset.over;
    }, { signal });
    zone.addEventListener('drop', (event) => {
        event.preventDefault();
        delete zone.dataset.over;
        if (input.disabled) return;
        if (event.dataTransfer.files.length > 1) return fail('Drop one file at a time.');
        take(event.dataTransfer.files[0]);
    }, { signal });
    zone.querySelector('[data-wa-drop-remove]').addEventListener('click', () => { clear(); input.focus(); }, { signal });
    // On a slow connection the file can be chosen before this script has loaded. The page scripts must be listening first.
    queueMicrotask(() => { if (!current && !signal.aborted) take(input.files[0]); });
}

/** Buttons that do one thing on the server: data-wa-action="POST templates/sync", then the page shows the new state. */
function bindActions(root, signal) {
    root.addEventListener('click', (event) => {
        const ask = event.target.closest('[data-dialog-open="wa-confirm"]');
        if (ask) {
            const { waAskTitle, waAskText, waAskYes, waAskNo, waAskAction, waAskDone } = ask.dataset;
            // The opening buttons carry the same attributes, so everything is looked up inside the dialog.
            const dialog = document.getElementById('wa-confirm');
            const yes = dialog.querySelector('[data-wa-ask-yes]');
            document.getElementById('wa-confirm-title').textContent = waAskTitle;
            dialog.querySelector('[data-wa-ask-text]').textContent = waAskText;
            dialog.querySelector('[data-wa-ask-no]').textContent = waAskNo ?? 'Cancel';
            yes.textContent = waAskYes;
            yes.dataset.waAction = waAskAction;
            yes.dataset.waDone = waAskDone;
            return;
        }
        const button = event.target.closest('[data-wa-action]');
        if (!button) return;
        const { waAction, waDone, waBusy, waGoto } = button.dataset;
        const [method, path] = waAction.split(' ');
        void working(button, waBusy ?? '', async () => {
            try {
                const answer = await api(method, path);
                goWith({ title: waDone }, waGoto ? pageUrl(waGoto.replace(':id', answer.data.public_id)) : null);
            } catch (error) {
                button.closest('dialog')?.close();
                notify({ title: 'That did not work', text: error.message, tone: 'error' });
            }
        });
    }, { signal });
}

/** While a campaign is sending, the page is loaded again when its numbers change and nobody is busy on it. */
function followCampaign(root, signal) {
    const path = root.querySelector('[data-wa-follow]')?.dataset.waFollow;
    if (!path) return;
    let before = null;
    const timer = setInterval(async () => {
        if (document.hidden) return;
        try {
            const now = JSON.stringify((await api('GET', path, null, { signal })).data);
            const busy = document.querySelector('dialog[open], :popover-open:not([data-toast-root])') || document.activeElement?.matches('input, select, textarea');
            if (before !== null && now !== before && !busy) location.reload();
            before ??= now;
        } catch {
            // The next round tries again.
        }
    }, REFRESH);
    signal.addEventListener('abort', () => clearInterval(timer), { once: true });
}

function setSecretShown(button, shown) {
    const input = document.getElementById(button.dataset.waReveal);
    if (!input) return;
    input.type = shown ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(shown));
}

export function initializeWhatsAppUi(signal) {
    const root = document.querySelector('[data-wa-page]');
    if (!root || root.dataset.waBound === '1') return;
    root.dataset.waBound = '1';

    root.querySelectorAll('[data-wa-table]').forEach((table) => bindTable(table, signal));
    root.querySelectorAll('[data-wa-menu]').forEach((menu) => bindMenu(menu, signal));
    root.querySelectorAll('[data-wa-tabs]').forEach((tabs) => bindTabs(tabs, signal));
    bindRules(root, signal);
    root.querySelectorAll('[data-wa-dropzone]').forEach((zone) => bindDropzone(zone, signal));

    root.addEventListener('click', (event) => {
        const reveal = event.target.closest('[data-wa-reveal]');
        if (reveal) setSecretShown(reveal, reveal.getAttribute('aria-pressed') !== 'true');
        const tabbed = event.target.closest('[data-wa-open-tab]');
        if (tabbed) document.getElementById(`${tabbed.dataset.dialogOpen}-tab-${tabbed.dataset.waOpenTab}`)?.click();
        const toast = event.target.closest('[data-wa-toast]');
        if (toast) notify({ title: toast.dataset.waToast, text: toast.dataset.waToastText, tone: toast.dataset.waToastTone });
    }, { signal });

    bindActions(root, signal);
    followCampaign(root, signal);
    const toast = takeToast();
    if (toast) notify(toast);

    // A typed secret is cleared when the person leaves, so the browser cannot bring it back.
    const forget = () => {
        for (const input of root.querySelectorAll('[data-wa-secret]')) input.value = '';
        for (const button of root.querySelectorAll('[data-wa-reveal]')) setSecretShown(button, false);
    };
    window.addEventListener('pagehide', forget, { signal });
    signal.addEventListener('abort', forget, { once: true });

    if (root.dataset.waPage === 'chat') {
        void import('./wa-chat').then(({ initializeChat }) => { if (!signal.aborted) initializeChat(root, signal, notify); });
    }
    ({ connect: initializeConnect, template: initializeTemplate, campaign: initializeCampaign })[root.dataset.waPage]?.(root, signal, notify);
}
