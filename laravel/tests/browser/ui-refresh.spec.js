import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { reportPath } from '../../scripts/report-path.mjs';

const screens = {
    platform: ['dashboard','work','companies','company-detail','company-documents','access','subscriptions','invoices','invoice-detail','payments','refunds','reports','tickets','ticket-detail','announcements','staff','logs','general','smtp','email-templates','email-editor','captcha','gateway','backup','branding'],
    workspace: ['dashboard','today-work','leads','lead-detail','call-outcome','site-visits','clients','client-detail','projects','project-detail','documents','boq','measurements','work-groups','quotations','quotation-preview','revisions','catalogue','forms','form-builder','questionnaires','questionnaire-builder','widget-studio','project-settings','lead-statuses','taxonomy','templates','template-editor','branding','marketing','insights','email-settings','captcha-settings','help','tickets','ticket-detail'],
};

for (const panel of ['platform', 'workspace']) {
    test(`${panel} complete UI presentation routes, sticky header, mobile drawers and inline builder`, async ({ page, context }) => {
        test.setTimeout(180000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const base = `http://${panel === 'platform' ? 'admin' : 'app'}.atelier.test:18080`;
        const account = JSON.parse(readFileSync('../.tools/day01-browser.json', 'utf8'))[panel];
        await page.goto(`${base}/login`);
        await page.getByLabel('Email address').fill(account.email);
        await page.getByLabel('Password', { exact: true }).fill(account.password);
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        const observations = [];
        for (const width of [1440, 768, 390]) {
            await page.setViewportSize({ width, height: 900 });
            for (const screen of screens[panel]) {
                const response = await page.goto(`${base}/ui/${screen}`);
                expect(response.status(), `${panel}/${screen}/${width}`).toBe(200);
                await expect(page.locator('.preview-actions > .preview-status')).toHaveText('UI preview · Backend pending');
                const layout = await page.evaluate(() => ({ overflow: document.documentElement.scrollWidth > innerWidth, body: getComputedStyle(document.body).fontSize, header: getComputedStyle(document.querySelector('.workspace-header')).position, title: getComputedStyle(document.querySelector('h1')).fontSize }));
                expect(layout.overflow, `${screen}/${width} overflow`).toBe(false);
                expect(layout.body).toBe('14px');
                expect(layout.header).toBe('sticky');
                observations.push({ screen, width, ...layout });
            }
            await page.goto(`${base}/ui/${panel === 'platform' ? 'companies' : 'leads'}`);
            await page.evaluate(() => scrollTo(0, document.body.scrollHeight));
            expect(await page.locator('.workspace-header').evaluate(el => el.getBoundingClientRect().top)).toBe(0);
            await page.evaluate(() => scrollTo(0, 0));
            expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
            await page.getByRole('button', { name: 'Filters', exact: false }).click();
            await expect(page.getByRole('dialog', { name: 'Filters · UI preview' })).toBeVisible();
            await page.getByRole('radio', { name: panel === 'platform' ? 'Trial' : 'Draft', exact: true }).check();
            await page.getByRole('button', { name: 'Preview selection', exact: true }).click();
            await expect(page.locator('[data-preview-feedback]')).toContainText('no database filtering performed');
            if (width < 850) {
                await page.getByRole('button', { name: 'Open navigation' }).click();
                await expect(page.getByRole('dialog', { name: 'Navigation' })).toBeVisible();
                await page.keyboard.press('Escape');
            }
            await page.screenshot({ path: reportPath(`${panel}-${width}.png`), fullPage: true });
        }
        if (panel === 'workspace') {
            await page.setViewportSize({ width: 1440, height: 900 });
            await page.goto(`${base}/ui/lead-detail`);
            await page.getByRole('button', { name: 'Call outcome', exact: true }).click();
            await page.getByRole('button', { name: 'Add question', exact: true }).click();
            await page.getByLabel('Question', { exact: true }).fill('Preferred rooms?');
            await page.getByLabel('Answer type').selectOption('Multiple choice');
            await expect(page.getByLabel('Options, one per line')).toBeVisible();
            await expect(page.getByRole('button', { name: 'Save outcome · Backend pending' })).toBeDisabled();
            await page.keyboard.press('Escape');
            await page.goto(`${base}/ui/widget-studio`);
            await page.locator('[data-widget-controls]').getByLabel('Heading', { exact: true }).fill('A preview heading');
            await expect(page.locator('[data-widget-title]')).toHaveText('A preview heading');
            await page.getByRole('button', { name: 'Mobile', exact: true }).click();
            await expect(page.locator('.studio-browser')).toHaveClass(/studio-mobile/);
        }
        expect(errors).toEqual([]);
        writeFileSync(reportPath(`${panel}-screen-layouts.json`), JSON.stringify(observations, null, 2));
        // Inspect the immutable prototype in a separate browser page; never load it as application code.
        const reference = await context.newPage();
        await reference.route('https://**/*', route => route.abort());
        await reference.goto(pathToFileURL(resolve(`../reference-ui/${panel === 'platform' ? 'atelier-boq-super-admin-orange-v4.html' : 'atelier-boq-manager-orange-v61.html'}`)).href, { waitUntil: 'domcontentloaded' });
        await reference.setViewportSize({ width: 1440, height: 900 });
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(`${base}/ui/dashboard`);
        const referenceStyles = await reference.evaluate(() => {
            const selectors = ['body', '.sidebar', '.side', '.topbar', '.hero h1', '.page-head h1'];
            return Object.fromEntries(selectors.map(selector => { const el = document.querySelector(selector); const s = el && getComputedStyle(el); return [selector, s ? { fontFamily: s.fontFamily, fontSize: s.fontSize, background: s.backgroundColor, width: s.width, height: s.height } : null]; }));
        });
        const appStyles = await page.evaluate(() => ({ body: getComputedStyle(document.body).fontSize, sidebar: getComputedStyle(document.querySelector('.sidebar')).width, header: getComputedStyle(document.querySelector('.topbar')).height, headerBackground: getComputedStyle(document.querySelector('.topbar')).backgroundColor, title: getComputedStyle(document.querySelector('h1')).fontSize }));
        expect(appStyles.body).toBe(referenceStyles.body.fontSize);
        expect(appStyles.sidebar).toBe(referenceStyles[panel === 'platform' ? '.sidebar' : '.side'].width);
        expect(appStyles.header).toBe(referenceStyles['.topbar'].height);
        expect(appStyles.headerBackground).toBe(panel === 'workspace' ? 'rgb(255, 255, 255)' : referenceStyles['.topbar'].background);
        if (panel === 'workspace') {
            const palette = await page.evaluate(() => {
                const styles = getComputedStyle(document.body);
                return { canvas: styles.backgroundColor, brand: styles.getPropertyValue('--color-brand').trim() };
            });
            expect(palette).toEqual({ canvas: 'rgb(243, 245, 248)', brand: '#142d4e' });
        }
        expect(appStyles.title).toBe(referenceStyles[panel === 'platform' ? '.hero h1' : '.page-head h1'].fontSize);
        writeFileSync(reportPath(`${panel}-reference-comparison.json`), JSON.stringify({ viewport:1440, app:appStyles, source:referenceStyles, compared:'Body/title font size, rail width, header height/background; prototype sample data excluded.' },null,2));
        writeFileSync(reportPath(`${panel}-reference-styles.json`), JSON.stringify(referenceStyles, null, 2));
        mkdirSync(reportPath('reference'), { recursive: true });
        await reference.screenshot({ path: reportPath(`reference/${panel}-1440.png`), fullPage: false });
        await reference.close();
    });
}
