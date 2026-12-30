import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

for (const host of ['admin.atelier.test', 'app.atelier.test']) {
    test(`F03 ${host} accessible login, mobile, keyboard drawer and print`, async ({ page }) => {
        await page.coverage.startCSSCoverage();
        await page.coverage.startJSCoverage();
        await page.goto(`http://${host}:18080/login`);
        await expect(page.getByRole('heading', { name: 'Welcome back' })).toBeVisible();
        await expect(page.getByLabel('Email address')).toHaveJSProperty('required', true);
        const accessibility = await new AxeBuilder({ page }).analyze();
        expect(accessibility.violations).toEqual([]);
        await page.getByRole('button', { name: 'Help with signing in' }).focus();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('dialog')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).not.toBeVisible();
        await expect(page.getByRole('button', { name: 'Help with signing in' })).toBeFocused();
        await page.setViewportSize({ width: 390, height: 844 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        await expect(page.getByLabel('Email address')).toBeVisible();
        await page.emulateMedia({ media: 'print' });
        await expect(page.getByRole('button', { name: 'Sign in', exact: true })).not.toBeVisible();
        await page.emulateMedia({ media: 'screen' });
        const css = await page.coverage.stopCSSCoverage();
        const js = await page.coverage.stopJSCoverage();
        await test.info().attach('coverage-summary', { body: JSON.stringify({ css: css.map(x => ({ url: x.url, bytes: x.text.length, used: x.ranges.reduce((s, r) => s + r.end - r.start, 0) })), js: js.map(x => ({ url: x.url, bytes: x.source?.length })) }), contentType: 'application/json' });
    });
}
