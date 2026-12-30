import { showToast } from './toast';

const POLL_MS = 60000;
const SIGNED_OUT_POLL_MS = 300000;
const SOUND_KEY = 'atelier-bell-sound';
const RING_LATE_MS = 60000;

let audio = null;
let waitingRing = 0;

function read(key) {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function write(key, value) {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Private windows may refuse storage; the bell still works for this page.
    }
}

const soundOn = () => read(SOUND_KEY) !== 'off';

function audioContext() {
    const Context = window.AudioContext || window.webkitAudioContext;
    if (!audio && Context) audio = new Context();
    return audio;
}

/** Two short bell strokes, made in the browser so there is no sound file to download. */
function strike(context) {
    const output = context.createGain();
    output.gain.value = 0.3;
    output.connect(context.destination);
    for (const [delay, pitch] of [[0, 1046.5], [0.2, 1318.5]]) {
        for (const [ratio, level, length] of [[1, 1, 1.2], [2, 0.45, 0.8], [3.01, 0.2, 0.5], [4.2, 0.1, 0.3]]) {
            const start = context.currentTime + delay;
            const tone = context.createOscillator();
            const volume = context.createGain();
            tone.frequency.value = pitch * ratio;
            volume.gain.setValueAtTime(0.0001, start);
            volume.gain.exponentialRampToValueAtTime(level, start + 0.008);
            volume.gain.exponentialRampToValueAtTime(0.0001, start + length);
            tone.connect(volume).connect(output);
            tone.start(start);
            tone.stop(start + length + 0.05);
        }
    }
}

async function ringBell() {
    if (!soundOn()) return;
    const context = audioContext();
    if (!context) return;
    if (context.state !== 'running') {
        await Promise.race([context.resume().catch(() => {}), new Promise((done) => setTimeout(done, 400))]);
    }
    if (context.state === 'running') strike(context);
    // Browsers keep a page silent until it is used once: ring at the first click or key instead.
    else waitingRing = Date.now();
}

function unlockSound() {
    if (!waitingRing && audio?.state === 'running') return;
    const context = soundOn() ? audioContext() : null;
    if (!context) return;
    void context.resume().then(() => {
        if (waitingRing && Date.now() - waitingRing < RING_LATE_MS) strike(context);
        waitingRing = 0;
    }).catch(() => {});
}

export function initializeNotifications() {
    const root = document.querySelector('[data-topbar-notifications][data-notify-feed]');
    if (!root || root.dataset.notifyBound === '1') return;
    root.dataset.notifyBound = '1';
    const knownKey = `atelier-notify-known:${root.dataset.notifyScope}`;
    const polledKey = `atelier-notify-polled:${root.dataset.notifyScope}`;
    let busy = false;
    let timer = 0;

    const syncSoundButton = () => {
        const button = root.querySelector('[data-notify-sound]');
        if (!button) return;
        const on = soundOn();
        button.setAttribute('aria-pressed', String(on));
        button.querySelector('[data-notify-sound-label]').textContent = on ? 'Bell sound on' : 'Bell sound off';
        button.title = on ? 'Bell sound is on. Click to mute.' : 'Bell sound is off. Click to turn it on.';
        button.querySelector('[data-notify-sound-on]').hidden = !on;
        button.querySelector('[data-notify-sound-off]').hidden = on;
    };

    const announce = () => {
        let items = [];
        try {
            items = JSON.parse(root.dataset.notifyItems || '[]');
        } catch {
            return;
        }
        let known = [];
        try {
            known = JSON.parse(read(knownKey) || '[]');
        } catch {
            known = [];
        }
        const fresh = items.filter((item) => !known.includes(item.key));
        if (!fresh.length) return;
        write(knownKey, JSON.stringify([...known, ...fresh.map((item) => item.key)].slice(-200)));
        // Someone reading that very chat or lead already sees it.
        const page = location.pathname.split('/').pop();
        const ringing = fresh.filter((item) => item.alert && (document.hidden || new URL(item.href, location.origin).pathname.split('/').pop() !== page));
        if (!ringing.length) return;
        void ringBell();
        root.classList.remove('is-ringing');
        void root.offsetWidth;
        root.classList.add('is-ringing');
        for (const item of ringing.slice(0, 3)) {
            showToast({ title: item.title, text: item.meta, href: item.href, duration: 20000 });
        }
    };

    const every = (milliseconds) => {
        clearInterval(timer);
        timer = setInterval(() => void refresh(), milliseconds);
    };

    const refresh = async (first = false) => {
        if (busy || root.open || navigator.onLine === false) return;
        // Several open tabs: a hidden one stays quiet when another has just asked.
        if (!first && document.hidden && Date.now() - Number(read(polledKey) || 0) < POLL_MS - 10000) return;
        busy = true;
        write(polledKey, String(Date.now()));
        try {
            const response = await fetch(root.dataset.notifyFeed, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: AbortSignal.timeout(10000),
            });
            if ([401, 403, 409, 419].includes(response.status)) {
                // Signed out: a slow knock goes on, so a server without a cron job still looks for new Meta leads.
                every(SIGNED_OUT_POLL_MS);
                return;
            }
            if (!response.ok) return;
            const next = new DOMParser().parseFromString((await response.json()).html, 'text/html').querySelector('[data-topbar-notifications]');
            if (!next || root.open) return;
            root.replaceChildren(...next.childNodes);
            root.dataset.notifyItems = next.dataset.notifyItems || '[]';
            syncSoundButton();
            announce();
        } catch {
            // The next round tries again.
        } finally {
            busy = false;
        }
    };

    root.addEventListener('click', (event) => {
        if (!event.target.closest('[data-notify-sound]')) return;
        event.preventDefault();
        write(SOUND_KEY, soundOn() ? 'off' : 'on');
        syncSoundButton();
        if (soundOn()) void ringBell();
    });
    document.addEventListener('pointerdown', unlockSound, { capture: true, passive: true });
    document.addEventListener('keydown', unlockSound, { capture: true });
    const refreshSoon = () => {
        if (!document.hidden && Date.now() - Number(read(polledKey) || 0) > 20000) void refresh();
    };
    document.addEventListener('visibilitychange', refreshSoon);
    document.addEventListener('panel:navigated', refreshSoon);
    every(POLL_MS);
    syncSoundButton();
    // The page itself carries only the totals: fetch what just happened as soon as it is up.
    void refresh(true);
}
