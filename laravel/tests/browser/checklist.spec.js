import { test, expect } from '@playwright/test';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { readFileSync } from 'node:fs';

test('checklist imports canonical evidence and keeps later days pending', async ({ page }) => {
    const { state } = JSON.parse(readFileSync('../docs/module-status.json', 'utf8'));
    await page.goto(pathToFileURL(resolve('../README-checklist.html')).href);
    page.on('dialog', dialog => dialog.accept());
    await page.locator('#reset').click();
    await expect(page.locator('[data-id="F02"] [data-role="status"]')).toHaveText('Not started');
    await page.locator('#file').setInputFiles(resolve('../docs/module-status.json'));
    await expect(page.locator('[data-id="F02"] [data-role="status"]')).toHaveText('Passed');
    for (const id of ['F01','F03','F04','F05','S01','S04','B06','B07','S03','B01','B02']) {
        const status = page.locator(`[data-id="${id}"] [data-role="status"]`);
        if (state[id].done && state[id].checks.every(Boolean)) await expect(status).toHaveText('Passed');
        else await expect(status).not.toHaveText('Passed');
    }
});
