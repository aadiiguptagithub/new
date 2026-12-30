import { test, expect } from '@playwright/test';
import { reportPath } from '../../scripts/report-path.mjs';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

async function capturePlatformReference(page, context, base) {
    const views = {
        dashboard: '/', work: '/renewals', tenants: '/companies', subscriptions: '/subscriptions', plans: '/plans',
        invoices: '/invoices', payments: '/payments', reports: '/reports', tickets: '/tickets', announcements: '/announcements',
        staff: '/staff', logs: '/audit', platform: '/settings/general', smtp: '/settings/smtp', templates: '/settings/email-templates',
        captcha: '/settings/captcha', gateway: '/settings/gateway', backup: '/settings/backup', branding: '/settings/branding',
    };
    const size = { width: 1536, height: 880 };
    const buttonStyle = button => {
        const style = getComputedStyle(button);
        return {
            minHeight: style.minHeight, padding: style.padding, borderRadius: style.borderRadius,
            borderColor: style.borderTopColor, background: style.backgroundImage, color: style.color,
            fontSize: style.fontSize, fontWeight: style.fontWeight, lineHeight: style.lineHeight,
        };
    };
    const reference = await context.newPage();
    try {
        await reference.route(/^https?:\/\//, route => route.abort());
        await reference.setViewportSize(size);
        await page.setViewportSize(size);
        await reference.goto(pathToFileURL(resolve('../reference-ui/atelier-boq-super-admin-orange-v4.html')).href);
        for (const [id, path] of Object.entries(views)) {
            await reference.evaluate(view => window.go(view), id);
            await reference.screenshot({ path: reportPath(`${id}-reference.png`), fullPage: true });
            const response = await page.goto(`${base}${path}`);
            expect(response.status(), path).toBe(200);
            await expect(page.getByRole('main').locator('h1:visible')).toBeVisible();
            if (id === 'dashboard') {
                const chart = page.getByRole('img', { name: 'Bar chart of recorded monthly payments in INR' });
                await expect(chart).toBeVisible();
                await expect.poll(() => chart.evaluate(canvas => canvas.getContext('2d')
                    .getImageData(0, 0, canvas.width, canvas.height).data.some((value, index) => index % 4 === 3 && value > 0))).toBe(true);
                const directory = page.getByRole('region', { name: 'Recently onboarded companies' });
                await expect(directory.getByRole('columnheader')).toHaveText([
                    'Company / owner', 'Workspace', 'Email', 'Plan', 'Status', 'Renewal / expiry', 'Actions',
                ]);
                await expect(directory.getByRole('link', { name: 'Open', exact: true }).first()).toHaveAttribute('href', /\/companies\//);
                await expect(directory.getByRole('link', { name: 'Edit', exact: true }).first()).toHaveAttribute('href', /edit=1/);
                await page.getByText('View monthly amounts', { exact: true }).click();
                await expect(page.locator('#revenue-amounts tbody tr')).toHaveCount(6);
                await page.getByText('View monthly amounts', { exact: true }).click();
            }
            if (id === 'work') {
                await expect(page.getByRole('heading', { name: 'Renewal queue' })).toBeVisible();
                await expect(page.getByRole('heading', { name: 'Payment follow-ups', exact: true })).toHaveCount(2);
                await page.getByRole('button', { name: 'Filters', exact: true }).click();
                const filters = page.getByRole('dialog', { name: 'Renewal filters' });
                await expect(filters).toBeVisible();
                await filters.getByRole('combobox', { name: 'Type' }).selectOption('trial-end');
                await filters.getByRole('button', { name: 'Apply filters' }).click();
                await expect(page).toHaveURL(/kind=trial-end/);
                await page.getByRole('link', { name: 'Clear filters' }).click();
                await expect(page).toHaveURL(`${base}/renewals`);
            }
            if (id === 'tenants') {
                const add = page.getByRole('button', { name: 'Add company', exact: true });
                const referenceAdd = reference.getByRole('button', { name: 'Add company', exact: true });
                expect(await add.evaluate(buttonStyle)).toEqual(await referenceAdd.evaluate(buttonStyle));
            }
            if (id === 'templates') {
                const preview = page.getByRole('link', { name: 'Preview Workspace welcome', exact: true });
                const referencePreview = reference.getByRole('button', { name: 'Preview', exact: true }).first();
                expect(await preview.evaluate(buttonStyle)).toEqual(await referencePreview.evaluate(buttonStyle));
            }
            const actions = await page.locator('main .page-heading-actions .button:visible').evaluateAll(buttons => buttons.map(button => {
                const { y, height } = button.getBoundingClientRect();
                return { center: y + height / 2, height };
            }));
            if (actions.length > 1) {
                for (const action of actions) expect(action, `${path} header action alignment`).toEqual(actions[0]);
            }
            await page.screenshot({ path: reportPath(`${id}-laravel.png`), fullPage: true });
            await page.setViewportSize({ width: 390, height: 844 });
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${path} mobile overflow`).toBe(true);
            await page.setViewportSize(size);
        }
        await page.goto(`${base}/companies`);
        await page.getByRole('button', { name: 'Add company', exact: true }).click();
        const onboarding = page.getByRole('dialog', { name: 'Onboard new company' });
        await expect(onboarding).toBeVisible();
        const footer = onboarding.locator('.drawer-footer');
        const footerButtons = await footer.getByRole('button').evaluateAll(buttons => buttons.map(button => {
            const { top, height } = button.getBoundingClientRect();
            return { top, height };
        }));
        expect(footerButtons).toHaveLength(2);
        expect(footerButtons[0]).toEqual(footerButtons[1]);
        await page.screenshot({ path: reportPath('company-drawer-laravel.png') });
        await page.keyboard.press('Escape');
        await reference.evaluate(() => window.go('tenants'));
        await reference.getByRole('button', { name: 'Add company', exact: true }).click();
        await reference.screenshot({ path: reportPath('company-drawer-reference.png') });

        await reference.reload();
        await reference.evaluate(() => window.go('tenants'));
        await reference.getByRole('button', { name: 'Open', exact: true }).first().click();
        await reference.screenshot({ path: reportPath('company-overview-reference.png') });
        await page.getByRole('link', { name: 'Open', exact: true }).first().click();
        await expect(page.getByRole('heading', { name: 'Company profile' })).toBeVisible();
        await page.screenshot({ path: reportPath('company-overview-laravel.png') });
        await page.setViewportSize({ width: 390, height: 844 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'company detail mobile overflow').toBe(true);
        await page.setViewportSize(size);

        for (const [mode, selector, referenceButton, heading] of [
            ['add', 'add=1', 'Add template', /New email template/i],
            ['edit', 'edit=workspace-welcome', 'Edit', /Edit email template/i],
            ['preview', 'preview=workspace-welcome', 'Preview', /Workspace welcome/i],
        ]) {
            await reference.reload();
            await reference.evaluate(() => window.go('templates'));
            await reference.getByRole('button', { name: referenceButton, exact: true }).first().click();
            await reference.screenshot({ path: reportPath(`template-${mode}-reference.png`) });
            await page.goto(`${base}/settings/email-templates?${selector}`);
            await expect(page.getByRole('dialog', { name: heading })).toBeVisible();
            await page.screenshot({ path: reportPath(`template-${mode}-laravel.png`) });
        }
        await page.goto(`${base}/settings/email-templates`);
    } finally {
        await reference.close();
        await page.setViewportSize({ width: 1440, height: 900 });
    }
}

for (const panel of ['platform','workspace']) {
    test(`F04 F05 ${panel} password login, revocation and V61 shell`, async ({ page, context }) => {
        test.setTimeout(240000);
        page.setDefaultTimeout(15000);
        page.setDefaultNavigationTimeout(30000);
        const captureReference = panel === 'platform' && process.env.ATELIER_CAPTURE_PLATFORM_REFERENCE === '1';
        if (captureReference) test.setTimeout(180000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const account = JSON.parse(readFileSync('../.tools/day01-browser.json', 'utf8'))[panel];
        const base = `http://${panel === 'platform' ? 'admin' : 'app'}.atelier.test:18080`;
        await page.goto(`${base}/login`);
        await page.getByLabel('Email address').fill(account.email);
        await page.getByLabel('Password', { exact: true }).fill(account.password);
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await expect(page).toHaveURL(`${base}/`);
        const sidebar = page.locator('.sidebar nav');
        const iconMarkup = await sidebar.locator('a > svg').evaluateAll(icons => icons.map(icon => icon.innerHTML.trim()));
        expect(new Set(iconMarkup).size).toBeGreaterThan(12);
        const links = await sidebar.locator('a').evaluateAll(items => items.map(item => item.href));
        expect(iconMarkup).toHaveLength(links.length);
        await sidebar.getByRole('link', { name: 'Account security', exact: true }).click();
        await expect(page).toHaveURL(`${base}/security`);
        await expect(sidebar.getByRole('link', { name: 'Account security', exact: true })).toHaveAttribute('aria-current', 'page');
        expect(await sidebar.locator('a').evaluateAll(items => items.map(item => item.href))).toEqual(links);
        if (panel === 'workspace') await expect(page.getByLabel('Active workspace context')).toContainText('Browser Studio A');

        // Topbar notifications open as an anchored dropdown popover (never an offcanvas drawer).
        for (const width of panel === 'workspace' ? [1440] : [1440, 390]) {
            await page.setViewportSize({ width, height: 900 });
            const trigger = page.locator('[data-topbar-notifications] summary');
            await trigger.focus();
            await trigger.click();
            const popover = page.getByRole('region', { name: 'Notifications' });
            await expect(popover).toBeVisible();
            const bounds = await popover.boundingBox();
            expect(bounds.x).toBeGreaterThan(20);
            await page.keyboard.press('Escape');
            await expect(popover).not.toBeVisible();
            await expect(trigger).toBeFocused();
        }

        await page.setViewportSize({ width: 390, height: 900 });
        const navTrigger = page.getByRole('button', { name: 'Open navigation' });
        await navTrigger.click();
        const mobileNav = page.getByRole('dialog', { name: 'Navigation' });
        await expect(mobileNav).toBeVisible();
        expect(await mobileNav.locator('[data-mobile-navigation] a').evaluateAll(items => items.map(item => item.href))).toEqual(links);
        const mobileNavBounds = await mobileNav.boundingBox();
        await page.mouse.click(mobileNavBounds.x + mobileNavBounds.width + 12, 90);
        await expect(mobileNav).not.toBeVisible();
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.getByRole('link', { name: 'Continue to workspace' }).click();
        if (panel === 'workspace') {
            await sidebar.getByRole('link', { name: 'Dashboard' }).click();
            await expect(page.getByRole('heading', { name: 'Tasks to attend' })).toBeVisible();
            await expect(page.getByRole('heading', { name: 'Recent enquiries' })).toBeVisible();
            const dashboardContext = page.getByLabel('Active workspace context');
            // Approved navy/grey palette supersedes the original orange surface.
            expect(await dashboardContext.evaluate(node => getComputedStyle(node).backgroundColor)).toBe('rgb(247, 248, 250)');
            await page.setViewportSize({ width: 320, height: 800 });
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            const workspaceBounds = await dashboardContext.locator('.context-scope').boundingBox();
            const switchBounds = await dashboardContext.getByRole('button', { name: 'Switch project', exact: true }).boundingBox();
            const projectBounds = await dashboardContext.locator('.context-item').last().boundingBox();
            expect(workspaceBounds.y).toBeLessThan(switchBounds.y + switchBounds.height);
            expect(projectBounds.y).toBeGreaterThanOrEqual(switchBounds.y + switchBounds.height);
            await page.getByRole('link', { name: 'New lead', exact: true }).click();
            await expect(page.getByRole('dialog', { name: 'New lead' }).getByRole('button', { name: 'Save lead', exact: true })).toBeEnabled();
            // At 320px the drawer fills the viewport, so it has no clickable backdrop.
            await page.keyboard.press('Escape');
            await expect(page.getByRole('dialog', { name: 'New lead' })).not.toBeVisible();
            await page.setViewportSize({ width: 1440, height: 900 });
            await sidebar.getByRole('link', { name: 'Workspace overview' }).click();
            // Exercise the fallback with native outside dismissal disabled.
            await page.addInitScript(() => Reflect.deleteProperty(HTMLDialogElement.prototype, 'closedBy'));
            await page.reload();
            await expect(page.getByRole('heading', { name: 'Workspace overview' })).toBeVisible();
            await expect(page.getByLabel('Active workspace context')).toContainText('Browser Studio A');
            await expect(page.getByText('No client selected').first()).toBeVisible();
            const violations = (await new AxeBuilder({ page }).analyze()).violations;
            expect(violations).toEqual([]);
            await page.coverage.startCSSCoverage({ resetOnNavigation:false });
            await page.screenshot({ path:reportPath('v61-workspace-desktop.png'), fullPage:true });
            await page.getByRole('button', { name: 'Filters', exact: true }).click();
            const filters = page.getByRole('dialog', { name: 'Filters' });
            await filters.evaluate(node => node.setAttribute('closedby', 'closerequest'));
            await page.getByRole('radio', { name: 'Viewer', exact: true }).check();
            await page.mouse.click(12, 90);
            await expect(filters).not.toBeVisible();
            await page.getByRole('button', { name: 'Filters', exact: true }).click();
            await expect(page.getByRole('radio', { name: 'All roles' })).toBeChecked();
            await page.getByRole('radio', { name: 'Active', exact: true }).check();
            await page.keyboard.press('Escape');
            await page.getByRole('button', { name: 'Filters', exact: true }).click();
            await expect(page.getByRole('radio', { name: 'All statuses' })).toBeChecked();
            await page.getByRole('radio', { name: 'Viewer', exact: true }).check();
            await page.getByRole('button', { name: 'Apply filters' }).click();
            await expect(page.getByRole('cell', { name: 'Browser Studio B' })).toBeVisible();
            await expect(page.getByRole('cell', { name: 'Browser Studio A' })).toHaveCount(0);
            await page.getByRole('button', { name: 'Open workspace', exact: true }).click();
            await expect(page.getByLabel('Active workspace context')).toContainText('Browser Studio B');
            await page.locator('[data-workspace-account] summary').click();
            await page.locator('.account-menu-popover').getByRole('button', { name: 'Switch company', exact: true }).click();
            await page.getByLabel('Company workspace').selectOption({ label:'Browser Studio A · Owner' });
            await page.getByRole('dialog', { name:'Switch company' }).getByRole('button', { name:'Switch company', exact:true }).click();
            await expect(page.getByLabel('Active workspace context')).toContainText('Browser Studio A');
            for (const width of [1440, 768, 390]) {
                await page.setViewportSize({ width, height: 900 });
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
                expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
                await page.screenshot({ path:reportPath(`v61-workspace-${width}.png`), fullPage:true });
                if (width <= 900) {
                    await page.getByRole('button', { name: 'Open navigation' }).click();
                    await expect(page.getByRole('dialog', { name: 'Navigation' })).toBeVisible();
                    await page.keyboard.press('Escape');
                }
            }
            await page.emulateMedia({ media: 'print' });
            await expect(page.locator('.topbar')).not.toBeVisible();
            await page.emulateMedia({ media: 'screen' });
            const coverage = await page.coverage.stopCSSCoverage();
            const summary = coverage.map(c => ({ asset:new URL(c.url).pathname, bytes:c.text.length, used:c.ranges.reduce((n,r)=>n+r.end-r.start,0) }));
            writeFileSync(reportPath('v61-browser-css-coverage.json'), JSON.stringify({ scope:'Workspace shell, filters, switch dialog, navigation, responsive and print states. Unused ranges include auth/error states tested separately; no automatic purge.', assets:summary },null,2));
            await test.info().attach('workspace-css-coverage', { body: JSON.stringify(summary), contentType:'application/json' });
            await page.setViewportSize({ width: 1440, height: 900 });
            await sidebar.getByRole('link', { name: 'Leads', exact: true }).click();
            await page.getByRole('button', { name: 'Add New Lead', exact: true }).click();
            const newLead = page.getByRole('dialog', { name: 'New lead' });
            await newLead.locator('input[name=name]').fill('Browser CRM enquiry');
            await newLead.getByLabel('Phone', { exact: true }).fill('+91 9876543210');
            await newLead.getByLabel('Lead source').selectOption('facebook');
            await newLead.getByText('Attribution identifiers', { exact: true }).click();
            await newLead.getByLabel('Campaign ID').fill('browser-campaign');
            await newLead.getByLabel('Ad set ID').fill('browser-adset');
            await newLead.getByRole('button', { name: 'Save lead', exact: true }).click();
            await expect(page.getByRole('heading', { name: 'Browser CRM enquiry' })).toBeVisible();
            await page.getByRole('button', { name: 'Call Outcome', exact: true }).click();
            const call = page.getByRole('dialog', { name: 'Call Outcome' });
            await call.getByLabel('Call notes').fill('Browser call draft');
            await call.getByText('Questionnaire', { exact: true }).click();
            await call.getByLabel('Questionnaire type').selectOption('custom');
            await call.getByLabel('Question label').fill('Preferred finish');
            await call.getByLabel('Answer type').selectOption('select');
            await call.getByLabel('Choices (comma separated)').fill('Matte');
            await call.getByRole('button', { name: 'Add question' }).click();
            await call.getByLabel('Question label').last().fill('Additional notes');
            await call.getByRole('button', { name: 'Remove question' }).last().click();
            await expect(call.getByLabel('Call notes')).toHaveValue('Browser call draft');
            await call.getByRole('button', { name: 'Save outcome' }).click();
            await expect(call.getByText('Check the label, type, requirement and choices on line 1.')).toBeVisible();
            await expect(call.getByLabel('Call notes')).toHaveValue('Browser call draft');
            await expect(call.getByLabel('Question label')).toHaveValue('Preferred finish');
            await call.getByLabel('Choices (comma separated)').fill('Matte, Gloss');
            await call.getByRole('button', { name: 'Save outcome' }).click();
            await expect(page.getByLabel('Share this link')).toBeVisible();
            await sidebar.getByRole('link', { name: 'Leads', exact: true }).click();
            await page.getByRole('button', { name: 'Filters', exact: true }).click();
            const leadFilters = page.getByRole('dialog', { name: 'Filters' });
            await leadFilters.getByRole('radio', { name: 'Facebook', exact: true }).check();
            await leadFilters.getByRole('radio', { name: 'browser-campaign', exact: true }).check();
            await leadFilters.getByRole('radio', { name: 'browser-adset', exact: true }).check();
            await leadFilters.getByRole('button', { name: 'Apply filters' }).click();
            await expect(page.getByRole('rowheader', { name: 'Browser CRM enquiry' })).toBeVisible();
            await sidebar.getByRole('link', { name: 'Support tickets', exact: true }).click();
            await page.getByRole('button', { name: 'New ticket', exact: true }).click();
            const ticket = page.getByRole('dialog', { name: 'New support ticket' });
            await ticket.getByLabel('Subject').fill('Browser support request');
            await ticket.getByLabel('Message').fill('Please check the workspace subscription.');
            await ticket.getByRole('button', { name: 'Create ticket' }).click();
            await expect(page.getByRole('heading', { name: 'Browser support request' })).toBeVisible();
            await page.getByLabel('Reply', { exact: true }).fill('Additional support details.');
            await page.getByRole('button', { name: 'Send reply', exact: true }).click();
            await expect(page.getByText('Additional support details.', { exact: true })).toBeVisible();
        }
        if (panel === 'platform') {
            const invoices = sidebar.getByRole('link', { name: 'SaaS invoices', exact: true });
            let release;
            const pending = new Promise(resolve => { release = resolve; });
            await page.route(`${base}/invoices`, async route => {
                await pending;
                await route.continue();
            }, { times: 1 });
            let snapshot;
            await page.exposeFunction('recordPlatformLoading', state => { snapshot = state; });
            await page.evaluate(() => {
                const main = document.querySelector('main');
                const observer = new MutationObserver(() => {
                    if (main.getAttribute('aria-busy') !== 'true') return;
                    observer.disconnect();
                    window.recordPlatformLoading({
                        contentVisible: main.querySelector('h1').getBoundingClientRect().height > 0,
                        sidebarVisible: document.querySelector('.sidebar').getBoundingClientRect().width > 0,
                    });
                });
                observer.observe(main, { attributes: true, attributeFilter: ['aria-busy'] });
            });
            const invoiceNavigation = invoices.click();
            try {
                await expect.poll(() => snapshot).toEqual({ contentVisible: true, sidebarVisible: true });
            } finally {
                release();
                await invoiceNavigation;
            }
            await expect(page).toHaveURL(`${base}/invoices`);
            await expect(page.locator('main[aria-busy="true"]')).toHaveCount(0);
            await expect(page.getByRole('heading', { name: 'Invoice register' })).toBeVisible();
            await sidebar.getByRole('link', { name: 'Payments', exact: true }).click();
            await expect(page).toHaveURL(`${base}/payments`);
            const finance = page.getByRole('main');
            await finance.getByRole('link', { name: 'Refund review' }).click();
            await expect(page).toHaveURL(`${base}/refunds`);
            await expect(finance.getByRole('heading', { name: 'Refund records' })).toBeVisible();
            await sidebar.getByRole('link', { name: 'Reports', exact: true }).click();
            await expect(page).toHaveURL(`${base}/reports`);
            await finance.getByLabel('Time zone').fill('Asia/Kolkata');
            await finance.getByLabel('Activity status').selectOption('unpaid');
            await finance.getByRole('button', { name: 'Apply filters' }).click();
            await expect(finance.getByRole('heading', { name: 'Finance summary' })).toBeVisible();
            await expect(finance.getByRole('columnheader', { name: 'Date (Asia/Kolkata)' })).toBeVisible();
            await expect(finance.getByRole('link', { name: 'Export revenue report' })).toHaveAttribute('href', /status=unpaid/);
            for (const width of [1440, 390]) {
                await page.setViewportSize({ width, height: 900 });
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
                expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
            }
            await page.setViewportSize({ width: 1440, height: 900 });
            await Promise.all([page.waitForURL(`${base}/settings/captcha`, { waitUntil: 'domcontentloaded' }), sidebar.getByRole('link', { name: 'CAPTCHA & security', exact: true }).click()]);
            await expect(page.getByRole('combobox', { name: 'CAPTCHA provider' }).locator('option')).toHaveText(['Disabled', 'Google reCAPTCHA v2', 'Google reCAPTCHA v3', 'Cloudflare Turnstile']);
            await Promise.all([page.waitForURL(`${base}/settings/gateway`, { waitUntil: 'domcontentloaded' }), sidebar.getByRole('link', { name: 'Payment gateway', exact: true }).click()]);
            await expect(page.getByRole('combobox', { name: 'Gateway configuration' }).locator('option')).toHaveText(['Disabled', 'Razorpay Test', 'Razorpay Live']);
            await sidebar.getByRole('link', { name: 'Backup & restore', exact: true }).click();
            await expect(page.getByRole('heading', { name: 'Backup policy' })).toBeVisible();
            await expect(page.getByRole('button', { name: 'Create backup' })).toBeDisabled();
            await sidebar.getByRole('link', { name: 'Branding & legal', exact: true }).click();
            await expect(page.getByRole('textbox', { name: 'Privacy URL (HTTPS)' })).toBeVisible();
            if (captureReference) await capturePlatformReference(page, context, base);
        }
        const noCsrf = await context.request.post(`${base}/logout`, { form: {} });
        expect(noCsrf.status()).toBe(419);
        const foreign = await context.request.get(`http://${panel === 'platform' ? 'app' : 'admin'}.atelier.test:18080/`, { headers:{ Accept:'application/json' }, maxRedirects:0 });
        expect(foreign.status()).toBe(401);
        if (panel === 'workspace') {
            await page.setViewportSize({ width: 1440, height: 900 });
            await page.locator('[data-workspace-account] summary').click();
        }
        await page.getByRole('button', { name: 'Sign out', exact: true }).click();
        await page.getByRole('button', { name: 'Confirm sign out', exact: true }).click();
        await page.getByLabel('Email address').fill(account.email);
        await page.getByLabel('Password', { exact: true }).fill(account.password);
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await expect(page).toHaveURL(`${base}/`);
        await page.goto(`${base}/confirm-access`);
        await page.getByLabel('Current password').fill(account.password);
        await page.getByRole('button', { name: 'Confirm access' }).click();
        await page.getByRole('button', { name: 'Revoke all sessions' }).click();
        if (panel === 'platform') {
            await page.locator('#revoke-all-sessions').getByRole('button', { name: 'Confirm sign out' }).click();
        }
        await expect(page).toHaveURL(`${base}/login`);
        expect(errors).toEqual([]);
    });
}
