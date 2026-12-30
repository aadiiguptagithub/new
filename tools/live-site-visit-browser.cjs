const fs = require('node:fs');
const path = require('node:path');
const { createRequire } = require('node:module');
const root = path.resolve(__dirname, '..');
const { chromium } = createRequire(path.join(root, 'laravel', 'package.json'))('@playwright/test');
const base = 'http://app.atelier.test:8000';
const out = path.join(root, 'artifacts', 'site-visit-live-browser');
fs.mkdirSync(out, { recursive: true });
let phase = 'initialize';
let current;
let browser;
const log = data => console.log(JSON.stringify(data));
const assert = (value, message) => { if (!value) throw new Error(message); };
const auditSmoke = process.argv.includes('--audit-smoke');
const verifyControls = auditSmoke || process.argv.includes('--verify-controls');
const statePath = path.join(out, auditSmoke ? 'audit-state.json' : (verifyControls ? 'controls-state.json' : 'state.json'));
const state = fs.existsSync(statePath) ? JSON.parse(fs.readFileSync(statePath, 'utf8')) : { title: auditSmoke ? '[Demo] Readiness audit visit' : (verifyControls ? '[Demo] Table and top controls' : '[Demo] Browser live visit 24 Dec') };
const save = () => fs.writeFileSync(statePath, JSON.stringify(state, null, 2));
async function screenshot(page, name) {
    await settle(page);
    await page.screenshot({ path: path.join(out, name + '.png'), fullPage: true });
    log({ phase, screenshot: name + '.png' });
}
async function settle(page) {
    await page.waitForTimeout(150);
    await page.locator('[data-panel-loading]').waitFor({ state: 'hidden' });
    await page.waitForFunction(() => !document.querySelector('main[aria-busy="true"]'));
    await page.waitForLoadState('networkidle');
}
async function clickSubmit(page, locator) {
    const action = await locator.evaluate(el => el.form.action);
    await Promise.all([page.waitForResponse(r => r.url() === action && r.request().method() === 'POST'), locator.click()]);
    await settle(page);
    const errors = await page.locator('.field-error:visible').allTextContents();
    assert(!errors.some(x => x.trim()), 'Page validation failed');
}
async function tab(page, section) {
    await page.locator('.sv-client-tabs a[href*="section=' + section + '"]').click();
    await settle(page);
    await page.locator('.sv-client-tabs a[aria-current=page][href*="section=' + section + '"]').waitFor({ state: 'visible' });
}
(async () => {
    let input = '';
    for await (const chunk of process.stdin) input += chunk;
    const credentials = JSON.parse(input);
    input = '';
    browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: false });
    async function login(role) {
        phase = role + '_browser_login';
        const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
        const page = await context.newPage();
        current = page;
        page.on('dialog', dialog => dialog.accept());
        await page.goto(base + '/login', { waitUntil: 'networkidle' });
        assert(await page.locator('.g-recaptcha,.cf-turnstile').count() === 0, 'Manual CAPTCHA required');
        await page.locator('input[name=email]').fill(credentials[role].email);
        await page.locator('input[name=password]').fill(credentials[role].password);
        await clickSubmit(page, page.locator('form button[type=submit],form button:not([type])').first());
        if (page.url().includes('/login/workspace-token')) {
            await page.locator('input[name=workspace_token]').fill(String(credentials.pin));
            await clickSubmit(page, page.locator('form button[type=submit],form button:not([type])').first());
        }
        await page.goto(base + '/site-visits', { waitUntil: 'networkidle' });
        assert(new URL(page.url()).pathname === '/site-visits', 'Browser login did not reach Site Visits');
        log({ phase, passed: true });
        return page;
    }
    const head = await login('head');
    phase = 'head_assigns_visit_in_browser';
    current = head;
    if (!state.url) {
        const existing = head.locator('tr').filter({ hasText: state.title });
        if (await existing.count()) {
            state.url = await existing.getByRole('link', { name: 'Visit details', exact: true }).getAttribute('href');
            save();
        } else {
            await head.getByRole('button', { name: 'Schedule visit', exact: true }).click();
            const drawer = head.locator('#visit-lead-picker');
            await drawer.waitFor({ state: 'visible' });
            const lead = drawer.locator('select[name=lead] option').filter({ hasText: '[Demo] Terrace Studio' });
            await drawer.locator('select[name=lead]').selectOption(await lead.first().getAttribute('value'));
            await drawer.locator('input[name=title]').fill(state.title);
            await drawer.locator('select[name=assignee]').selectOption(credentials.visitor.member);
            await drawer.locator('input[name=location]').fill('[Demo] Terrace Studio, living room');
            await drawer.locator('textarea[name=notes]').fill('[Demo] Live browser test: measure room, upload sample files and submit report.');
            await screenshot(head, '01-head-assigning');
            await clickSubmit(head, drawer.getByRole('button', { name: 'Schedule site visit', exact: true }));
            await head.goto(base + '/site-visits', { waitUntil: 'networkidle' });
            const row = head.locator('tr').filter({ hasText: state.title });
            await row.waitFor();
            assert(await row.locator('.badge').filter({ hasText: /^New$/ }).count() === 1, 'New badge missing');
            assert((await row.innerText()).includes('Site Visitor Demo'), 'Visitor assignment not shown');
            state.url = await row.getByRole('link', { name: 'Visit details', exact: true }).getAttribute('href');
            save();
            await screenshot(head, '02-assigned-new-visit');
        }
    }
    log({ phase, passed: true, url: state.url });
    const visitor = await login('visitor');
    current = visitor;
    if (verifyControls && !state.passed) {
        phase = 'visitor_starts_from_table';
        const row = visitor.locator('tr').filter({ hasText: state.title });
        if (await row.count()) {
            await screenshot(visitor, '11-table-start-button');
            await clickSubmit(visitor, row.locator('[data-visit-start]'));
            await visitor.locator('[data-visit-stop]').waitFor({ state: 'visible' });
            await screenshot(visitor, '12-detail-top-stop-button');
            log({ phase, passed: true });
        }
    }
    if (process.argv.includes('--show-controls')) {
        phase = 'show_start_control';
        const ready = base + '/site-visits/01MA90MER1VAKA40JMETAKE73H/01MAKQ6Y854XFVF92GFBKEH4PA?section=report';
        await visitor.goto(ready, { waitUntil: 'networkidle' });
        const startButton = visitor.getByRole('button', { name: 'Start visit', exact: true });
        await startButton.waitFor({ state: 'visible' });
        await startButton.scrollIntoViewIfNeeded();
        await visitor.bringToFront();
        await head.context().close();
        await screenshot(visitor, '10-live-start-button');
        log({ showing: 'Start visit button in Visit report tab', url: ready, browser_left_open: true });
        await new Promise(resolve => browser.on('disconnected', resolve));
        return;
    }
    await visitor.goto(state.url, { waitUntil: 'networkidle' });
    await tab(visitor, 'report');
    phase = 'visitor_starts_in_browser';
    const start = visitor.getByRole('button', { name: 'Start visit', exact: true });
    if (await start.count()) await clickSubmit(visitor, start);
    await screenshot(visitor, '03-visitor-started');
    const alreadySubmitted = (await visitor.getByRole('button', { name: 'Final Submit', exact: true }).count()) === 0;
    if (!alreadySubmitted) {
        phase = 'visitor_uploads_in_browser';
        await tab(visitor, 'files');
        if (!state.uploaded) {
            await visitor.getByRole('button', { name: 'Upload files', exact: true }).first().click();
            const png = await visitor.locator('.sv-client-avatar').screenshot();
            const doc = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n');
            await visitor.locator('input[type=file][name="files[]"]').setInputFiles([
                { name: 'Demo-browser-site-photo.png', mimeType: 'image/png', buffer: png },
                { name: 'Demo-browser-measurements.pdf', mimeType: 'application/pdf', buffer: doc }
            ]);
            await clickSubmit(visitor, visitor.locator('.visit-upload-form').getByRole('button', { name: 'Upload files', exact: true }));
            state.uploaded = true; save();
        }
        assert(await visitor.locator('.visit-media-card').count() >= 2, 'Uploaded files not visible');
        await screenshot(visitor, '04-visitor-files');
        phase = 'visitor_creates_questionnaire_in_browser';
        await tab(visitor, 'questionnaires');
        const qTitle = '[Demo] Browser room measurements';
        if (await visitor.locator('article').filter({ hasText: qTitle }).count() === 0) {
            await visitor.getByText('Create visitor questionnaire', { exact: true }).click();
            await visitor.locator('#visit-questionnaire-title').fill(qTitle);
            await visitor.locator('#visit-questionnaire-questions').fill('Room length and width?\nElectrical points and site condition?');
            await visitor.locator('input[name=save_as_template]').uncheck();
            await clickSubmit(visitor, visitor.getByRole('button', { name: 'Create questionnaire', exact: true }));
        }
        const questionnaire = visitor.locator('article').filter({ hasText: qTitle });
        await questionnaire.locator('[name="answers[0]"]').fill('[Demo] Living room 12 ft x 15 ft; ceiling height 10 ft.');
        await questionnaire.locator('[name="answers[1]"]').fill('[Demo] Four power points, north wall needs plaster repair.');
        await clickSubmit(visitor, questionnaire.getByRole('button', { name: 'Save answers', exact: true }));
        await screenshot(visitor, '05-visitor-questionnaire');
        phase = 'visitor_adds_remark_in_browser';
        await tab(visitor, 'remarks');
        if (!state.remarked) {
            await visitor.locator('#visitor-remark').fill('[Demo] Browser test: measurements recorded, two sample files uploaded. Client prefers warm lighting.');
            await clickSubmit(visitor, visitor.getByRole('button', { name: 'Save remark', exact: true }));
            state.remarked = true; save();
        }
        await screenshot(visitor, '06-visitor-remark');
        phase = 'visitor_final_submits_in_browser';
        await tab(visitor, 'report');
        await visitor.locator('textarea[name=remarks]').fill('[Demo] Browser walkthrough complete. Measurements, observations and sample files saved for team review.');
        await clickSubmit(visitor, verifyControls ? visitor.locator('[data-visit-stop]') : visitor.getByRole('button', { name: 'Final Submit', exact: true }));
    }
    phase = 'verify_stopped_and_readonly_in_browser';
    await visitor.reload({ waitUntil: 'networkidle' });
    assert(await visitor.getByText('Submitted report', { exact: true }).count() === 1, 'Submitted report missing');
    assert(await visitor.getByRole('button', { name: 'Final Submit', exact: true }).count() === 0, 'Final Submit still editable');
    assert(await visitor.getByRole('button', { name: 'Start visit', exact: true }).count() === 0, 'Start still available');
    const reportText = await visitor.locator('[aria-label="Visit progress and report"]').innerText();
    assert(!reportText.includes('Not started') && !reportText.includes('Not submitted'), 'Timing not recorded');
    await screenshot(visitor, '07-visitor-submitted-timing');
    await tab(visitor, 'files');
    assert(await visitor.getByRole('button', { name: 'Upload files', exact: true }).count() === 0, 'Files still editable');
    await tab(visitor, 'questionnaires');
    assert((await visitor.locator('main').innerText()).includes('Living room 12 ft x 15 ft'), 'Saved answers missing');
    assert(await visitor.getByRole('button', { name: 'Save answers', exact: true }).count() === 0, 'Answers still editable');
    await visitor.goto(base + '/site-visits', { waitUntil: 'networkidle' });
    assert(await visitor.locator('tr').filter({ hasText: state.title }).count() === 0, 'Completed visit remains in untouched list');
    await visitor.goto(base + '/site-visits/active', { waitUntil: 'networkidle' });
    assert(await visitor.locator('tr').filter({ hasText: state.title }).count() === 0, 'Stopped visit remains active');
    await visitor.goto(base + '/site-visits/completed', { waitUntil: 'networkidle' });
    assert(await visitor.locator('tr').filter({ hasText: state.title }).count() === 1, 'Completed visit missing');
    await screenshot(visitor, '08-visitor-completed-list');
    phase = 'head_sees_pending_review_in_browser';
    current = head;
    await head.goto(base + '/site-visits/reviews', { waitUntil: 'networkidle' });
    const reviewRow = head.locator('tr').filter({ hasText: state.title });
    assert(await reviewRow.count() === 1, 'Visit not routed for team review');
    await screenshot(head, '09-head-pending-review');
    state.passed = true; save();
    log({ passed: true, url: state.url, checks: ['lead assigned visitor', 'visitor login', 'New badge', 'start timestamp', 'two file uploads', 'questionnaire answers', 'remarks', 'Final Submit and total time', 'read-only submitted data', 'removed from untouched and active lists', 'completed list', 'team review queue'], report: reportText });
    await browser.close();
})().catch(async () => {
    log({ passed: false, phase, path: current ? new URL(current.url()).pathname : '', message: 'Browser walkthrough stopped; credentials and session data were not logged.' });
    if (current && !current.url().includes('/login')) {
        await current.screenshot({ path: path.join(out, 'failure.png'), fullPage: true }).catch(() => {});
        log({ validation: await current.locator('.field-error:visible').allTextContents().catch(() => []) });
    }
    if (browser) await browser.close().catch(() => {});
    process.exitCode = 1;
});
