import { test, expect } from '@playwright/test';
import { readFileSync, writeFileSync } from 'node:fs';
import { reportPath } from '../../scripts/report-path.mjs';

test('cold login waits for blocking CSS and preloads one local font without layout shift', async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(() => {
        window.loadingShift = 0;
        new PerformanceObserver(list => {
            for (const entry of list.getEntries()) if (!entry.hadRecentInput) window.loadingShift += entry.value;
        }).observe({ type: 'layout-shift', buffered: true });
    });
    await page.route('**/*.css', async route => {
        await new Promise(resolve => setTimeout(resolve, 200));
        await route.continue();
    });
    await page.goto('http://admin.atelier.test:18080/login');
    await page.evaluate(() => document.fonts.ready);
    await expect(page.getByRole('heading', { name: 'Welcome back' })).toBeVisible();
    const metrics = await page.evaluate(() => ({
        cssEnd: performance.getEntriesByType('resource').find(r => r.name.endsWith('.css')).responseEnd,
        paint: performance.getEntriesByName('first-contentful-paint')[0]?.startTime,
        fontLoaded: document.fonts.check('14px "Outfit Variable"'),
        fontRequests: performance.getEntriesByType('resource').filter(r => /outfit-latin-wght.*woff2/.test(r.name)).length,
        shift: window.loadingShift,
        preload: document.querySelector('link[rel="preload"][as="font"]')?.crossOrigin,
    }));
    expect(metrics.paint).toBeGreaterThanOrEqual(metrics.cssEnd - 5);
    expect(metrics.fontLoaded).toBe(true);
    expect(metrics.fontRequests).toBe(1);
    expect(metrics.preload).toBe('anonymous');
    expect(metrics.shift).toBeLessThan(0.03);
    expect(errors).toEqual([]);
    writeFileSync(reportPath('cold-load.json'), JSON.stringify(metrics, null, 2));
});

test('implemented platform sidebar routes preserve styled pages and secure navigation', async ({ page }) => {
    const account = JSON.parse(readFileSync('../.tools/day01-browser.json', 'utf8')).platform;
    const base = 'http://admin.atelier.test:18080';
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(`${base}/login`);
    await page.getByLabel('Email address').fill(account.email);
    await page.getByLabel('Password', { exact: true }).fill(account.password);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await page.evaluate(() => document.fonts.ready);
    const warmedAssets = new Set(await page.evaluate(() => performance.getEntriesByType('resource').filter(r => /\.(css|woff2)$/.test(r.name)).map(r => r.name)));
    const samples = [];
    for (const name of ['Account security', 'Plans & pricing', 'Dashboard', 'Plans & pricing']) {
        await page.evaluate(() => performance.clearResourceTimings());
        const start = Date.now();
        const link = page.locator('.sidebar').getByRole('link', { name, exact: true });
        const destination = await link.evaluate(anchor => anchor.href);
        await Promise.all([page.waitForURL(destination, { waitUntil: 'load' }), link.click()]);
        await page.evaluate(() => document.fonts.ready);
        await expect(page.locator('.sidebar')).toBeVisible();
        expect(await page.locator('body').evaluate(e => getComputedStyle(e).fontSize)).toBe('14px');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        const assets = await page.evaluate(() => performance.getEntriesByType('resource').filter(r => /\.(css|woff2)$/.test(r.name)).map(r => ({ name: r.name, transferSize: r.transferSize })));
        // A page may introduce a previously unused font subset. Reused assets must stay cached.
        const reused = assets.filter(asset => warmedAssets.has(asset.name));
        expect(reused.every(asset => asset.transferSize === 0), JSON.stringify(reused)).toBe(true);
        for (const asset of assets) warmedAssets.add(asset.name);
        samples.push({ route: new URL(page.url()).pathname, elapsedMs: Date.now() - start, ttfbMs: await page.evaluate(() => { const n = performance.getEntriesByType('navigation')[0]; return n.responseStart - n.requestStart; }) });
    }
    expect(errors).toEqual([]);
    writeFileSync(reportPath('sidebar-navigation.json'), JSON.stringify({ scope: 'Local disposable owner, full HTTP navigation; timings are observations, not a production SLA.', samples }, null, 2));
});
