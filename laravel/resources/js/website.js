/*
 * Public website (Home, Features, Integrations, Pricing).
 * Plain JavaScript: no framework, no inline styles in markup (the site's content security policy forbids them).
 * Each init function looks for its own section and does nothing when the page does not have it.
 */

const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const clamp = (value, min, max) => Math.max(min, Math.min(max, value));

/* ---------------------------------------------------------------- Header and small-screen menu */

function initHeader() {
    const wrapper = document.querySelector('[data-ws-header]');
    const header = wrapper?.querySelector('header');
    const logo = header?.querySelector(':scope > a');
    if (!wrapper || !header || !logo) return;

    const resting = [wrapper.className, header.className, logo.className];
    const floating = [
        'fixed inset-x-0 z-50 transition-all duration-500 ease-out flex justify-center top-2 sm:top-4 px-3 sm:px-6 pointer-events-none',
        'w-full transition-all duration-500 ease-out flex items-center justify-between pointer-events-auto max-w-6xl rounded-2xl sm:rounded-full bg-white/95 backdrop-blur-2xl border border-slate-200/80 shadow-xl shadow-slate-200/40 py-2.5 sm:py-3 px-4 sm:px-7',
        'flex items-center gap-2.5 sm:gap-3 group shrink-0 transition-all duration-500 ease-out ml-0',
    ];
    let scrolled = null;
    const sync = () => {
        const next = window.scrollY > 25;
        if (next === scrolled) return;
        scrolled = next;
        [wrapper, header, logo].forEach((el, i) => { el.className = (next ? floating : resting)[i]; });
    };
    window.addEventListener('scroll', sync, { passive: true });
    sync();

    markCurrentPage(header);

    const toggle = header.querySelector('[data-ws-menu-toggle]');
    const template = document.getElementById('ws-mobile-drawer-template');
    if (!toggle || !template) return;

    const openIcon = toggle.innerHTML;
    const closeIcon = '<svg viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>';
    let drawer = null;

    const close = () => {
        if (!drawer) return;
        drawer.remove();
        drawer = null;
        toggle.innerHTML = openIcon;
        toggle.setAttribute('aria-expanded', 'false');
        document.documentElement.classList.remove('mobile-menu-open');
    };
    const open = () => {
        drawer = template.content.firstElementChild.cloneNode(true);
        wrapper.appendChild(drawer);
        markCurrentPage(drawer);
        toggle.innerHTML = closeIcon;
        toggle.setAttribute('aria-expanded', 'true');
        document.documentElement.classList.add('mobile-menu-open');
        // Opening the contact form from the menu closes the menu first.
        drawer.addEventListener('click', event => { if (event.target.closest('[data-ws-contact]')) close(); });
    };

    toggle.addEventListener('click', () => (drawer ? close() : open()));
    document.addEventListener('pointerdown', event => { if (drawer && !wrapper.contains(event.target)) close(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') close(); });
    window.matchMedia('(min-width: 1024px)').addEventListener('change', event => { if (event.matches) close(); });
}

function markCurrentPage(root) {
    const here = location.pathname.replace(/\/+$/, '') || '/';
    root.querySelectorAll('a[href]').forEach(link => {
        if (link.hasAttribute('data-ws-contact') || link.querySelector('img, button')) return;
        let path;
        try { path = new URL(link.href, location.href).pathname.replace(/\/+$/, '') || '/'; } catch { return; }
        const current = path === here;
        link.classList.toggle('is-active', current);
        if (current) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
    });
}

/* ---------------------------------------------------------------- Contact form: dialog, dock and sending */

function initContact() {
    const modal = document.getElementById('ws-contact-modal');
    if (modal) {
        let focusBefore = null;
        let overflowBefore = '';
        const isOpen = () => !modal.hidden;
        const close = () => {
            if (!isOpen()) return;
            modal.hidden = true;
            document.body.style.overflow = overflowBefore;
            if (focusBefore?.isConnected) focusBefore.focus({ preventScroll: true });
        };
        const interestField = modal.querySelector('[data-ws-interest-field]');
        const interestLine = modal.querySelector('[data-ws-interest-line]');
        // A button can bring its own words; without them the form shows its usual text.
        const words = ['title', 'text', 'submit'].map(key => {
            const el = modal.querySelector(`[data-ws-modal-${key}]`);
            return { el, usual: el?.textContent, key: 'ws' + key[0].toUpperCase() + key.slice(1) };
        });
        // The software already says the line of business, so the form does not ask for it again.
        const industry = modal.querySelector('select[name="industry"]');
        const team = modal.querySelector('select[name="team_size"]');
        const open = ({ wsInterest: interest = '', ...own } = {}) => {
            if (isOpen()) return;
            words.forEach(({ el, usual, key }) => { if (el) el.textContent = own[key] || usual; });
            if (industry) {
                industry.disabled = interest !== '';
                industry.parentElement.hidden = industry.disabled;
            }
            // "Tell me when it is ready" needs a name and a number, nothing else.
            const short = 'wsShort' in own;
            if (team) team.disabled = short;
            modal.querySelectorAll('[data-ws-long]').forEach(el => { el.hidden = short; });
            if (interestField) interestField.value = interest;
            if (interestLine) {
                interestLine.textContent = interest ? 'You are asking about: ' + interest : '';
                interestLine.hidden = !interest;
            }
            focusBefore = document.activeElement;
            overflowBefore = document.body.style.overflow;
            modal.hidden = false;
            document.body.style.overflow = 'hidden';
            modal.querySelector('input:not([type="hidden"]):not([tabindex="-1"])')?.focus({ preventScroll: true });
        };

        document.addEventListener('click', event => {
            const trigger = event.target.closest('[data-ws-contact]');
            if (trigger) {
                event.preventDefault();
                open(trigger.dataset);
                return;
            }
            if (event.target.closest('[data-ws-modal-close]')) close();
        });
        document.addEventListener('keydown', event => {
            if (!isOpen()) return;
            if (event.key === 'Escape') { close(); return; }
            if (event.key !== 'Tab') return;
            const items = Array.from(modal.querySelectorAll('button, input:not([type="hidden"]):not([tabindex="-1"]), select, a[href]')).filter(el => !el.disabled);
            if (!items.length) return;
            if (event.shiftKey && document.activeElement === items[0]) { event.preventDefault(); items.at(-1).focus(); }
            else if (!event.shiftKey && document.activeElement === items.at(-1)) { event.preventDefault(); items[0].focus(); }
        });
        if (location.hash === '#contact') open();
    }

    document.querySelectorAll('[data-ws-lead-form]').forEach(form => {
        const status = form.querySelector('[data-ws-form-status]');
        const phone = form.querySelector('input[name="phone"]');
        const say = (message, failed) => {
            if (!status) return;
            status.textContent = message;
            status.classList.toggle('is-error', failed);
            status.hidden = false;
        };
        phone?.addEventListener('input', () => phone.setCustomValidity(''));

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (form.classList.contains('is-sending')) return;
            if (phone && phone.value.replace(/\D/g, '').length < 10) {
                phone.setCustomValidity('Please enter a valid 10-digit mobile number.');
                phone.reportValidity();
                return;
            }
            form.classList.add('is-sending');
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                const body = await response.json().catch(() => ({}));
                if (response.ok) {
                    const interest = form.querySelector('[data-ws-interest-field]')?.value || '';
                    form.reset();
                    if (interest) form.querySelector('[data-ws-interest-field]').value = interest;
                    say(body.message || 'Thank you. Our team will contact you shortly.', false);
                } else if (response.status === 422) {
                    const first = Object.values(body.errors || {})[0];
                    say((Array.isArray(first) ? first[0] : first) || 'Please check the details and try again.', true);
                } else if (response.status === 429) {
                    say('Too many requests. Please try again in a minute.', true);
                } else if (response.status === 419) {
                    say('This page was open for a long time. Please reload it and send again.', true);
                } else {
                    say('We could not send your request. Please try again.', true);
                }
            } catch {
                say('We could not send your request. Please check your connection and try again.', true);
            } finally {
                form.classList.remove('is-sending');
            }
        });
    });

    const dock = document.querySelector('[data-ws-dock]');
    if (dock) {
        const show = () => {
            dock.hidden = false;
            window.removeEventListener('scroll', onScroll);
        };
        const onScroll = () => { if (window.scrollY > 120) show(); };
        window.addEventListener('scroll', onScroll, { passive: true });
        setTimeout(show, 2500);
        onScroll();
    }

    const flash = document.querySelector('[data-ws-flash]');
    if (flash) setTimeout(() => flash.remove(), 7000);
}

/* ---------------------------------------------------------------- Home: headline numbers */

function initCounters() {
    const counters = Array.from(document.querySelectorAll('[data-ws-count]'));
    if (!counters.length || reducedMotion.matches || !('IntersectionObserver' in window)) return;
    const format = new Intl.NumberFormat('en-IN');
    const run = el => {
        const target = Number(el.dataset.wsCount);
        const suffix = el.dataset.wsSuffix || '';
        const started = performance.now();
        const step = now => {
            const progress = clamp((now - started) / 1400, 0, 1);
            const eased = 1 - Math.pow(1 - progress, 3);
            el.textContent = format.format(Math.round(target * eased)) + suffix;
            if (progress < 1) requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    };
    const observer = new IntersectionObserver(entries => {
        entries.forEach(entry => {
            if (!entry.isIntersecting) return;
            observer.unobserve(entry.target);
            run(entry.target);
        });
    }, { threshold: 0.4 });
    counters.forEach(el => observer.observe(el));
}

/* ---------------------------------------------------------------- Home: video that widens while scrolling */

function initScrollVideo() {
    const section = document.getElementById('product-video');
    const stage = section?.querySelector('.product-video-stage');
    const frame = section?.querySelector('.product-video-frame');
    const video = section?.querySelector('video');
    if (!section || !stage || !frame || !video || !frame.animate) return;

    let inView = false;
    let userPaused = false;
    let automaticPause = false;
    let automaticPlay = false;
    let manuallyStarted = false;
    let scheduled = false;
    let expansion = null;
    let viewportWidth = 0;

    video.muted = true;
    video.defaultMuted = true;

    const pauseAutomatically = () => {
        if (!video.paused) {
            automaticPause = true;
            video.pause();
        }
    };
    const playback = () => {
        if (!inView || document.hidden || (reducedMotion.matches && !manuallyStarted) || userPaused) {
            pauseAutomatically();
            return;
        }
        if (!video.paused) return;
        automaticPlay = true;
        const playing = video.play();
        if (playing) playing.then(() => { automaticPlay = false; }, () => { automaticPlay = false; });
    };
    const update = () => {
        scheduled = false;
        const width = document.documentElement.clientWidth;
        const style = getComputedStyle(section);
        const gutter = parseFloat(style.getPropertyValue('--page-gutter')) || 24;
        const content = parseFloat(style.getPropertyValue('--content-width')) || 1200;
        const startWidth = Math.min(content, width - gutter * 2);
        if (reducedMotion.matches) {
            expansion?.cancel();
            expansion = null;
            viewportWidth = 0;
            return;
        }
        if (!expansion || viewportWidth !== width) {
            expansion?.cancel();
            expansion = frame.animate([
                { width: startWidth + 'px', borderRadius: '16px' },
                { width: width + 'px', borderRadius: '0px' },
            ], { duration: 1000, fill: 'both', easing: 'ease-in-out' });
            expansion.pause();
            viewportWidth = width;
        }
        const start = innerHeight * 0.9;
        const end = Math.max((parseFloat(style.getPropertyValue('--header-height')) || 72) + 16, innerHeight * 0.18);
        expansion.currentTime = clamp((start - stage.getBoundingClientRect().top) / (start - end), 0, 1) * 1000;
    };
    const schedule = () => {
        if (!scheduled) {
            scheduled = true;
            requestAnimationFrame(update);
        }
    };

    video.addEventListener('pause', () => {
        if (automaticPause) { automaticPause = false; return; }
        userPaused = true;
    });
    video.addEventListener('play', () => {
        if (!inView || document.hidden) { pauseAutomatically(); return; }
        userPaused = false;
        if (!automaticPlay) manuallyStarted = true;
    });
    video.addEventListener('canplay', playback);

    new IntersectionObserver(entries => {
        inView = entries[0].isIntersecting && entries[0].intersectionRatio >= 0.15;
        playback();
    }, { threshold: [0, 0.15] }).observe(stage);
    window.addEventListener('scroll', schedule, { passive: true });
    window.addEventListener('resize', schedule, { passive: true });
    document.addEventListener('visibilitychange', playback);
    reducedMotion.addEventListener('change', () => { manuallyStarted = false; schedule(); playback(); });
    document.fonts?.ready.then(schedule);
    schedule();
    playback();
}

/* ---------------------------------------------------------------- Home: capability cards */

function initCapabilities() {
    const section = document.getElementById('sales-capabilities');
    const pin = section?.querySelector('.capabilities-pin');
    const viewport = section?.querySelector('.capabilities-viewport');
    const track = section?.querySelector('.capabilities-track');
    const current = section?.querySelector('.capabilities-current');
    const bar = section?.querySelector('.capabilities-progress-track i');
    if (!section || !pin || !viewport || !track || !current || !bar || !bar.animate) return;

    const cards = Array.from(section.querySelectorAll('.capability-card'));
    const features = cards.slice(0, -1);
    const buttons = Array.from(section.querySelectorAll('[data-capability-direction]'));
    if (features.length < 2 || buttons.length < 2) return;

    const pinQuery = window.matchMedia('(min-width: 1024px) and (min-height: 840px) and (prefers-reduced-motion: no-preference)');
    let pinned = false;
    let travel = 0;
    let stickyTop = 0;
    let progress = 0;
    let active = -1;
    let heightEffect = null;
    let trackEffect = null;
    let scheduled = false;
    const progressEffect = bar.animate([{ transform: 'scaleX(0)' }, { transform: 'scaleX(1)' }], { duration: 1000, fill: 'both' });
    progressEffect.pause();

    const gutterOf = () => parseFloat(getComputedStyle(track).paddingLeft) || 0;
    const nearestCard = () => {
        const gutter = gutterOf();
        let nearest = 0;
        let distance = Infinity;
        cards.forEach((card, i) => {
            const left = clamp(card.offsetLeft - gutter, 0, travel);
            const delta = Math.abs(left - viewport.scrollLeft);
            if (delta < distance) { nearest = i; distance = delta; }
        });
        return nearest;
    };
    const update = () => {
        scheduled = false;
        progress = travel > 0 ? (pinned ? (stickyTop - section.getBoundingClientRect().top) / travel : viewport.scrollLeft / travel) : 0;
        progress = clamp(progress, 0, 1);
        if (trackEffect) trackEffect.currentTime = progress * 1000;
        progressEffect.currentTime = progress * 1000;
        const index = Math.min(features.length - 1, pinned ? Math.round(progress * (features.length - 1)) : (progress >= 0.999 ? features.length - 1 : nearestCard()));
        if (index !== active) {
            active = index;
            current.textContent = String(index + 1).padStart(2, '0');
            features.forEach((card, i) => card.classList.toggle('is-active', i === index));
        }
        buttons[0].disabled = progress <= 0.001;
        buttons[1].disabled = progress >= 0.999;
    };
    const schedule = () => {
        if (!scheduled) { scheduled = true; requestAnimationFrame(update); }
    };
    const measure = () => {
        heightEffect?.cancel();
        trackEffect?.cancel();
        heightEffect = trackEffect = null;
        pinned = pinQuery.matches;
        travel = Math.max(0, track.scrollWidth - viewport.clientWidth);
        stickyTop = (parseFloat(getComputedStyle(section).getPropertyValue('--header-height')) || 72) + 16;
        if (pinned) {
            viewport.scrollLeft = 0;
            const height = (pin.offsetHeight + travel) + 'px';
            heightEffect = section.animate([{ height }, { height }], { duration: 1, fill: 'both' });
            heightEffect.pause();
            trackEffect = track.animate([{ transform: 'translate3d(0,0,0)' }, { transform: `translate3d(${-travel}px,0,0)` }], { duration: 1000, fill: 'both' });
            trackEffect.pause();
        }
        update();
    };
    const reveal = (target, instant) => {
        target = clamp(target, 0, 1);
        const behavior = instant || reducedMotion.matches ? 'instant' : 'smooth';
        if (pinned) window.scrollTo({ top: scrollY + section.getBoundingClientRect().top - stickyTop + target * travel, behavior });
        else viewport.scrollTo({ left: target * travel, behavior });
    };
    const move = (direction, instant) => {
        if (pinned) { reveal((active + direction) / (features.length - 1), instant); return; }
        const index = clamp(nearestCard() + direction, 0, cards.length - 1);
        reveal(travel ? (cards[index].offsetLeft - gutterOf()) / travel : 0, instant);
    };

    buttons.forEach(button => button.addEventListener('click', () => move(Number(button.getAttribute('data-capability-direction')))));
    viewport.addEventListener('keydown', event => {
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
            event.preventDefault();
            move(event.key === 'ArrowRight' ? 1 : -1, true);
        } else if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            reveal(event.key === 'Home' ? 0 : 1, true);
        }
    });
    viewport.addEventListener('focusin', event => {
        const card = event.target.closest('.capability-card');
        if (!card || !travel) return;
        if (pinned) viewport.scrollLeft = 0;
        reveal((card.offsetLeft - gutterOf()) / travel, true);
    });
    viewport.addEventListener('scroll', () => { if (!pinned) schedule(); }, { passive: true });
    window.addEventListener('scroll', () => { if (pinned) schedule(); }, { passive: true });
    window.addEventListener('resize', measure, { passive: true });
    pinQuery.addEventListener('change', measure);
    document.fonts?.ready.then(measure);
    measure();
}

/* ---------------------------------------------------------------- Home: product tour */

function initShowcase() {
    const section = document.getElementById('product-showcase');
    if (!section) return;
    let data;
    try { data = JSON.parse(section.getAttribute('data-showcase-slides')); } catch { return; }
    const screen = section.querySelector('.showcase-screen');
    const track = section.querySelector('.showcase-screen-track');
    const tabList = section.querySelector('.showcase-tabs');
    const toggle = section.querySelector('.showcase-autoplay');
    const status = section.querySelector('.showcase-status');
    const panels = Array.from(section.querySelectorAll('.showcase-slide'));
    const tabs = Array.from(section.querySelectorAll('[data-showcase-tab]'));
    const dots = Array.from(section.querySelectorAll('[data-showcase-dot]'));
    const previews = Array.from(section.querySelectorAll('[data-showcase-preview]'));
    if (!Array.isArray(data) || data.length < 2 || !screen || !track || !tabList || !toggle || !status || previews.length < 2 || !track.animate) return;

    let index = 0;
    let selection = 0;
    let visible = false;
    let timer = null;
    let animation = null;
    let automatic = !reducedMotion.matches;
    let pointer = null;
    let previewAnimations = [];
    const preload = new Map();
    const wrap = value => (value + data.length) % data.length;

    const preloadScreen = value => {
        value = wrap(value);
        if (preload.has(value)) return;
        const image = new Image();
        image.src = data[value].src;
        preload.set(value, image);
    };
    const clock = () => {
        if (timer) clearInterval(timer);
        timer = null;
        if (!automatic || !visible || document.hidden || reducedMotion.matches || section.matches(':hover, :focus-within')) return;
        timer = setInterval(() => select(index + 1, false), 6000);
    };
    const setAutomatic = value => {
        automatic = value && !reducedMotion.matches;
        toggle.classList.toggle('is-paused', !automatic);
        toggle.setAttribute('aria-pressed', String(!automatic));
        const label = automatic ? 'Pause automatic screen rotation' : 'Resume automatic screen rotation';
        toggle.setAttribute('aria-label', label);
        toggle.title = label;
        clock();
    };
    const updatePreview = (button, value) => {
        value = wrap(value);
        const slide = data[value];
        button.setAttribute('data-showcase-preview', value);
        button.setAttribute('aria-label', 'View ' + slide.title);
        button.querySelector('.showcase-preview-title').textContent = slide.title;
        button.querySelector('.showcase-preview-description').textContent = slide.description;
        const icon = tabs[value]?.querySelector('svg');
        if (icon) button.querySelector('.showcase-preview-icon').replaceChildren(icon.cloneNode(true));
        const image = button.querySelector('img');
        image.src = slide.src;
        image.alt = slide.alt;
    };
    const animatePreview = (button, direction) => {
        if (reducedMotion.matches || !direction) return;
        const offset = direction > 0 ? 34 : -34;
        previewAnimations.push(button.animate([
            { opacity: 0.42, transform: `translate3d(${offset}px,0,0)` },
            { opacity: 1, transform: 'translate3d(0,0,0)' },
        ], { duration: 380, easing: 'cubic-bezier(.22,1,.36,1)' }));
    };
    const apply = (value, manual, focus, direction) => {
        const from = getComputedStyle(track).transform;
        animation?.cancel();
        animation = track.animate([{ transform: from }, { transform: `translate3d(${-value * 100}%,0,0)` }],
            { duration: reducedMotion.matches ? 0 : 460, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'both' });
        const slideDirection = direction || (value > index ? 1 : -1);
        index = value;
        tabs.forEach((tab, i) => {
            tab.setAttribute('aria-selected', String(i === index));
            tab.tabIndex = i === index ? 0 : -1;
        });
        panels.forEach((panel, i) => {
            panel.setAttribute('aria-hidden', String(i !== index));
            panel.tabIndex = i === index ? 0 : -1;
        });
        dots.forEach((dot, i) => dot.setAttribute('aria-pressed', String(i === index)));
        previewAnimations.forEach(item => { try { item.cancel(); } catch { /* already finished */ } });
        previewAnimations = [];
        updatePreview(previews[0], index - 1);
        updatePreview(previews[1], index + 1);
        animatePreview(previews[0], slideDirection);
        animatePreview(previews[1], slideDirection);
        if (manual) status.textContent = `${index + 1} of ${data.length}: ${data[index].title}`;
        if (tabs[index]) {
            tabList.scrollTo({ left: tabs[index].offsetLeft - (tabList.clientWidth - tabs[index].offsetWidth) / 2, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
            if (focus) tabs[index].focus({ preventScroll: true });
        }
        preloadScreen(index - 1);
        preloadScreen(index + 1);
    };
    function select(value, manual, focus, direction) {
        if (manual !== false) setAutomatic(false);
        const slideDirection = typeof direction === 'number' ? direction : (value > index ? 1 : -1);
        value = wrap(value);
        const request = ++selection;
        if (value === index) { if (focus) tabs[index]?.focus({ preventScroll: true }); return; }
        const image = panels[value]?.querySelector('img');
        if (!image) return;
        const images = panels.slice(Math.min(index, value), Math.max(index, value) + 1).map(panel => panel.querySelector('img')).filter(Boolean);
        images.forEach(shot => { shot.loading = 'eager'; });
        Promise.all(images.map(shot => (shot.decode ? shot.decode().catch(() => {}) : Promise.resolve()))).then(() => {
            if (request !== selection || !image.naturalWidth) return;
            apply(value, manual !== false, focus, slideDirection);
        });
    }

    section.querySelectorAll('[data-showcase-direction]').forEach(button => {
        button.addEventListener('click', () => {
            const step = Number(button.getAttribute('data-showcase-direction'));
            select(index + step, true, false, step);
        });
    });
    tabs.forEach((tab, i) => tab.addEventListener('click', () => select(i, true, false, i > index ? 1 : -1)));
    dots.forEach((dot, i) => dot.addEventListener('click', () => select(i, true, false, i > index ? 1 : -1)));
    previews.forEach((button, position) => {
        button.addEventListener('click', () => select(Number(button.getAttribute('data-showcase-preview')), true, false, position === 0 ? -1 : 1));
    });
    toggle.addEventListener('click', () => setAutomatic(!automatic));
    section.addEventListener('keydown', event => {
        if (event.altKey || event.ctrlKey || event.metaKey) return;
        const targets = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: data.length - 1 };
        if (!(event.key in targets)) return;
        event.preventDefault();
        select(targets[event.key], true, event.target.getAttribute('role') === 'tab');
    });
    screen.addEventListener('pointerdown', event => {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        pointer = { x: event.clientX, y: event.clientY, id: event.pointerId };
        screen.setPointerCapture(event.pointerId);
    });
    screen.addEventListener('pointerup', event => {
        if (!pointer || pointer.id !== event.pointerId) return;
        const dx = event.clientX - pointer.x;
        const dy = event.clientY - pointer.y;
        pointer = null;
        if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy) * 1.3) select(index + (dx < 0 ? 1 : -1));
    });
    screen.addEventListener('pointercancel', () => { pointer = null; });
    section.addEventListener('pointerenter', clock);
    section.addEventListener('pointerleave', clock);
    section.addEventListener('focusin', clock);
    section.addEventListener('focusout', () => setTimeout(clock, 0));
    document.addEventListener('visibilitychange', clock);
    reducedMotion.addEventListener('change', () => {
        if (reducedMotion.matches) { animation?.finish(); setAutomatic(false); } else setAutomatic(automatic);
    });
    new IntersectionObserver(entries => {
        visible = entries[0].isIntersecting && entries[0].intersectionRatio >= 0.25;
        clock();
    }, { threshold: [0, 0.25] }).observe(section);
    preloadScreen(0);
    preloadScreen(1);
    preloadScreen(data.length - 1);
}

/* ---------------------------------------------------------------- Home: lead-to-close workflow tabs */

function initWorkflow() {
    const section = document.getElementById('problem-fix');
    const tabList = section?.querySelector('[role="tablist"]');
    if (!section || !tabList) return;
    const tabs = Array.from(section.querySelectorAll('[role="tab"]'));
    const panels = Array.from(section.querySelectorAll('[data-ws-workflow-panel]'));
    if (tabs.length < 2 || panels.length !== tabs.length) return;

    const tabClasses = [tabs[0].className, tabs[1].className];
    const badgeClasses = [tabs[0].firstElementChild?.className ?? '', tabs[1].firstElementChild?.className ?? ''];
    let current = 0;
    let automatic = true;
    let visible = false;

    const select = (index, manual, focus) => {
        if (manual) automatic = false;
        current = (index + tabs.length) % tabs.length;
        panels.forEach((panel, i) => { panel.hidden = i !== current; });
        tabs.forEach((tab, i) => {
            const active = i === current;
            tab.setAttribute('aria-selected', String(active));
            tab.tabIndex = active ? 0 : -1;
            tab.className = tabClasses[active ? 0 : 1];
            if (tab.firstElementChild) tab.firstElementChild.className = badgeClasses[active ? 0 : 1];
        });
        if (!reducedMotion.matches) {
            panels[current].animate?.([{ opacity: 0.65, transform: 'translateY(6px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 200, easing: 'ease-out' });
        }
        if (focus) tabs[current].focus({ preventScroll: true });
    };

    tabs.forEach((tab, i) => tab.addEventListener('click', () => select(i, true)));
    tabList.addEventListener('keydown', event => {
        const targets = { ArrowRight: current + 1, ArrowLeft: current - 1, Home: 0, End: tabs.length - 1 };
        if (!(event.key in targets)) return;
        event.preventDefault();
        select(targets[event.key], true, true);
    });
    new IntersectionObserver(entries => { visible = entries[0].isIntersecting; }, { threshold: 0.15 }).observe(section);

    setInterval(() => {
        if (automatic && visible && !reducedMotion.matches && !document.hidden && !section.matches(':hover, :focus-within')) select(current + 1, false);
    }, 5000);
    // The activity feed in the open panel keeps moving: the last row comes to the top.
    setInterval(() => {
        if (!visible || reducedMotion.matches || document.hidden) return;
        const rows = Array.from(panels[current].querySelectorAll('.workflow-feed-item'));
        if (rows.length < 2) return;
        const first = rows[0];
        const last = rows.at(-1);
        [first.className, last.className] = [last.className, first.className];
        first.parentNode.insertBefore(last, first);
        const time = last.querySelector(':scope > div > span:last-child');
        if (time) time.textContent = new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }, 3800);
}

/* ---------------------------------------------------------------- Plan prices */

function initPricingCycles() {
    const buttons = Array.from(document.querySelectorAll('[data-ws-cycle]'));
    const cards = Array.from(document.querySelectorAll('[data-ws-plan]'));
    if (!buttons.length || !cards.length) return;
    const show = cycle => {
        buttons.forEach(button => {
            const selected = button.dataset.wsCycle === cycle;
            button.classList.toggle('is-selected', selected);
            button.setAttribute('aria-pressed', String(selected));
        });
        cards.forEach(card => {
            let cycles;
            try { cycles = JSON.parse(card.dataset.wsCycles); } catch { return; }
            const entry = cycles?.[cycle];
            if (!entry) return;
            card.querySelector('[data-ws-plan-amount]').textContent = entry.price;
            card.querySelector('[data-ws-plan-gst]').textContent = entry.gst;
            card.querySelector('[data-ws-plan-period]').textContent = entry.period;
            card.querySelector('[data-ws-plan-link]').href = entry.href;
        });
    };
    buttons.forEach(button => button.addEventListener('click', () => show(button.dataset.wsCycle)));
}

function initFaq() {
    document.querySelectorAll('[data-ws-faq]').forEach(item => {
        const button = item.querySelector('button[aria-controls]');
        const region = item.querySelector('[role="region"]');
        if (!button || !region) return;
        button.addEventListener('click', () => {
            const open = button.getAttribute('aria-expanded') !== 'true';
            const state = open ? 'open' : 'closed';
            button.setAttribute('aria-expanded', String(open));
            [item, button, button.parentElement, region].forEach(el => el.setAttribute('data-state', state));
            region.hidden = !open;
        });
    });
}

/* ---------------------------------------------------------------- Integrations */

function initMarquees() {
    const tracks = Array.from(document.querySelectorAll('.animate-marquee, .animate-marquee-reverse'));
    if (!tracks.length) return;
    const visible = new Set();
    const update = () => tracks.forEach(track => {
        track.style.setProperty('--integration-motion', visible.has(track) && !document.hidden ? 'running' : 'paused');
    });
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            entries.forEach(entry => { if (entry.isIntersecting) visible.add(entry.target); else visible.delete(entry.target); });
            update();
        }, { rootMargin: '80px 0px' });
        tracks.forEach(track => observer.observe(track));
    } else {
        tracks.forEach(track => visible.add(track));
        update();
    }
    document.addEventListener('visibilitychange', update);
}

function initIntegrationDirectory() {
    const directory = document.getElementById('integration-directory');
    const panel = document.getElementById('integration-info-panel');
    if (!directory || !panel) return;
    const cards = Array.from(directory.querySelectorAll('.integration-card'));
    const filters = Array.from(directory.querySelectorAll('button[aria-pressed]'));
    const count = directory.querySelector('[data-ws-integration-count]');
    const heading = panel.querySelector('.integration-info-title');
    const category = panel.querySelector('.integration-info-category');
    const logo = panel.querySelector('.integration-info-logo');
    const list = panel.querySelector('.integration-info-points');
    const hover = window.matchMedia('(hover: hover) and (pointer: fine)');
    let active = null;
    let pinned = false;
    let closeTimer = 0;

    function close(restoreFocus) {
        clearTimeout(closeTimer);
        const previous = active;
        if (restoreFocus && previous) previous.focus({ preventScroll: true });
        previous?.setAttribute('aria-expanded', 'false');
        active = null;
        pinned = false;
        panel.hidden = true;
    }
    function position() {
        if (!active || panel.hidden) return;
        const rect = active.getBoundingClientRect();
        if (rect.bottom < 0 || rect.top > innerHeight) { close(); return; }
        const margin = 12;
        const gap = 8;
        panel.style.maxHeight = Math.max(100, innerHeight - margin * 2) + 'px';
        const height = panel.offsetHeight;
        const width = panel.offsetWidth;
        const left = Math.max(margin, Math.min(rect.right - width, innerWidth - width - margin));
        const above = rect.top - margin - gap;
        const below = innerHeight - rect.bottom - margin - gap;
        let top;
        if (below >= height) top = rect.bottom + gap;
        else if (above >= height) top = rect.top - height - gap;
        else if (Math.max(above, below) >= 180) {
            panel.style.maxHeight = Math.max(above, below) + 'px';
            top = above >= below ? rect.top - panel.offsetHeight - gap : rect.bottom + gap;
        } else top = Math.max(margin, Math.min(rect.bottom + gap, innerHeight - height - margin));
        panel.style.left = left + 'px';
        panel.style.top = Math.max(margin, top) + 'px';
    }
    function open(button, pin) {
        clearTimeout(closeTimer);
        if (active === button && !panel.hidden) { if (pin) pinned = true; return; }
        active?.setAttribute('aria-expanded', 'false');
        active = button;
        pinned = pin;
        const card = button.closest('.integration-card');
        heading.textContent = card.querySelector('h3').textContent;
        category.textContent = card.dataset.category;
        logo.src = card.querySelector('img').getAttribute('src');
        list.replaceChildren(card.querySelector('template').content.cloneNode(true));
        button.setAttribute('aria-expanded', 'true');
        panel.hidden = false;
        panel.scrollTop = 0;
        position();
    }
    const scheduleClose = () => {
        clearTimeout(closeTimer);
        if (!pinned) closeTimer = setTimeout(() => { if (!pinned) close(); }, 180);
    };

    cards.forEach(card => {
        const button = card.querySelector('.integration-info-button');
        if (!button) return;
        button.addEventListener('pointerenter', () => { if (hover.matches && !pinned) open(button, false); });
        button.addEventListener('pointerleave', scheduleClose);
        button.addEventListener('focus', () => { if (active !== button && !pinned) open(button, false); });
        button.addEventListener('blur', () => { if (!pinned) scheduleClose(); });
        button.addEventListener('click', () => { if (active === button && pinned) close(); else open(button, true); });
    });
    panel.addEventListener('pointerenter', () => clearTimeout(closeTimer));
    panel.addEventListener('pointerleave', scheduleClose);
    panel.addEventListener('focusin', () => clearTimeout(closeTimer));
    panel.querySelector('.integration-info-close')?.addEventListener('click', () => close(true));
    document.addEventListener('pointerdown', event => {
        if (active && !panel.contains(event.target) && !event.target.closest('.integration-info-button')) close();
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && active) close(); });
    window.addEventListener('resize', position);
    window.addEventListener('scroll', position, { passive: true });

    if (filters.length >= 2) {
        const selectedClasses = filters[0].className;
        const plainClasses = filters[1].className;
        const filter = value => {
            close();
            filters.forEach(button => {
                const selected = button.textContent.trim() === value;
                button.setAttribute('aria-pressed', String(selected));
                button.className = selected ? selectedClasses : plainClasses;
            });
            let shown = 0;
            cards.forEach(card => {
                card.hidden = value !== 'All Integrations' && card.dataset.category !== value;
                if (!card.hidden) shown++;
            });
            if (count) count.textContent = String(shown);
        };
        filters.forEach(button => button.addEventListener('click', () => filter(button.textContent.trim())));

        const followHash = () => {
            const card = cards.find(item => '#' + item.id === location.hash);
            if (!card) return;
            filter('All Integrations');
            card.scrollIntoView({ block: 'center' });
            const button = card.querySelector('.integration-info-button');
            if (button) open(button, true);
        };
        window.addEventListener('hashchange', followHash);
        if (location.hash) requestAnimationFrame(followHash);
    }
}

/* ---------------------------------------------------------------- Sections fade in as they are reached */

function initSectionReveal() {
    if (!('IntersectionObserver' in window) || reducedMotion.matches) return;
    document.documentElement.classList.add('has-reveal-js');
    const skip = ['product-video', 'sales-capabilities', 'product-showcase'];
    const targets = Array.from(document.querySelectorAll('main section')).filter((section, i) =>
        i !== 0 && !skip.includes(section.id) && section.getBoundingClientRect().top > innerHeight * 0.96);
    if (!targets.length) return;
    const observer = new IntersectionObserver(entries => {
        entries.forEach(entry => {
            if (!entry.isIntersecting) return;
            entry.target.setAttribute('data-reveal', 'shown');
            observer.unobserve(entry.target);
        });
    }, { threshold: 0.04, rootMargin: '60px 0px 40px 0px' });
    targets.forEach(section => {
        section.setAttribute('data-reveal', 'hidden');
        observer.observe(section);
    });
    // A fast jump with the scrollbar can skip the observer: sweep once the scrolling stops.
    let sweep = 0;
    window.addEventListener('scroll', () => {
        clearTimeout(sweep);
        sweep = setTimeout(() => {
            targets.forEach(section => {
                if (section.getAttribute('data-reveal') === 'hidden' && section.getBoundingClientRect().top < innerHeight * 1.15) {
                    section.setAttribute('data-reveal', 'shown');
                    observer.unobserve(section);
                }
            });
        }, 180);
    }, { passive: true });
}

function boot() {
    // One broken section must not stop the rest of the page from working.
    [initHeader, initContact, initCounters, initScrollVideo, initCapabilities, initShowcase, initWorkflow,
        initPricingCycles, initFaq, initMarquees, initIntegrationDirectory, initSectionReveal].forEach(init => {
        try { init(); } catch (error) { console.error(error); }
    });
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
else boot();
