// Between Start and Final Submit the phone of the visitor tells the office where it is, every five
// minutes. A browser can only do this while the app is open on the screen, so the line the visitor
// sees says when the last location went. The server stops it at Final Submit. While a visit is on, the
// screen is asked not to switch itself off, because a dark screen stops the page and the location with it.

import { agoLabel, clockLabel, requestLiveGpsCoords } from './gps';

const CHECK_EVERY_MS = 30000;
const RETRY_AFTER_MS = 60000;
const trackers = new Map();
let ticker = null;
let screenLock = null;
let askingForScreen = false;

function elementsOf(url) {
    return [...document.querySelectorAll('[data-sv-live-track]')].filter((element) => element.dataset.url === url);
}

function paint(tracker) {
    const text = tracker.error
        ? `Not sent: ${tracker.error}`
        : tracker.lastSent
            ? `Last sent ${clockLabel(tracker.lastSent)} (${agoLabel(tracker.lastSent)}).`
            : 'Sending your first location…';
    elementsOf(tracker.url).forEach((element) => {
        element.hidden = tracker.stopped;
        element.classList.toggle('is-error', Boolean(tracker.error));
        const status = element.querySelector('[data-sv-live-track-status]');
        if (status) status.textContent = text;
    });
}

/** The phone gives the screen back when the page is hidden, so it is asked for again each time the page returns. */
async function keepScreenOn() {
    const wanted = !document.hidden && [...trackers.values()].some((tracker) => !tracker.stopped);
    if (!wanted) {
        void screenLock?.release().catch(() => {});
        screenLock = null;
        return;
    }
    if ((screenLock && !screenLock.released) || askingForScreen || !navigator.wakeLock) return;
    askingForScreen = true;
    try {
        screenLock = await navigator.wakeLock.request('screen');
    } catch {
        // Battery saver, or a browser without this: the location still goes while the screen is on.
        screenLock = null;
    } finally {
        askingForScreen = false;
    }
}

async function send(tracker) {
    tracker.busy = true;
    try {
        const coords = await requestLiveGpsCoords(15000);
        const body = new FormData();
        body.append('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
        body.append('gps_lat', String(coords.lat));
        body.append('gps_lng', String(coords.lng));
        if (coords.accuracy !== null) body.append('gps_accuracy', String(coords.accuracy));
        const response = await fetch(tracker.url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        if ([403, 404, 409].includes(response.status)) {
            // The visit is submitted, cancelled or no longer this visitor's: nothing more to send.
            tracker.stopped = true;
            return;
        }
        if (!response.ok) {
            throw new Error(response.status === 419 ? 'your session ended, refresh the page.' : 'the server did not accept it, trying again.');
        }
        const reply = await response.json();
        tracker.lastSent = Date.parse(reply.last_sent_at) || Date.now();
        tracker.dueAt = Date.now() + Math.max(30, Number(reply.next_in) || tracker.interval) * 1000;
        tracker.error = null;
    } catch (error) {
        tracker.error = error?.message || 'location is off.';
        tracker.dueAt = Date.now() + RETRY_AFTER_MS;
    } finally {
        tracker.busy = false;
        paint(tracker);
    }
}

function tick() {
    void keepScreenOn();
    trackers.forEach((tracker) => {
        if (tracker.stopped || tracker.busy) return;
        if (document.hidden || Date.now() < tracker.dueAt) {
            paint(tracker);
            return;
        }
        void send(tracker);
    });
    if ([...trackers.values()].every((tracker) => tracker.stopped) && ticker !== null) {
        clearInterval(ticker);
        ticker = null;
    }
}

/** Picks up the visit a page (or the visit pop-up) says is in progress; one tracker per visit however many places name it. */
function scan() {
    document.querySelectorAll('[data-sv-live-track]').forEach((element) => {
        const url = element.dataset.url;
        if (!url) return;
        const known = trackers.get(url);
        if (known) {
            paint(known);
            return;
        }
        const interval = Math.max(60, Number(element.dataset.interval) || 300);
        const lastSent = Date.parse(element.dataset.lastSent || '') || null;
        trackers.set(url, {
            url, interval, lastSent, error: null, busy: false, stopped: false,
            dueAt: lastSent ? lastSent + interval * 1000 : 0,
        });
    });
    if (trackers.size > 0 && ticker === null && [...trackers.values()].some((tracker) => !tracker.stopped)) {
        ticker = setInterval(tick, CHECK_EVERY_MS);
    }
    tick();
}

export function initializeVisitLiveTrack() {
    scan();
    document.addEventListener('panel:navigated', scan);
    document.addEventListener('drawer:loaded', scan);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) tick();
    });
}
