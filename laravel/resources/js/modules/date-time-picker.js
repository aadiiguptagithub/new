// Every date and time field of both panels: <input type="date">, <input type="time"> and <input type="datetime-local">.
//
// The input stays in the form with its name, its value format, its min/max and its "required" rule; it only gets a
// button in front of it. All fields share one calendar, which is built when the first one is opened. Fields that arrive
// later (a new row, a loaded drawer, the next page) are found on their own.
//
// Every time is a wall-clock time of one zone (India), so it is kept in a Date whose UTC fields hold that wall clock and
// is never read through the visitor's own timezone.
//
// Options on the input:
//   data-dtp-earliest  "now" = no time that has passed, "today" = no day that has passed
//   data-dtp-opens / data-dtp-closes  the studio's office time ("10:00", "19:00"), offered as half-hour slots;
//                                     without them the page's own (<body data-office-opens data-office-closes>)
//   data-native        leave this field to the browser
// Send the input a "dtp:open" event to open its calendar from other code.

import { closeFloating, isFloatingOpen, openFloating, placeFloating } from './floating-panel';

const FIELD = ['date', 'time', 'datetime-local'].map(type => `input[type="${type}"]:not([data-native])`).join(', ');
const EMPTY = { date: 'Pick date', time: 'Pick time', 'datetime-local': 'Pick date & time' };
const MISSING = { date: 'Choose a date.', time: 'Choose a time.', 'datetime-local': 'Choose a date and time.' };
const ZONE = 'Asia/Kolkata';
const SLOT_MINUTES = 30;
const DAY_MS = 86400000;
const WEEKDAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];
const DAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const ICONS = {
    calendar: 'M7 3v3M17 3v3M4 9h16M6 5h12a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z',
    clock: 'M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Z',
    chevron: 'm6 9 6 6 6-6',
    previous: 'm15 6-6 6 6 6',
    next: 'm9 6 6 6-6 6',
};

const pad = number => String(number).padStart(2, '0');
const minutesOf = time => { const [hours, minutes] = time.split(':').map(Number); return hours * 60 + minutes; };
const startOfDay = date => new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate()));
const startOfMonth = date => new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), 1));
const monthsLater = (date, months) => new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + months, 1));
const atMinutes = (day, minutes) => new Date(startOfDay(day).getTime() + minutes * 60000);
const minutesInto = date => date.getUTCHours() * 60 + date.getUTCMinutes();
const timeText = minutes => `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`;
const timeLabel = minutes => `${Math.floor(minutes / 60) % 12 || 12}:${pad(minutes % 60)} ${minutes < 720 ? 'am' : 'pm'}`;
const dayText = date => `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}`;
const dayLabel = date => `${date.getUTCDate()} ${MONTHS[date.getUTCMonth()].slice(0, 3)} ${date.getUTCFullYear()}`;

/** Now in India, as a Date whose UTC fields hold the wall-clock time. */
export function wallNow() {
    const parts = {};
    new Intl.DateTimeFormat('en-GB', { timeZone: ZONE, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
        .formatToParts(new Date()).forEach(part => { parts[part.type] = Number(part.value); });

    return new Date(Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute));
}

/** Reads a field value ("2026-12-29T16:30" or "2026-12-29"); null when it is empty or not a date. */
export function parseWall(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?/.exec(value || '');

    return match ? new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]), Number(match[4] ?? 0), Number(match[5] ?? 0))) : null;
}

export const wallValue = date => `${dayText(date)}T${timeText(minutesInto(date))}`;

/** "Tue, 29 Dec 2026 · 4:30 pm", with today and tomorrow named. */
export function wallLabel(date, now = wallNow()) {
    const daysAhead = Math.round((startOfDay(date) - startOfDay(now)) / DAY_MS);
    const named = { 0: 'Today', 1: 'Tomorrow' }[daysAhead];
    const day = named ? `${named}, ${dayLabel(date).slice(0, -5)}` : `${DAY_NAMES[date.getUTCDay()]}, ${dayLabel(date)}`;

    return `${day} · ${timeLabel(minutesInto(date))}`;
}

/** The office time a field was given, as "HH:mm" texts. */
export const officeTime = input => ({
    opens: input.dataset.dtpOpens || document.body.dataset.officeOpens || '10:00',
    closes: input.dataset.dtpCloses || document.body.dataset.officeCloses || '19:00',
});

// ---- the field on the page ----

const nativeValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
const fields = new WeakSet();
const triggerOf = input => input.parentElement.querySelector(':scope > .dtp-trigger');
const fieldOf = trigger => trigger.parentElement.querySelector(':scope > .dtp-native');

function element(tag, className, text = '') {
    const node = document.createElement(tag);
    node.className = className;
    if (text) node.textContent = text;
    if (tag === 'button') node.type = 'button';

    return node;
}

function icon(name, className) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    Object.entries({ viewBox: '0 0 24 24', 'aria-hidden': 'true', class: `dtp-icon ${className}`.trim() }).forEach(([key, value]) => svg.setAttribute(key, value));
    path.setAttribute('d', ICONS[name]);
    svg.append(path);

    return svg;
}

function labelOf(input) {
    if (!input.value) return EMPTY[input.type] ?? '';
    if (input.type === 'time') return timeLabel(minutesOf(input.value));

    return input.type === 'date' ? dayLabel(parseWall(input.value)) : wallLabel(parseWall(input.value));
}

function drawTrigger(input) {
    const trigger = triggerOf(input);
    if (!trigger) return;
    const text = labelOf(input);
    trigger.querySelector('.dtp-text').textContent = text;
    trigger.classList.toggle('is-empty', !input.value);
    trigger.setAttribute('aria-label', `${input.dataset.dtpName}: ${text}`);
    // A narrow field cuts a long moment; pointing at it shows all of it.
    trigger.title = input.value ? text : '';
    trigger.disabled = input.disabled;
}

function showError(input, message = '') {
    let error = input.parentElement.querySelector(':scope > .dtp-error');
    if (!error && message) {
        error = element('p', 'field-error dtp-error');
        error.setAttribute('role', 'alert');
        input.parentElement.append(error);
    }
    if (error) Object.assign(error, { textContent: message, hidden: !message });
}

const switched = new MutationObserver(records => records.forEach(({ target }) => {
    drawTrigger(target);
    if (target.disabled && isFloatingOpen(triggerOf(target))) closeFloating();
}));

function enhance(input) {
    if (fields.has(input)) return;
    fields.add(input);
    // A copied field (a kept page, a repeated row) already has its button.
    if (!input.parentElement.classList.contains('dtp')) {
        const words = input.getAttribute('aria-label') ?? input.labels?.[0]?.textContent ?? '';
        input.dataset.dtpName = words.replace('*', '').trim() || EMPTY[input.type].replace('Pick ', '');
        const root = element('span', 'dtp');
        const trigger = element('button', 'dtp-trigger');
        trigger.setAttribute('aria-haspopup', 'dialog');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.append(icon(input.type === 'time' ? 'clock' : 'calendar', ''), element('span', 'dtp-text'), icon('chevron', 'dtp-chevron'));
        input.before(root);
        root.append(trigger, input);
        input.classList.add('dtp-native');
        input.tabIndex = -1;
        input.setAttribute('aria-hidden', 'true');
    }
    // A script that sets the value also changes what the button says.
    Object.defineProperty(input, 'value', {
        configurable: true,
        get() { return nativeValue.get.call(this); },
        set(value) { nativeValue.set.call(this, value); drawTrigger(this); },
    });
    switched.observe(input, { attributes: true, attributeFilter: ['disabled'] });
    drawTrigger(input);
}

// ---- the shared calendar ----

let ui = null;
/** The open field: { input, trigger, kind, value, view, focusDay, months, min, max, opens, closes }. */
let at = null;

function build() {
    ui = {
        panel: element('div', 'dtp-panel'), body: element('div', 'dtp-body'),
        calendar: element('div', 'dtp-calendar'), title: element('button', 'dtp-month'), today: element('button', 'dtp-today', 'Today'),
        previous: element('button', 'dtp-nav'), next: element('button', 'dtp-nav'), weekdays: element('div', 'dtp-weekdays'), days: element('div', 'dtp-days'),
        times: element('div', 'dtp-times'), caption: element('span', 'dtp-caption'), slots: element('div', 'dtp-slots'),
        other: element('label', 'dtp-other', 'Other time'), otherTime: element('input', 'dtp-time-input'),
        summary: element('span', 'dtp-summary'), clear: element('button', 'dtp-clear', 'Clear'), done: element('button', 'button button-primary dtp-done', 'Done'),
    };
    const head = element('div', 'dtp-calendar-head');
    const foot = element('div', 'dtp-foot');
    ui.panel.setAttribute('role', 'dialog');
    ui.title.setAttribute('aria-live', 'polite');
    ui.title.title = 'Choose a month';
    ui.previous.append(icon('previous', ''));
    ui.next.append(icon('next', ''));
    WEEKDAYS.forEach(name => ui.weekdays.append(element('span', '', name)));
    ui.otherTime.type = 'time';
    ui.otherTime.dataset.native = '';
    ui.other.append(ui.otherTime);
    head.append(ui.title, ui.today, ui.previous, ui.next);
    ui.calendar.append(head, ui.weekdays, ui.days);
    ui.times.append(ui.caption, ui.slots, ui.other);
    ui.body.append(ui.calendar, ui.times);
    foot.append(ui.summary, ui.clear, ui.done);
    ui.panel.append(ui.body, foot);
    ui.panel.addEventListener('click', pressed);
    ui.panel.addEventListener('keydown', walked);
    ui.otherTime.addEventListener('change', () => { if (ui.otherTime.value) chooseTime(minutesOf(ui.otherTime.value)); });
}

/** What the field accepts, as texts in its own format, which sort in time order. */
function limits(input) {
    const now = wallNow();
    const passed = { now: wallValue(new Date(now.getTime() + 60000)), today: `${dayText(now)}T00:00` }[input.dataset.dtpEarliest] ?? '';

    return { min: [input.min, input.type === 'date' ? passed.slice(0, 10) : passed].sort().pop(), max: input.max };
}

const inRange = (text, { min, max } = at) => (!min || text >= min.slice(0, text.length)) && (!max || text <= max.slice(0, text.length));
const timeAllowed = (day, minutes) => inRange(at.kind === 'time' ? timeText(minutes) : wallValue(atMinutes(day, minutes)));
/** First half hour of the day that can still be chosen: office time first, then the evening. */
function firstTime(day) {
    for (let minutes = at.opens; minutes < 24 * 60; minutes += SLOT_MINUTES) {
        if (timeAllowed(day, minutes)) return minutes;
    }

    return null;
}
const dayOpen = day => inRange(dayText(day)) && (at.kind === 'date' || firstTime(day) !== null);
/** The day a time is meant for when no day is chosen yet: today, or tomorrow if that time has passed. */
function dayFor(minutes) {
    if (at.value) return startOfDay(at.value);
    const now = startOfDay(wallNow());

    return at.kind === 'time' || timeAllowed(now, minutes) ? now : new Date(now.getTime() + DAY_MS);
}

function drawMonths() {
    ui.title.textContent = String(at.view.getUTCFullYear());
    ui.previous.disabled = !inRange(`${at.view.getUTCFullYear() - 1}-12`);
    ui.next.disabled = !inRange(`${at.view.getUTCFullYear() + 1}-01`);
    ui.days.replaceChildren(...MONTHS.map((name, month) => {
        const button = element('button', 'dtp-month-choice', name.slice(0, 3));
        const text = `${at.view.getUTCFullYear()}-${pad(month + 1)}`;
        button.dataset.month = String(month);
        button.disabled = !inRange(text);
        button.classList.toggle('is-selected', month === at.view.getUTCMonth());

        return button;
    }));
}

function drawDays() {
    ui.calendar.classList.toggle('is-months', at.months);
    [ui.previous, ui.next].forEach((button, index) => button.setAttribute('aria-label', `${index ? 'Next' : 'Previous'} ${at.months ? 'year' : 'month'}`));
    if (at.months) return drawMonths();
    const { view, value } = at;
    const today = startOfDay(wallNow()).getTime();
    const chosen = value ? startOfDay(value).getTime() : null;
    const first = view.getTime() - ((view.getUTCDay() + 6) % 7) * DAY_MS;
    const cells = Array.from({ length: 42 }, (_, index) => new Date(first + index * DAY_MS));
    const target = at.focusDay ?? (value && startOfMonth(value).getTime() === view.getTime() ? startOfDay(value) : null)
        ?? cells.find(day => day.getTime() === today && day.getUTCMonth() === view.getUTCMonth() && dayOpen(day))
        ?? cells.find(day => day.getUTCMonth() === view.getUTCMonth() && dayOpen(day)) ?? view;
    ui.title.textContent = `${MONTHS[view.getUTCMonth()]} ${view.getUTCFullYear()}`;
    ui.previous.disabled = !inRange(dayText(monthsLater(view, -1)).slice(0, 7));
    ui.next.disabled = !inRange(dayText(monthsLater(view, 1)).slice(0, 7));
    ui.days.replaceChildren(...cells.map(day => {
        const button = element('button', 'dtp-day', String(day.getUTCDate()));
        button.dataset.day = String(day.getTime());
        button.disabled = !dayOpen(day);
        button.tabIndex = day.getTime() === target.getTime() ? 0 : -1;
        button.classList.toggle('is-outside', day.getUTCMonth() !== view.getUTCMonth());
        button.classList.toggle('is-today', day.getTime() === today);
        button.classList.toggle('is-selected', day.getTime() === chosen);
        button.setAttribute('aria-label', `${DAY_NAMES[day.getUTCDay()]}, ${day.getUTCDate()} ${MONTHS[day.getUTCMonth()]} ${day.getUTCFullYear()}`);
        button.setAttribute('aria-pressed', String(day.getTime() === chosen));

        return button;
    }));

    return undefined;
}

function drawTimes() {
    const chosen = at.value ? minutesInto(at.value) : null;
    const buttons = [];
    for (let minutes = at.opens; minutes <= at.closes; minutes += SLOT_MINUTES) {
        const button = element('button', 'dtp-slot', timeLabel(minutes));
        button.dataset.minutes = String(minutes);
        button.disabled = !timeAllowed(dayFor(minutes), minutes);
        button.classList.toggle('is-selected', minutes === chosen);
        button.setAttribute('aria-pressed', String(minutes === chosen));
        buttons.push(button);
    }
    ui.slots.replaceChildren(...buttons);
    ui.otherTime.value = chosen === null ? '' : timeText(chosen);
}

function draw() {
    if (at.kind !== 'time') drawDays();
    if (at.kind !== 'date') drawTimes();
    ui.summary.textContent = at.value ? labelOf(at.input) : { time: 'No time chosen' }[at.kind] ?? 'No date chosen';
    ui.clear.hidden = !at.value || at.input.required;
}

function choose(moment) {
    const { input, kind } = at;
    at.value = moment;
    input.value = moment === null ? '' : { date: dayText(moment), time: timeText(minutesInto(moment)) }[kind] ?? wallValue(moment);
    showError(input);
    draw();
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

function chooseDay(day) {
    const minutes = at.kind === 'date' ? 0 : at.value && timeAllowed(day, minutesInto(at.value)) ? minutesInto(at.value) : firstTime(day);
    if (minutes === null) return;
    at.focusDay = startOfDay(day);
    at.view = startOfMonth(day);
    const only = at.kind === 'date';
    choose(atMinutes(day, minutes));
    // One click is enough when the field asks for nothing but the day.
    if (only) closeFloating({ returnFocus: true });
    else if (at) ui.days.querySelector('[tabindex="0"]')?.focus();
}

function chooseTime(minutes, { slot = false } = {}) {
    const day = dayFor(minutes);
    if (!timeAllowed(day, minutes)) {
        showError(at.input, 'Choose a time that has not passed.');
        ui.otherTime.value = at.value ? timeText(minutesInto(at.value)) : '';

        return;
    }
    const only = at.kind === 'time';
    choose(atMinutes(day, minutes));
    if (only && slot) closeFloating({ returnFocus: true });
    else if (slot && at) ui.slots.querySelector('.is-selected')?.focus();
}

function pressed(event) {
    const button = event.target.closest('button');
    if (!button || !at) return;
    if (button.matches('.dtp-day')) chooseDay(new Date(Number(button.dataset.day)));
    else if (button.matches('.dtp-slot')) chooseTime(Number(button.dataset.minutes), { slot: true });
    else if (button === ui.clear) {
        choose(null);
        if (at?.kind !== 'datetime-local') closeFloating({ returnFocus: true });
    } else if (button === ui.done) closeFloating({ returnFocus: true });
    else {
        at.focusDay = null;
        if (button === ui.title) at.months = !at.months;
        else if (button === ui.today) Object.assign(at, { months: false, view: startOfMonth(wallNow()) });
        else if (button.matches('.dtp-month-choice')) Object.assign(at, { months: false, view: monthsLater(startOfMonth(at.view), Number(button.dataset.month) - at.view.getUTCMonth()) });
        else at.view = monthsLater(at.view, (button === ui.next ? 1 : -1) * (at.months ? 12 : 1));
        drawDays();
        placeFloating();
    }
}

function walked(event) {
    const button = event.target.closest?.('.dtp-day');
    const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
    const months = { PageUp: -1, PageDown: 1 }[event.key];
    if (!button || (step === undefined && months === undefined)) return;
    event.preventDefault();
    const from = new Date(Number(button.dataset.day));
    const day = step !== undefined ? new Date(from.getTime() + step * DAY_MS) : new Date(Date.UTC(from.getUTCFullYear(), from.getUTCMonth() + months, from.getUTCDate()));
    if (!dayOpen(day)) return;
    Object.assign(at, { focusDay: day, view: startOfMonth(day) });
    drawDays();
    ui.days.querySelector('[tabindex="0"]')?.focus();
}

function open(input) {
    const trigger = triggerOf(input);
    if (input.disabled || !trigger || isFloatingOpen(trigger)) return;
    if (!ui) build();
    const kind = input.type;
    const office = officeTime(input);
    const wholeDay = kind === 'time' && !input.dataset.dtpOpens;
    const value = kind === 'time' ? (input.value ? atMinutes(wallNow(), minutesOf(input.value)) : null) : parseWall(input.value);
    at = {
        input, trigger, kind, value, ...limits(input),
        view: startOfMonth(value ?? wallNow()), focusDay: null, months: false,
        opens: minutesOf(wholeDay ? '06:00' : office.opens), closes: minutesOf(wholeDay ? '23:30' : office.closes),
    };
    // A month with nothing to choose is no place to start.
    if (!value && at.max && dayText(at.view).slice(0, 7) > at.max.slice(0, 7)) at.view = startOfMonth(parseWall(at.max));
    if (!value && at.min && kind !== 'time' && dayText(at.view).slice(0, 7) < at.min.slice(0, 7)) at.view = startOfMonth(parseWall(at.min));
    ui.panel.dataset.kind = kind;
    ui.panel.setAttribute('aria-label', input.dataset.dtpName);
    ui.calendar.hidden = kind === 'time';
    ui.times.hidden = kind === 'date';
    ui.caption.textContent = wholeDay ? 'Time · IST' : `Office time · ${timeLabel(at.opens)} – ${timeLabel(at.closes)} IST`;
    draw();
    trigger.setAttribute('aria-expanded', 'true');
    openFloating(ui.panel, trigger, () => { trigger.setAttribute('aria-expanded', 'false'); at = null; });
    (ui.panel.querySelector(kind === 'time' ? '.dtp-slot.is-selected, .dtp-slot:not(:disabled)' : '.dtp-day[tabindex="0"]') ?? ui.done).focus({ preventScroll: true });
}

// ---- the page ----

export function initializeDateTimePickers(scope = document) {
    if (scope instanceof Element && scope.matches(FIELD)) enhance(scope);
    scope.querySelectorAll?.(FIELD).forEach(enhance);
}

/** Finds the fields of the page, now and whenever something is added to it. */
export function watchDateTimeFields() {
    initializeDateTimePickers();
    new MutationObserver(records => records.forEach(({ addedNodes }) => addedNodes.forEach(node => {
        if (node instanceof Element && node !== ui?.panel) initializeDateTimePickers(node);
    }))).observe(document.body, { childList: true, subtree: true });

    document.addEventListener('click', event => {
        const trigger = event.target.closest?.('.dtp-trigger');
        const input = trigger ? fieldOf(trigger) : null;
        if (!input) return;
        if (isFloatingOpen(trigger)) closeFloating({ returnFocus: true });
        else open(input);
    });
    document.addEventListener('dtp:open', event => open(event.target), true);
    // The field itself is out of sight: its focus and its "required" message go to the button.
    document.addEventListener('focusin', event => { if (fields.has(event.target)) triggerOf(event.target)?.focus(); });
    document.addEventListener('input', event => { if (fields.has(event.target)) drawTrigger(event.target); });
    document.addEventListener('reset', event => window.setTimeout(() => [...event.target.elements].filter(field => fields.has(field)).forEach(drawTrigger)));
    document.addEventListener('invalid', event => {
        const input = event.target;
        if (!fields.has(input)) return;
        event.preventDefault();
        showError(input, input.validity.valueMissing ? MISSING[input.type] : input.validationMessage);
        if (input.form?.querySelector(':invalid') === input) {
            triggerOf(input).scrollIntoView({ block: 'nearest' });
            open(input);
        }
    }, true);
}
