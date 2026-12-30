import { drawSkeleton, rememberShape } from './page-skeleton';
import { finishProgress, startProgress } from './page-progress';
import { chooseTab, hasSectionOutline, hideSectionOutline, holdScroll, keepTabs, restoreTab, showSectionOutline, showTabs, tabFor, tabsPlace } from './page-tabs';

export function initializeSidebarScroll() {
    const navigation = document.querySelector('.sidebar > .navigation');
    if (!navigation) return;

    const key = `atelier:sidebar-scroll:${document.body.dataset.panel}`;

    function save() {
        if (!navigation.clientHeight) return;
        try {
            sessionStorage.setItem(key, String(navigation.scrollTop));
        } catch {
            // Navigation remains usable when browser storage is unavailable.
        }
    }

    function revealActive() {
        if (!navigation.clientHeight) return;
        const active = navigation.querySelector('[aria-current="page"]');
        if (!active) return;
        const bounds = navigation.getBoundingClientRect();
        const item = active.getBoundingClientRect();
        if (item.top < bounds.top || item.bottom > bounds.bottom) {
            navigation.scrollTop += item.top - bounds.top - (bounds.height - item.height) / 2;
        }
    }

    function restore() {
        if (!navigation.clientHeight) return;
        try {
            const stored = sessionStorage.getItem(key);
            const top = stored === null ? 0 : Number(stored);
            if (Number.isFinite(top) && top >= 0) navigation.scrollTop = top;
        } catch {
            // Active-link visibility also works without stored preferences.
        }
        revealActive();
    }

    requestAnimationFrame(restore);
    navigation.addEventListener('click', save, { capture: true });
    document.addEventListener('toggle', (event) => {
        const opened = event.target;
        if (!(opened instanceof HTMLDetailsElement) || !opened.open || !opened.classList.contains('nav-category')) {
            return;
        }
        const host = opened.closest('[data-accordion-nav]');
        if (!host) return;
        host.querySelectorAll('details.nav-category[open]').forEach((sibling) => {
            if (sibling !== opened) sibling.open = false;
        });
    }, true);
    window.addEventListener('pagehide', save);
    window.addEventListener('pageshow', restore);
    window.addEventListener('resize', revealActive);
}

/** @param {{keepContent?: boolean}} options keepContent leaves what is shown in place until the new content is there */
export async function loadDrawerFragment(dialog, trigger, { keepContent = false } = {}) {
    const content = dialog.querySelector('[data-drawer-fragment]');
    const rawUrl = trigger?.dataset.drawerUrl ?? content?.dataset.drawerFragment;
    if (!content || !rawUrl) return;
    let parsedUrl;
    try {
        parsedUrl = new URL(rawUrl, window.location.origin);
    } catch {
        return;
    }
    if (parsedUrl.origin !== window.location.origin) return;
    const url = parsedUrl.href;
    if (content.dataset.loadedUrl === url || content.dataset.pendingUrl === url) return;
    const { drawerTitle: title, drawerNote: note } = trigger?.dataset ?? {};
    if (title) dialog.querySelector('.drawer-heading h2').textContent = title;
    if (note) dialog.querySelector('.drawer-heading p').textContent = note;

    content.dataset.pendingUrl = url;
    delete content.dataset.loadedUrl;
    content.setAttribute('aria-busy', 'true');
    const status = document.createElement('p');
    status.className = 'muted';
    status.setAttribute('role', 'status');
    status.textContent = 'Loading…';
    if (!keepContent) content.replaceChildren(status);
    try {
        const response = await fetch(url, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store', redirect: 'error' });
        if (!response.ok) throw new Error('Drawer request failed');
        const markup = await response.text();
        if (content.dataset.pendingUrl === url) {
            const doc = new DOMParser().parseFromString(markup, 'text/html');
            doc.querySelectorAll('script, iframe, object, embed, base, meta').forEach(node => node.remove());
            doc.querySelectorAll('*').forEach(el => {
                for (const attr of [...el.attributes]) {
                    const name = attr.name.toLowerCase();
                    if (name.startsWith('on') || ((name === 'href' || name === 'src' || name === 'action') && /^\s*javascript:/i.test(attr.value))) {
                        el.removeAttribute(attr.name);
                    }
                }
            });
            content.replaceChildren(...doc.body.childNodes);
            content.dataset.loadedUrl = url;
            content.dispatchEvent(new CustomEvent('drawer:loaded', { bubbles: true }));
        }
    } catch {
        if (content.dataset.pendingUrl === url) {
            status.textContent = 'Could not load this panel. Close it and try again.';
            content.replaceChildren(status);
        }
    } finally {
        if (content.dataset.pendingUrl === url) {
            content.removeAttribute('aria-busy');
            delete content.dataset.pendingUrl;
        }
    }
}

/**
 * A form in a drawer over a popup of the dashboard: the page that comes after the save has the popup closed.
 * The returned function opens it again there, with its new rows.
 */
function popupUnder(form) {
    const popup = document.querySelector('dialog.wd-popup[open]');
    const drawerUrl = popup?.querySelector('[data-drawer-fragment]')?.dataset.loadedUrl;
    if (!drawerUrl || popup.contains(form)) return null;
    const dataset = {
        drawerUrl,
        drawerTitle: popup.querySelector('.drawer-heading h2').textContent,
        drawerNote: popup.querySelector('.drawer-heading p').textContent,
    };
    return () => {
        const again = document.getElementById(popup.id);
        if (!again) return;
        again.showModal();
        void loadDrawerFragment(again, { dataset });
    };
}

export function preparePanelNavigation(dialog) {
    const mobile = dialog.querySelector('[data-mobile-navigation]');
    const search = dialog.querySelector('[data-page-search-results]');
    const destination = mobile ?? search;
    if (!destination || destination.childElementCount) return;

    const sidebar = document.querySelector('.sidebar > .navigation');
    if (!sidebar) return;

    if (mobile) {
        mobile.append(sidebar.cloneNode(true));
    } else {
        const links = Array.from(sidebar.querySelectorAll('a.nav-link'), link => link.cloneNode(true));
        search.append(...links);
    }
}

export function initializePanelLoading() {
    const main = document.querySelector('main.content');
    if (!main) return;

    const FRESH_TTL_MS = 15000;
    const STALE_TTL_MS = 300000;
    const MAX_CACHE = 32;
    const HOVER_INTENT_MS = 140;
    // A page that arrives sooner than this replaces the old one directly, without an outline in between.
    const SKELETON_DELAY_MS = 260;
    // Between two tabs the page stays, so its outline waits longer: most sections are there before it.
    const TAB_OUTLINE_DELAY_MS = 600;
    const NON_SOFT_PATH_RE = /\.(csv|pdf|webp|png|jpe?g|gif|zip|ico)$/i;
    const NON_SOFT_SEGMENT_RE = /(^|\/)(download|export|logout|login|register|reset-password|confirm-access|reveal-access|files|attachments)(\/|$)/i;
    const SOFT_LINK_SELECTOR = '.sidebar a.nav-link, #mobile-navigation a.nav-link, .bottom-nav a, .header-breadcrumb a, .topbar-help-btn, .notify-menu-popover a[href], .account-menu-popover a[href], main#main a[href], [data-live-search-results] a[href], [data-page-search-results] a[href], #switch-project a[href]';

    const pageCache = new Map();
    const inflight = new Map();
    let activeController = null;
    let activeNavUrl = null;
    let prefetchController = null;
    let prefetchUrl = null;
    let hoverTimer = null;
    let navSeq = 0;
    let skeletonTimer = null;
    let renderedUrl = window.location.href;
    // The address bar already shows a page that is still loading (see showAddressNow).
    let addressAhead = false;

    // A press on a link starts loading its page before the button is released. Loading on hover is only for
    // real servers: the single-threaded development server (a port in the address) finishes every request it
    // was sent, so pages the pointer only passed over would hold up the one that was chosen.
    const prefetchOnPress = !navigator.connection?.saveData;
    const prefetchOnHover = prefetchOnPress && window.location.port === '';

    const seedInitialPageCache = () => {
        const currentBody = main.querySelector('[data-panel-body]');
        if (!currentBody) return;
        const cleanUrl = window.location.href.split('#')[0];
        const wrapper = document.createElement('div');
        const titleEl = document.createElement('title');
        titleEl.textContent = document.title;
        wrapper.append(titleEl);
        const bc = document.querySelector('.header-breadcrumb');
        if (bc) wrapper.append(bc.cloneNode(true));
        const wh = document.querySelector('.workspace-header');
        const cb = wh?.querySelector('.context-bar');
        if (cb) {
            const whClone = document.createElement('div');
            whClone.className = 'workspace-header';
            whClone.append(cb.cloneNode(true));
            wrapper.append(whClone);
        }
        const mainClone = main.cloneNode(false);
        mainClone.append(currentBody.cloneNode(true));
        wrapper.append(mainClone);
        pageCache.set(cleanUrl, {
            fallback: false,
            html: wrapper.innerHTML,
            finalUrl: cleanUrl,
            at: Date.now(),
        });
    };
    seedInitialPageCache();

    const isSoftNavEligible = link => {
        if (!link || link.target || link.hasAttribute('download') || link.hasAttribute('data-no-soft-nav') || link.hasAttribute('data-template-link') || link.hasAttribute('data-dialog-open') || link.hasAttribute('data-sv-modal-open') || link.hasAttribute('data-sv-modal-nav') || link.closest('#sv-workspace-modal')) {
            return null;
        }
        const rawHref = link.getAttribute('href') || '';
        if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('mailto:') || rawHref.startsWith('tel:') || rawHref.startsWith('javascript:')) {
            return null;
        }
        try {
            const parsed = new URL(link.href, window.location.origin);
            if (parsed.origin !== window.location.origin) return null;
            if (parsed.pathname === window.location.pathname && parsed.search === window.location.search && parsed.hash) return null;
            if (NON_SOFT_PATH_RE.test(parsed.pathname) || NON_SOFT_SEGMENT_RE.test(parsed.pathname)) return null;
            if (parsed.searchParams.has('export') || parsed.searchParams.has('signature')) return null;
            return parsed.href;
        } catch {
            return null;
        }
    };

    const normalizeUrl = raw => {
        try {
            const parsed = new URL(raw, window.location.origin);
            if (parsed.origin !== window.location.origin) return null;
            if (NON_SOFT_PATH_RE.test(parsed.pathname) || NON_SOFT_SEGMENT_RE.test(parsed.pathname)) return null;
            return parsed.href;
        } catch {
            return null;
        }
    };

    const fetchPageHtml = async (url, signal, isPrefetch = false, forceNetwork = false) => {
        const cleanUrl = url.split('#')[0];
        const now = Date.now();
        if (!forceNetwork) {
            const cached = pageCache.get(cleanUrl);
            if (cached && now - cached.at < FRESH_TTL_MS) {
                return cached;
            }
        }
        const existing = inflight.get(cleanUrl);
        if (existing && !existing.signal?.aborted) {
            return existing.promise;
        }
        if (existing) {
            inflight.delete(cleanUrl);
        }
        const headers = {
            Accept: 'text/html',
            'X-Panel-Fragment': '1',
        };
        if (isPrefetch) {
            headers['X-Panel-Prefetch'] = '1';
        }
        const promise = fetch(cleanUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers,
            signal,
        }).then(async response => {
            const contentType = response.headers.get('content-type') || '';
            if (!response.ok || !contentType.includes('text/html')) {
                return { fallback: true, finalUrl: response.url || url };
            }
            const html = await response.text();
            const entry = { fallback: false, html, finalUrl: response.url || cleanUrl, at: Date.now() };
            if (pageCache.size >= MAX_CACHE) {
                const oldestKey = pageCache.keys().next().value;
                if (oldestKey) pageCache.delete(oldestKey);
            }
            pageCache.set(cleanUrl, entry);
            if (entry.finalUrl !== cleanUrl) {
                pageCache.set(entry.finalUrl, entry);
            }
            return entry;
        });
        const record = { promise, signal };
        const cleanupInflight = () => {
            if (inflight.get(cleanUrl) === record) {
                inflight.delete(cleanUrl);
            }
        };
        inflight.set(cleanUrl, record);
        promise.then(cleanupInflight, cleanupInflight);
        return promise;
    };

    const hideSkeleton = () => {
        window.clearTimeout(skeletonTimer);
        const body = main.querySelector('[data-panel-body]');
        const loader = main.querySelector('[data-panel-loading]');
        hideSectionOutline();
        if (!body || !loader) return;
        body.hidden = false;
        loader.hidden = true;
        main.removeAttribute('aria-busy');
    };

    // Another tab of the same page: only its section is waited for (page-tabs.js).
    const showSectionSoon = url => {
        window.clearTimeout(skeletonTimer);
        if (!hasSectionOutline()) hideSkeleton();
        main.setAttribute('aria-busy', 'true');
        if (hasSectionOutline()) showSectionOutline(url);
        else skeletonTimer = window.setTimeout(() => showSectionOutline(url), TAB_OUTLINE_DELAY_MS);
    };

    // The old page stays until the new one is late; then the outline of the new page takes its place.
    const showSkeletonSoon = (url, label = '') => {
        window.clearTimeout(skeletonTimer);
        main.setAttribute('aria-busy', 'true');
        const body = main.querySelector('[data-panel-body]');
        const loader = main.querySelector('[data-panel-loading]');
        if (!body || !loader) return;
        const show = () => {
            loader.querySelector('[data-panel-loading-title]').textContent = label ? `Loading ${label}…` : 'Loading page…';
            drawSkeleton(loader.querySelector('[data-panel-skeleton]'), url);
            body.hidden = true;
            loader.hidden = false;
            window.scrollTo({ top: 0, behavior: 'instant' });
        };
        // Another page was chosen while the outline of the first one is already on screen.
        if (loader.hidden) skeletonTimer = window.setTimeout(show, SKELETON_DELAY_MS);
        else show();
    };

    const rememberPage = () => {
        const url = renderedUrl;
        window.setTimeout(() => {
            const body = main.querySelector('[data-panel-body]');
            if (body && !body.hidden && url === renderedUrl) rememberShape(body, url);
        }, 400);
    };
    rememberPage();

    const syncSidebarState = finalUrl => {
        const target = new URL(finalUrl, window.location.origin);
        const normalizeKind = url => {
            const k = url.searchParams.get('kind') || '';
            return k === 'lead' ? '' : k;
        };
        const stripPanelPrefix = pathname => {
            if (pathname === '/saas-admin' || pathname === '/app') return '/';
            if (pathname.startsWith('/saas-admin/')) return pathname.slice('/saas-admin'.length);
            if (pathname.startsWith('/app/')) return pathname.slice('/app'.length);
            return pathname;
        };
        const matchesPath = (linkUrl, currentUrl) => {
            const lp = stripPanelPrefix(linkUrl.pathname);
            const tp = stripPanelPrefix(currentUrl.pathname);
            if (lp === '/call-questionnaires') {
                return tp.startsWith('/call-questionnaires') || (tp.startsWith('/lead-forms') && normalizeKind(currentUrl) === 'questionnaire');
            }
            if (lp === '/lead-forms') {
                if (tp === '/lead-forms/popup-designer') return false;
                return tp.startsWith('/lead-forms') && normalizeKind(currentUrl) === normalizeKind(linkUrl);
            }
            if (lp === '/boq-builder') {
                return tp === '/boq-builder' || tp === '/boqs' || tp.startsWith('/boqs/');
            }
            if (lp === '/todays-work') {
                return tp.startsWith('/todays-work') || tp === '/work' || tp.startsWith('/work/');
            }
            if (lp === '/rate-catalogue') {
                return tp.startsWith('/rate-catalogue') || tp === '/catalogue' || tp.startsWith('/catalogue/items');
            }
            if (lp === '/catalogue/categories') {
                return tp === '/catalogue/categories' || tp === '/taxonomy' || tp.startsWith('/taxonomy/');
            }
            if (lp === '/support-tickets' || lp === '/support/tickets') {
                return tp.startsWith('/support/tickets') || tp.startsWith('/support-tickets') || tp.startsWith('/tickets');
            }
            if (lp === '/support/help' || lp === '/help') {
                return tp === '/support/help' || tp === '/help';
            }
            if (lp === '/support/announcements' || lp === '/announcements') {
                return tp === '/support/announcements' || tp === '/announcements';
            }
            if (lp === '/account/security' || lp === '/security') {
                return tp === '/account/security' || tp === '/security';
            }
            if (lp === '/account/billing') {
                return tp.startsWith('/account/billing') || tp.startsWith('/billing');
            }
            if (lp === '/payments' || lp === '/finance/payments') {
                if (tp === '/payments/manual' || tp.startsWith('/payments/manual/') || tp === '/finance/manual-payments' || tp.startsWith('/finance/manual-payments/')) {
                    return false;
                }
                return tp === '/payments' || tp === '/finance/payments';
            }
            if (lp === '/payments/manual' || lp === '/finance/manual-payments') {
                return tp === '/payments/manual' || tp.startsWith('/payments/manual/') || tp === '/finance/manual-payments' || tp.startsWith('/finance/manual-payments/');
            }
            if (lp === '/invoices' || lp === '/finance/invoices') {
                return tp === '/invoices' || tp.startsWith('/invoices/') || tp === '/finance/invoices' || tp.startsWith('/finance/invoices/');
            }
            if (lp === '/reports/cost-margins' || lp === '/cost-reports') {
                return tp === '/reports/cost-margins' || tp.startsWith('/reports/cost-margins/') || tp === '/cost-reports';
            }
            if (lp === '/reports' || lp === '/finance/reports') {
                // Cost reports live under /reports/cost-margins but are their own sidebar entry.
                if (tp === '/reports/cost-margins' || tp.startsWith('/reports/cost-margins/')) {
                    return false;
                }
                return tp === '/reports' || tp.startsWith('/reports/') || tp === '/finance/reports' || tp.startsWith('/finance/reports/');
            }
            if (lp === '/archive') {
                return tp === '/archive' || tp.startsWith('/archive/') || (tp === '/leads' && currentUrl.searchParams.get('view') === 'archived');
            }
            if (lp === '/leads') {
                if (tp === '/leads' && currentUrl.searchParams.get('view') === 'archived') {
                    return false;
                }
                return tp === '/leads' || tp.startsWith('/leads/');
            }
            if (lp === '/') {
                return tp === '/' || tp === '/dashboard';
            }
            return tp === lp || tp.startsWith(`${lp}/`);
        };
        const matched = [];
        document.querySelectorAll('.sidebar a.nav-link, #mobile-navigation a.nav-link, .bottom-nav a').forEach(link => {
            link.removeAttribute('data-navigation-pending');
            const parsed = new URL(link.href, window.location.origin);
            if (matchesPath(parsed, target)) {
                matched.push({ link, path: stripPanelPrefix(parsed.pathname).replace(/\/+$/, '') || '/' });
            } else {
                link.removeAttribute('aria-current');
            }
        });
        // Only the most specific entry stays active: a parent path (e.g. /reports) must not
        // light up together with its own child entry (e.g. /reports/cost-margins).
        matched.forEach(entry => {
            const shadowed = entry.path !== '/' && matched.some(other => other.path !== entry.path && other.path.startsWith(`${entry.path}/`));
            if (shadowed) {
                entry.link.removeAttribute('aria-current');
                return;
            }
            entry.link.setAttribute('aria-current', 'page');
            const parentCat = entry.link.closest('details.nav-category');
            if (parentCat) {
                parentCat.open = true;
            }
        });
    };

    // Every answer has new request keys in its forms; alone they are no reason to draw the page again.
    const sameContent = (a, b) => {
        const withoutKeys = html => html.replace(/name="request_key" value="[^"]*"/g, '');
        return withoutKeys(a) === withoutKeys(b);
    };

    const revalidateInBackground = (cleanUrl, previousHtml, expectedSeq) => {
        const controller = new AbortController();
        fetchPageHtml(cleanUrl, controller.signal, true, true)
            .then(fresh => {
                if (expectedSeq !== navSeq || fresh.fallback || sameContent(fresh.html, previousHtml)) return;
                if (window.location.href.split('#')[0] !== cleanUrl) return;
                if (document.querySelector('dialog[open]')) return;
                const activeEl = document.activeElement;
                if (activeEl && main.contains(activeEl) && /^(INPUT|TEXTAREA|SELECT)$/.test(activeEl.tagName)) return;
                const scrollY = window.scrollY;
                applyDocumentSwap(fresh.html, window.location.href, false, true);
                window.scrollTo({ top: scrollY, behavior: 'instant' });
            })
            .catch(() => {
                // Keep stale cached view visible when background revalidation fails.
            });
    };

    const retainAnalyticsPlots = (currentBody, nextBody) => {
        const nextCharts = [...nextBody.querySelectorAll('[data-analytics-chart]')];
        for (const section of currentBody.querySelectorAll('[data-analytics-chart]')) {
            const plot = section.querySelector('.analytics-chart:not([hidden])');
            const canvas = plot?.querySelector('canvas');
            if (!canvas) continue;

            const nextSection = nextCharts.find(chart => chart.dataset.analyticsChart === section.dataset.analyticsChart);
            const nextPlot = nextSection?.querySelector('[data-analytics-count]') ? nextSection.querySelector('.analytics-chart') : null;
            const nextCanvas = nextPlot?.querySelector('canvas');
            if (!nextCanvas) {
                canvas.dispatchEvent(new Event('analytics:dispose'));
                continue;
            }

            canvas.dataset.analyticsSeries = nextCanvas.dataset.analyticsSeries || '';
            canvas.setAttribute('aria-label', nextCanvas.getAttribute('aria-label') || '');
            nextPlot.replaceWith(plot);
        }
    };

    const applyDocumentSwap = (html, finalUrl, pushHistory, preserveScroll = false, allowReload = true) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const nextMain = doc.querySelector('main#main');
        const nextBody = nextMain?.querySelector('[data-panel-body]');
        const currentBody = main.querySelector('[data-panel-body]');
        if (!nextMain || !nextBody || !currentBody) {
            if (allowReload) window.location.href = finalUrl;
            return false;
        }
        // A newer build was deployed while this tab was open: its stylesheet is not on this
        // page, so load the page fully once instead of showing new markup with old CSS.
        const nextAssets = nextMain.getAttribute('data-asset-version');
        const currentAssets = main.getAttribute('data-asset-version');
        if (nextAssets && currentAssets && nextAssets !== currentAssets) {
            if (allowReload) window.location.href = finalUrl;
            return false;
        }

        // Preserve any modal open state cleanly before swap
        const dialogScope = preserveScroll ? currentBody : document;
        dialogScope.querySelectorAll('dialog[open]').forEach(dialog => dialog.close());

        const reportScrollY = preserveScroll && workspacePath(window.location.href) === '/reports' && workspacePath(finalUrl) === '/reports'
            ? window.scrollY : null;
        const place = preserveScroll ? tabsPlace() : null;
        retainAnalyticsPlots(currentBody, nextBody);
        currentBody.replaceWith(nextBody);
        const nextView = nextMain.getAttribute('data-v28-view');
        if (nextView !== null) {
            main.setAttribute('data-v28-view', nextView);
        } else {
            main.removeAttribute('data-v28-view');
        }

        const nextTitle = doc.querySelector('title')?.textContent;
        if (nextTitle) document.title = nextTitle;

        const nextBreadcrumb = doc.querySelector('.header-breadcrumb .breadcrumb');
        const currentBreadcrumb = document.querySelector('.header-breadcrumb .breadcrumb');
        if (nextBreadcrumb && currentBreadcrumb) {
            currentBreadcrumb.replaceWith(nextBreadcrumb);
        }

        const headerWrap = document.querySelector('.workspace-header');
        const nextContextBar = doc.querySelector('.workspace-header .context-bar');
        const currentContextBar = headerWrap?.querySelector('.context-bar');
        if (nextContextBar && currentContextBar) {
            currentContextBar.replaceWith(nextContextBar);
        } else if (nextContextBar && headerWrap) {
            headerWrap.append(nextContextBar);
        } else if (!nextContextBar && currentContextBar) {
            currentContextBar.remove();
        }

        if (pushHistory && finalUrl !== window.location.href) {
            // The address was already moved on the click: a redirect only corrects that entry.
            window.history[addressAhead ? 'replaceState' : 'pushState']({ softNav: true, url: finalUrl }, '', finalUrl);
        }
        if (pushHistory) addressAhead = false;

        hideSkeleton();
        finishProgress();
        renderedUrl = finalUrl;
        rememberPage();
        syncSidebarState(finalUrl);
        if (reportScrollY !== null) {
            holdScroll(reportScrollY);
        } else if (!preserveScroll) {
            const hashIdx = finalUrl.indexOf('#');
            if (hashIdx !== -1) {
                const anchor = document.getElementById(finalUrl.slice(hashIdx + 1));
                if (anchor) {
                    anchor.scrollIntoView({ behavior: 'instant' });
                } else {
                    window.scrollTo({ top: 0, behavior: 'instant' });
                }
            } else {
                window.scrollTo({ top: 0, behavior: 'instant' });
            }
        }
        document.dispatchEvent(new CustomEvent('panel:navigated', { detail: { url: finalUrl } }));
        keepTabs(place);
        return true;
    };

    const workspacePath = (url) => new URL(url, window.location.origin).pathname.replace(/^\/(app|saas-admin)(?=\/)/, '');

    const filterView = (url) => {
        const path = workspacePath(url);
        if (['/', '/dashboard', '/crm-overview'].includes(path)) return 'dashboard';
        if (['/todays-work', '/work'].includes(path)) return 'work';
        return path;
    };

    // The same page with another filter, tab or page number: what is on screen stays until the answer is there.
    const isRefinement = (url, from = addressAhead ? renderedUrl : window.location.href) => filterView(url) === filterView(from);

    const prefersInlineUpdate = (url) =>
        document.body.dataset.panel === 'workspace'
        && ['/reports', '/follow-ups', '/todays-work', '/work', '/worked-leads', '/activity-log'].includes(workspacePath(url));

    const notifyInlineFailure = () => {
        main.querySelector('[data-panel-navigation-error]')?.remove();
        const notice = document.createElement('p');
        notice.dataset.panelNavigationError = '';
        notice.className = 'notice notice-error';
        notice.role = 'alert';
        notice.textContent = 'Could not update this view. Try again.';
        const tabs = main.querySelector('[data-page-tabs]');
        if (tabs) tabs.after(notice);
        else main.querySelector('[data-panel-body]')?.prepend(notice);
    };

    // A click shows its address at once, so the person sees where they are going while the page
    // loads. A second click before the first page arrives reuses that history entry.
    const showAddressNow = (target) => {
        if (target === window.location.href) return;
        window.history[addressAhead ? 'replaceState' : 'pushState']({ softNav: true, url: target }, '', target);
        addressAhead = true;
    };

    // The page did not load and the old one stays on screen: the address goes back to it.
    const restoreAddress = () => {
        if (!addressAhead) return;
        window.history.replaceState({ softNav: true, url: renderedUrl }, '', renderedUrl);
        addressAhead = false;
    };

    // What was asked for did not come: the page on screen stays, with its own address and tab.
    const stayHere = (tell = true) => {
        restoreAddress();
        restoreTab();
        if (tell) notifyInlineFailure();
    };

    const navigateSoft = async (url, label, { pushHistory = true, forceNetwork = false, refinement = false } = {}) => {
        const seq = ++navSeq;
        const inline = refinement || prefersInlineUpdate(url);
        const previousUrl = new URL(window.location.href);
        const targetUrl = new URL(url);
        const sameReport = workspacePath(renderedUrl) === '/reports' && workspacePath(targetUrl) === '/reports';
        const tab = tabFor(url);
        const otherTab = tab !== null && !refinement;
        const preserveScroll = otherTab ? !targetUrl.hash
            : inline && (refinement || previousUrl.pathname === targetUrl.pathname) && (!targetUrl.hash || sameReport);
        const cleanUrl = url.split('#')[0];
        const hashSuffix = url.includes('#') ? `#${url.split('#')[1]}` : '';
        window.clearTimeout(hoverTimer);
        if (tab) chooseTab(tab);
        if (otherTab) document.querySelectorAll('dialog[open]').forEach(dialog => dialog.close());

        // Stale-While-Revalidate instant swap: if visited within 5 minutes, render in 0ms without skeleton!
        const securityPage = /\/(?:account\/)?security\/?$/.test(new URL(cleanUrl, location.href).pathname);
        const cached = forceNetwork || inline || securityPage ? null : pageCache.get(cleanUrl);
        const now = Date.now();
        if (cached && !cached.fallback && now - cached.at < STALE_TTL_MS) {
            if (activeController && activeNavUrl && activeNavUrl !== cleanUrl) {
                inflight.delete(activeNavUrl);
                activeController.abort();
            }
            activeNavUrl = null;
            activeController = null;
            applyDocumentSwap(cached.html, (cached.finalUrl || cleanUrl) + hashSuffix, pushHistory, preserveScroll);
            if (now - cached.at >= FRESH_TTL_MS) {
                revalidateInBackground(cleanUrl, cached.html, seq);
            }
            return;
        }

        // If a prefetch for a different URL is running, abort & evict it synchronously; if it matches our target URL, promote it to activeController so hover events can never abort it!
        if (activeController && activeNavUrl && activeNavUrl !== cleanUrl) {
            inflight.delete(activeNavUrl);
            activeController.abort();
        }
        if (prefetchController && prefetchUrl === cleanUrl && !prefetchController.signal.aborted) {
            activeController = prefetchController;
            prefetchController = null;
            prefetchUrl = null;
        } else {
            if (prefetchController) {
                if (prefetchUrl) inflight.delete(prefetchUrl);
                prefetchController.abort();
                prefetchController = null;
                prefetchUrl = null;
            }
            if (!activeController || activeController.signal.aborted || activeNavUrl !== cleanUrl) {
                activeController = new AbortController();
            }
        }
        activeNavUrl = cleanUrl;
        if (pushHistory && (addressAhead || workspacePath(renderedUrl) !== workspacePath(targetUrl))) {
            showAddressNow(cleanUrl + hashSuffix);
        }
        startProgress();
        if (isRefinement(url, renderedUrl) && inline) {
            hideSkeleton();
            main.setAttribute('aria-busy', 'true');
        } else if (otherTab) {
            showSectionSoon(cleanUrl);
        } else {
            syncSidebarState(cleanUrl);
            showSkeletonSoon(cleanUrl, label);
        }

        try {
            const result = await fetchPageHtml(cleanUrl, activeController.signal, false, forceNetwork || inline);
            if (seq !== navSeq) return;
            if (result.fallback) {
                if (inline) {
                    stayHere();
                    return;
                }
                window.location.href = (result.finalUrl || cleanUrl) + hashSuffix;
                return;
            }
            if (!applyDocumentSwap(result.html, result.finalUrl + hashSuffix, pushHistory, preserveScroll, !inline) && inline) {
                const destination = new URL(result.finalUrl, window.location.origin);
                if (destination.origin === window.location.origin && destination.pathname.endsWith('/login')) {
                    window.location.assign(destination.href);
                    return;
                }
                stayHere();
            }
        } catch (err) {
            if (seq !== navSeq) return;
            if (inline || otherTab) {
                stayHere(err?.name !== 'AbortError');
                return;
            }
            hideSkeleton();
            window.location.href = url;
        } finally {
            if (seq === navSeq) {
                if (inline || otherTab) {
                    hideSkeleton();
                    finishProgress();
                }
                activeNavUrl = null;
                activeController = null;
            }
        }
    };

    const clearAllCaches = () => {
        pageCache.clear();
        document.querySelectorAll('[data-drawer-fragment]').forEach(el => {
            delete el.dataset.loadedUrl;
        });
    };

    document.addEventListener('panel:invalidate-cache', clearAllCaches);

    // Mutations opt in individually. Laravel still owns authorization, validation and redirects.
    const submitFragment = async (form, submitter, url) => {
        const data = new FormData(form);
        if (submitter?.name) data.append(submitter.name, submitter.value);
        const buttons = [...form.elements].filter(control => control.type === 'submit' && !control.disabled);
        const currentUrl = window.location.href;
        const seq = ++navSeq;
        // Such a form explains a refused save itself, next to what was typed.
        const explainsErrors = form.hasAttribute('data-panel-errors');
        const reopenPopup = popupUnder(form);
        let failure = null;
        activeController?.abort();
        prefetchController?.abort();
        pageCache.clear();
        form.dataset.panelSubmitting = '1';
        startProgress();
        form.setAttribute('aria-busy', 'true');
        buttons.forEach(button => { button.disabled = true; });
        form.querySelector('[data-panel-submit-error]')?.remove();
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                body: data,
                headers: { Accept: 'text/html', 'X-Panel-Fragment': '1', ...(explainsErrors ? { 'X-Panel-Errors': 'json' } : {}) },
            });
            if (seq !== navSeq || window.location.href !== currentUrl || !form.isConnected) return;
            failure = {
                status: response.status,
                retryAfter: Number(response.headers.get('Retry-After')) || 0,
                signedOut: response.redirected && new URL(response.url).pathname.endsWith('/login'),
            };
            const html = await response.text();
            const location = response.headers.get('X-Panel-Location');
            const destination = new URL(location || response.url, response.url);
            // Saved, even if the page that came back cannot be shown here, as after a new release.
            if (response.ok && location && destination.origin === window.location.origin) failure.savedAt = destination.href;
            if (!response.ok || (!response.redirected && !location) || destination.origin !== window.location.origin
                || !response.headers.get('content-type')?.includes('text/html') || failure.signedOut) {
                if (explainsErrors && response.headers.get('content-type')?.includes('json')) failure.data = JSON.parse(html);
                throw new Error('Unexpected form response');
            }
            clearAllCaches();
            if (!applyDocumentSwap(html, destination.href, true, Boolean(location) || prefersInlineUpdate(destination.href), false)) {
                throw new Error('Unexpected destination');
            }
            reopenPopup?.();
            failure = null;
        } catch {
            if (!form.isConnected) return;
            failure ??= { status: 0 };
            if (explainsErrors) return;
            const notice = document.createElement('p');
            notice.dataset.panelSubmitError = '';
            notice.className = 'field-error';
            notice.setAttribute('role', 'alert');
            notice.textContent = 'Could not confirm the update. Refresh and check the result before trying again.';
            form.append(notice);
            notice.scrollIntoView({ block: 'nearest' });
        } finally {
            if (seq === navSeq) finishProgress();
            form.removeAttribute('aria-busy');
            delete form.dataset.panelSubmitting;
            buttons.forEach(button => { button.disabled = false; });
            if (failure && explainsErrors && form.isConnected) form.dispatchEvent(new CustomEvent('panel:submit-failed', { detail: failure }));
        }
    };

    // Soft-handle same-origin filters and opted-in forms.

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const method = (event.submitter?.getAttribute('formmethod') || form.getAttribute('method') || 'get').toLowerCase();
        if (event.defaultPrevented || form.target || form.hasAttribute('data-no-soft-nav') || form.closest('#sv-workspace-modal')) return;
        const rawAction = event.submitter?.getAttribute('formaction') || form.getAttribute('action') || window.location.pathname;
        let parsed;
        try {
            parsed = new URL(rawAction, window.location.origin);
        } catch {
            return;
        }
        if (parsed.origin !== window.location.origin) return;
        if (NON_SOFT_PATH_RE.test(parsed.pathname) || NON_SOFT_SEGMENT_RE.test(parsed.pathname)) return;
        if (method !== 'get') {
            if (method !== 'post' || !form.hasAttribute('data-panel-mutation') || !main.contains(form)) {
                clearAllCaches();
                // The browser sends this form itself, unless another script takes it over. If the answer is
                // a file, this page stays, so the line does not wait for ever.
                window.setTimeout(() => {
                    if (event.defaultPrevented) return;
                    startProgress();
                    window.setTimeout(finishProgress, 15000);
                });
                return;
            }
            event.preventDefault();
            if (!form.dataset.panelSubmitting) void submitFragment(form, event.submitter, parsed.href);
            return;
        }
        const params = new URLSearchParams();
        const fd = new FormData(form);
        for (const [k, v] of fd.entries()) {
            if (typeof v === 'string' && k !== '_token' && k !== '_method') params.append(k, v);
        }
        if (event.submitter?.name && !fd.has(event.submitter.name)) {
            params.append(event.submitter.name, event.submitter.value || '');
        }
        if (params.has('export') || params.has('signature')) return;
        parsed.search = params.toString();
        event.preventDefault();
        const refinement = main.contains(form) && isRefinement(parsed.href);
        if (!refinement && !prefersInlineUpdate(parsed.href)) form.closest('dialog[open]')?.close();
        void navigateSoft(parsed.href, 'filtered view', {
            forceNetwork: form.hasAttribute('data-panel-fresh'),
            refinement,
        });
    });

    window.addEventListener('pageshow', () => {
        hideSkeleton();
        finishProgress();
    });

    window.addEventListener('popstate', () => {
        addressAhead = false;
        const url = normalizeUrl(window.location.href);
        if (url) {
            void navigateSoft(url, '', { pushHistory: false, refinement: isRefinement(url, renderedUrl) });
        }
    });

    if (prefetchOnPress) {
        const startSinglePrefetch = url => {
            if (activeNavUrl) return;
            const cleanUrl = url.split('#')[0];
            if (!cleanUrl || cleanUrl === window.location.href.split('#')[0]) return;
            const cached = pageCache.get(cleanUrl);
            if (cached && Date.now() - cached.at < FRESH_TTL_MS) return;
            const existing = inflight.get(cleanUrl);
            if (existing && !existing.signal?.aborted) return;

            if (prefetchController && prefetchUrl !== cleanUrl) {
                if (prefetchUrl) inflight.delete(prefetchUrl);
                prefetchController.abort();
            }
            const controller = new AbortController();
            prefetchController = controller;
            prefetchUrl = cleanUrl;
            fetchPageHtml(cleanUrl, controller.signal, true).then(
                () => {
                    if (prefetchController === controller) {
                        prefetchUrl = null;
                        prefetchController = null;
                    }
                },
                () => {
                    if (prefetchController === controller) {
                        prefetchUrl = null;
                        prefetchController = null;
                    }
                },
            );
        };

        if (prefetchOnHover) document.addEventListener('pointerover', event => {
            const link = event.target?.closest?.('.sidebar a.nav-link, .lead-detail-tabs a, .directory-pager a[href]');
            const url = isSoftNavEligible(link);
            if (!url) return;
            window.clearTimeout(hoverTimer);
            hoverTimer = window.setTimeout(() => startSinglePrefetch(url), HOVER_INTENT_MS);
        }, { passive: true });

        document.addEventListener('pointerout', event => {
            const link = event.target?.closest?.('.sidebar a.nav-link, .lead-detail-tabs a, .directory-pager a[href]');
            if (link) {
                window.clearTimeout(hoverTimer);
            }
        }, { passive: true });

        document.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            const link = event.target?.closest?.(SOFT_LINK_SELECTOR);
            const url = isSoftNavEligible(link);
            if (!url) return;
            window.clearTimeout(hoverTimer);
            startSinglePrefetch(url);
        }, { passive: true });
    }

    document.addEventListener('change', event => {
        const perPageSelect = event.target?.closest?.('select[data-per-page-select]');
        if (!perPageSelect) return;
        const chosen = perPageSelect.selectedOptions?.[0];
        const nextUrl = chosen?.dataset?.url;
        if (!nextUrl) return;
        void navigateSoft(nextUrl, 'rows', { refinement: main.contains(perPageSelect) && isRefinement(nextUrl) });
    });

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest(SOFT_LINK_SELECTOR);
        const url = isSoftNavEligible(link);
        const refresh = link?.hasAttribute('data-panel-refresh');
        const reportChoice = link?.hasAttribute('data-report-choice');
        if (reportChoice && link.hasAttribute('aria-current') && (!activeNavUrl || activeNavUrl === url)) {
            event.preventDefault();
            return;
        }
        if (url && addressAhead && url === window.location.href && !refresh) {
            event.preventDefault();
            return;
        }
        // The tab that is already open: there is nothing to load.
        if (url && link.closest('[data-page-tabs]') && url === window.location.href.split('#')[0]) {
            event.preventDefault();
            return;
        }
        if (!url || (url === window.location.href && !refresh && !reportChoice)) return;
        event.preventDefault();
        if (link.matches('.sidebar a.nav-link, #mobile-navigation a.nav-link, .bottom-nav a')) {
            link.dataset.navigationPending = '';
        }
        const refinement = main.contains(link) && isRefinement(url);
        // A line of a popup opens its page: the popup does not wait for it in front of the outline of that page.
        link.closest('dialog.wd-popup')?.close();
        // A link elsewhere on the page that opens another tab: the row of tabs comes into view with it.
        if (!refinement && !url.includes('#') && tabFor(url) && !link.closest('[data-page-tabs]')) showTabs();
        void navigateSoft(url, link.textContent?.trim()?.slice(0, 42) || '', { forceNetwork: refresh, refinement });
    });

    const companyTabCache = new Map();
    let companyTabController = null;
    document.addEventListener('click', async event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const tabLink = event.target?.closest?.('[data-company-tabs] a[data-company-tab]');
        if (!tabLink) return;
        const tabNav = tabLink.closest('[data-company-tabs]');
        const panel = document.querySelector('[data-company-tab-panel]');
        if (!tabNav || !panel) return;
        const targetUrl = tabLink.href;
        if (!targetUrl || targetUrl === window.location.href) {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        if (!companyTabCache.has(window.location.href)) {
            companyTabCache.set(window.location.href, panel.innerHTML);
        }
        tabNav.querySelectorAll('a[aria-current="page"]').forEach(a => a.removeAttribute('aria-current'));
        tabLink.setAttribute('aria-current', 'page');

        const cachedHtml = companyTabCache.get(targetUrl);
        if (cachedHtml !== undefined) {
            panel.innerHTML = cachedHtml;
            window.history.pushState({}, '', targetUrl);
            return;
        }

        if (companyTabController) companyTabController.abort();
        companyTabController = new AbortController();
        panel.setAttribute('aria-busy', 'true');
        panel.classList.add('is-tab-loading');
        try {
            const res = await fetch(targetUrl, {
                headers: { Accept: 'text/html', 'X-Panel-Fragment': '1' },
                signal: companyTabController.signal,
                cache: 'no-store',
            });
            if (!res.ok) throw new Error('Tab load failed');
            const html = await res.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const nextPanel = doc.querySelector('[data-company-tab-panel]');
            if (!nextPanel) throw new Error('Tab panel missing');
            companyTabCache.set(targetUrl, nextPanel.innerHTML);
            panel.innerHTML = nextPanel.innerHTML;
            window.history.pushState({}, '', targetUrl);
        } catch (err) {
            if (err?.name !== 'AbortError') {
                window.location.href = targetUrl;
            }
        } finally {
            panel.removeAttribute('aria-busy');
            panel.classList.remove('is-tab-loading');
        }
    });
}
