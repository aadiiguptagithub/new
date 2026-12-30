import { defineConfig } from '@playwright/test';
import { reportPath } from './scripts/report-path.mjs';

export default defineConfig({
    testDir: './tests/browser',
    workers: 1,
    globalSetup: './tests/browser/setup.js',
    globalTeardown: './tests/browser/teardown.js',
    timeout: 90000,
    reporter: [['list'], ['junit', { outputFile: reportPath('browser.xml') }]],
    outputDir: '../artifacts/private/browser',
    use: {
        browserName: 'chromium',
        headless: true,
        launchOptions: { args: ['--host-resolver-rules=MAP *.atelier.test 127.0.0.1', '--no-proxy-server'] },
        screenshot: 'off',
        trace: 'off',
    },
    webServer: {
        command: process.env.ATELIER_FAST_SERVER === '1' && process.platform === 'win32'
            ? 'powershell -NoProfile -ExecutionPolicy Bypass -File ../tools/start-app.ps1 -Port 18080'
            : (process.env.ATELIER_PHP ? `"${process.env.ATELIER_PHP}" -S 127.0.0.1:18080 -t public` : 'php -S 127.0.0.1:18080 -t public'),
        url: 'http://127.0.0.1:18080/up',
        reuseExistingServer: !process.env.CI,
        env: { APP_ENV: 'testing', APP_URL: 'http://app.atelier.test:18080' },
    },
});
