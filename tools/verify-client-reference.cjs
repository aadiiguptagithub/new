const fs = require('node:fs');
const path = require('node:path');
const {pathToFileURL} = require('node:url');
const {spawn, execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..').replaceAll('\\', '/');
process.env.PLAYWRIGHT_BROWSERS_PATH ??= root+'/.tools/browsers';
const {chromium} = require(root+'/laravel/node_modules/@playwright/test');
const mode = process.argv.includes('--inspect') ? 'inspect' : 'verify';
const filename = 'd4d-browser-client-reference-'+require('node:crypto').randomBytes(8).toString('hex')+'.json';
const env = {...process.env, APP_ENV: 'testing', BOQ_CALCULATION_FIXTURE: filename};
const fixture = action => execFileSync(root+'/.tools/php/php.exe', ['tests/Support/client-reference-fixture.php', action], {cwd: root+'/laravel', env, encoding: 'utf8'});
const directory = root+'/artifacts/test-reports/day-04/client-reference';
fs.mkdirSync(directory, {recursive: true});
let browser, server, owned = false;
const report = {mode, viewports: [], pages: [], drawers: [], interactions: [], errors: [], deviations: []};
async function componentMetrics(page, reference) {
    return page.evaluate(reference => {
        const selectors = reference ? {topbar: '.topbar', heading: '.page-head h1', primary: '.page-head .btn-primary', panel: '.panel', cardHeading: '.panel-heading', tableHeading: 'thead th'} : {topbar: '.topbar', heading: '.page-heading h1', primary: '.page-heading .button-primary', panel: '.card', cardHeading: '.card-heading', tableHeading: 'thead th'};
        const result = {};
        for (const [key, selector] of Object.entries(selectors)) {
            const element = [...document.querySelectorAll(selector)].find(node => node.getClientRects().length);
            if (!element) continue;
            const style = getComputedStyle(element), box = element.getBoundingClientRect();
            result[key] = {height: box.height, fontSize: style.fontSize, fontWeight: style.fontWeight, padding: style.padding, borderRadius: style.borderRadius};
        }
        return result;
    }, reference);
}
async function geometry(page) {
    return page.evaluate(() => ({viewport: innerWidth, document: document.documentElement.scrollWidth}));
}
async function inspectDrawer(page, dialog, label, width) {
    const values = await dialog.evaluate(node => {
        const box = element => { const r = element.getBoundingClientRect(); return {x: r.x, y: r.y, width: r.width, height: r.height, right: r.right, bottom: r.bottom}; };
        const body = node.querySelector('.drawer-body');
        const footer = node.querySelector('.drawer-footer');
        const buttons = [...node.querySelectorAll('.drawer-footer .button')].filter(element => element.getClientRects().length).map(element => ({...box(element), type: element.type, disabled: element.disabled, hasForm: Boolean(element.form), text: element.textContent.trim()}));
        const expectedWidth = node.id === 'mobile-navigation' ? 250 : node.classList.contains('filter-drawer') ? 440 : node.classList.contains('call-outcome-drawer') ? 880 : node.classList.contains('drawer-wide') ? 830 : 680;
        return {id: node.id, expectedWidth, ...box(node), viewportHeight: innerHeight, body: body ? {...box(body), scrollHeight: body.scrollHeight, clientHeight: body.clientHeight} : null, footer: footer ? box(footer) : null, buttons};
    });
    report.drawers.push({page: label, viewport: width, ...values});
    if (mode === 'verify') {
        assert(values.width <= width+1, label+' '+values.id+' drawer width');
        assert(Math.abs(values.width-Math.min(values.expectedWidth, width)) <= 2, label+' '+values.id+' reference drawer width');
        assert(Math.abs(values.height-values.viewportHeight) <= 2, label+' '+values.id+' full-height drawer');
        assert(values.body?.height > 0, label+' '+values.id+' scrollable body remains visible');
        if (values.footer) assert(values.footer.bottom <= values.viewportHeight+1, label+' '+values.id+' footer visible');
        for (const button of values.buttons) {
            assert(Math.abs(button.height-42) <= 1, label+' '+values.id+' footer button height '+button.height);
            assert(button.right <= width+1 && button.x >= -1, label+' '+values.id+' footer button contained');
            if (button.type === 'submit' && !button.disabled) assert(button.hasForm, label+' '+values.id+' submit remains associated');
        }
    }
    if (['new-lead', 'call-outcome', 'new-catalogue-item', 'create-lead-form', 'lead-filters'].includes(values.id)) await page.screenshot({path: directory+'/drawer-'+values.id+'-'+width+'.png'});
    await page.keyboard.press('Escape');
}
(async () => {
    try {
        await new Promise((resolve, reject) => { const probe = require('node:net').createServer(); probe.once('error', reject); probe.listen(18084, '127.0.0.1', () => probe.close(resolve)); });
        assert(!fs.existsSync(root+'/.tools/'+filename), 'Unique fixture filename');
        owned = true;
        assert.equal(fixture('setup'), 'Client fixture ready');
        const local = JSON.parse(fs.readFileSync(root+'/.tools/'+filename, 'utf8'));
        server = spawn(root+'/.tools/php/php.exe', ['-S', '127.0.0.1:18084', '-t', root+'/laravel/public', root+'/tools/dev-router.php'], {cwd: root+'/laravel/public', env, stdio: 'ignore'});
        for (let i=0; i<50; i++) { try { if ((await fetch('http://127.0.0.1:18084/up')).ok) break; } catch {} await new Promise(resolve => setTimeout(resolve, 100)); }
        browser = await chromium.launch({headless: true, args: ['--host-resolver-rules=MAP *.atelier.test 127.0.0.1', '--no-proxy-server']});
        const context = await browser.newContext({viewport: {width: 1440, height: 1000}});
        const page = await context.newPage();
        page.on('pageerror', error => report.errors.push(error.message));
        const base = 'http://app.atelier.test:18084';
        await page.goto(base+'/login');
        await page.getByLabel('Email address', {exact: true}).fill(local.email);
        await page.getByLabel('Password', {exact: true}).fill(local.password);
        await page.getByRole('button', {name: 'Sign in', exact: true}).click(); await page.waitForURL(base+'/');
        await page.goto(base+'/leads');
        const referenceContext = await browser.newContext();
        await referenceContext.route('https://**/*', route => route.abort());
        const reference = await referenceContext.newPage();
        await reference.goto(pathToFileURL(root+'/reference-ui/atelier-boq-manager-orange-v61.html').href, {waitUntil: 'domcontentloaded'});
        const font = fs.readFileSync(root+'/laravel/public/build/assets/outfit-latin-wght-normal-Bc-8i84L.woff2').toString('base64');
        await reference.addStyleTag({content: '@font-face{font-family:Outfit;src:url(data:font/woff2;base64,'+font+')}*{transition:none!important;animation:none!important}'});
        await reference.evaluate(() => document.fonts.ready);
        await reference.locator('[data-view="leads"]').first().click();
        report.referenceComparisons = [];
        const links = await page.locator('.sidebar .navigation a[href]').evaluateAll(nodes => [...new Set(nodes.map(node => node.getAttribute('href')))]);
        const routes = [...new Set(['/dashboard', '/leads', '/leads/'+local.lead, '/lead-forms', '/lead-forms?kind=questionnaire', '/lead-forms/'+local.form, '/site-visits', '/taxonomy', '/catalogue', '/boq-templates', '/boq-templates/'+local.scope,
            '/boq-templates/'+local.scope+'/lines/'+local.line+'/calculation', ...links.map(link => new URL(link, base).pathname)])];
        const seenGlobal = new Set();
        for (const width of [1440, 768, 390]) {
            await page.setViewportSize({width, height: width === 390 ? 640 : 1000}); report.viewports.push(width);
            let count = 0;
            for (const route of routes) {
                const response = await page.goto(base+route); await page.evaluate(() => document.fonts.ready);
                const status = response.status();
                if (status !== 200) { report.pages.push({route, width, status}); if (mode === 'verify') assert.equal(status, 200, route); continue; }
                const size = await geometry(page); report.pages.push({route, width, status, ...size});
                if (route === '/leads') {
                    await reference.setViewportSize({width, height: width === 390 ? 640 : 1000});
                    const approved = await componentMetrics(reference, true), actual = await componentMetrics(page, false);
                    report.referenceComparisons.push({width, approved, actual});
                    if (mode === 'verify') {
                        for (const key of ['topbar', 'heading', 'primary', 'tableHeading']) {
                            assert.equal(actual[key].fontSize, approved[key].fontSize, key+' reference font at '+width);
                            if (key === 'primary') {
                                assert.equal(actual[key].padding, approved[key].padding, 'Reference action padding');
                                assert.equal(actual[key].borderRadius, approved[key].borderRadius, 'Reference action radius');
                                assert(Math.abs(actual[key].height-approved[key].height) < 2, 'Reference action height');
                            }
                        }
                    }
                }
                if (mode === 'verify') assert(size.document <= width+1, route+' document overflow at '+width+': '+size.document);
                const dialogs = page.locator('dialog.drawer');
                for (let i=0; i<await dialogs.count(); i++) {
                    const dialog = dialogs.nth(i), id = await dialog.getAttribute('id');
                    const global = ['switch-project', 'switch-company', 'screen-search', 'notifications-preview', 'mobile-navigation'].includes(id);
                    if (global && seenGlobal.has(width+' '+id)) continue;
                    if (id === 'mobile-navigation' && width > 900) continue;
                    seenGlobal.add(width+' '+id);
                    await dialog.evaluate(node => node.showModal());
                    await inspectDrawer(page, dialog, route, width);
                }
                if (['/leads', '/dashboard', '/catalogue', '/taxonomy', '/lead-forms'].includes(route)) await page.screenshot({path: directory+'/'+route.slice(1)+'-'+width+'.png'});
                count++;
            }
            console.log(JSON.stringify({viewport: width, pages: count, drawers: report.drawers.filter(item => item.viewport === width).length}));
        }
        await page.setViewportSize({width: 1440, height: 1000}); await page.goto(base+'/leads');
        const trigger = page.getByRole('button', {name: 'Add New Lead', exact: true});
        await trigger.focus(); await trigger.click(); await page.keyboard.press('Escape');
        assert(await trigger.evaluate(node => node === document.activeElement)); report.interactions.push('New lead opens and Escape returns focus');
        const filterTrigger = page.locator('[data-dialog-open="lead-filters"]');
        await filterTrigger.click();
        await page.locator('#lead-filters input[name="search"]').fill('Discarded filter');
        await page.keyboard.press('Escape');
        await filterTrigger.click();
        assert.equal(await page.locator('#lead-filters input[name="search"]').inputValue(), '');
        await page.locator('#lead-filters input[name="search"]').fill('Reference');
        await page.locator('#lead-filters').getByRole('button', {name: 'Apply filters', exact: true}).click();
        await page.waitForURL(url => url.searchParams.get('search') === 'Reference');
        await filterTrigger.click();
        await page.locator('#lead-filters').getByRole('button', {name: 'Clear filters', exact: true}).click();
        assert.equal(await page.locator('#lead-filters input[name="search"]').inputValue(), '');
        await page.keyboard.press('Escape');
        report.interactions.push('Lead search filter draft cancel, real apply and clear');
        await page.goto(base+'/leads');
        await page.getByRole('button', {name: 'Add New Lead', exact: true}).click();
        await page.locator('#new-lead input[name="name"]').fill('Offcanvas saved enquiry');
        await page.locator('#new-lead input[name="phone"]').fill('+910000000002');
        await page.locator('#new-lead select[name="source"]').selectOption('manual');
        await page.locator('#new-lead').getByRole('button', {name: 'Save lead', exact: true}).click();
        await page.waitForURL(/\/leads\/[A-Z0-9]{26}$/);
        await page.getByRole('heading', {name: 'Offcanvas saved enquiry', exact: true}).waitFor();
        report.interactions.push('New lead footer submit saves a real tenant lead');
        await page.goto(base+'/leads');
        await page.keyboard.press('Control+k'); assert(await page.locator('#screen-search').evaluate(node => node.open)); await page.keyboard.press('Escape'); report.interactions.push('Ctrl+K opens workspace search');
        await page.locator('[data-workspace-account] summary').click(); await page.keyboard.press('Escape'); assert(!(await page.locator('[data-workspace-account]').evaluate(node => node.open))); report.interactions.push('Account menu Escape closes');
        await page.goto(base+'/lead-forms/'+local.form);
        const builder = page.locator('[data-form-field-builder]');
        await builder.locator('[data-field-builder-add]').click();
        const row = builder.locator('.client-field-row').last();
        await row.locator('[data-field-label]').fill('Property type'); await row.locator('[data-field-type]').selectOption('select'); await row.locator('[data-field-choices]').fill('Apartment, Villa');
        await row.locator('[data-field-up]').click(); await page.getByRole('button', {name: 'Publish new version', exact: true}).click();
        await page.waitForURL(base+'/lead-forms/'+local.form); await page.getByText('Property type · select').first().waitFor(); report.interactions.push('Visual field builder add, type, choices, reorder and real MySQL publish');
        assert.deepEqual(report.errors, []);
        report.passed = mode === 'verify';
    } finally {
        if (browser) await browser.close(); if (server) server.kill();
        if (owned && fs.existsSync(root+'/.tools/'+filename)) assert.equal(fixture('cleanup'), 'Client fixture cleanup passed');
        fs.writeFileSync(directory+'/'+mode+'.json', JSON.stringify(report, null, 2)+'\n');
    }
    console.log('Client reference review complete; unique MySQL fixture and credentials cleaned up.');
})().catch(error => { console.error(error); process.exitCode = 1; });
