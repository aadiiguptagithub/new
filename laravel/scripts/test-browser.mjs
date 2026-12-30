import { readdirSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { resolve } from 'node:path';

const playwright = resolve('node_modules/playwright/cli.js');
const requested = process.argv.slice(2);
if (requested.length > 0) {
    const result = spawnSync(process.execPath, [playwright, 'test', ...requested], { stdio: 'inherit' });
    process.exit(result.status ?? 1);
}

const reports = process.env.ATELIER_REPORT_DIR || 'artifacts/test-reports/day-02/browser';
const specs = readdirSync('tests/browser').filter(name => name.endsWith('.spec.js'));
let failed = false;

// Each spec enrolls its own disposable accounts using Playwright's global setup.
for (const spec of specs) {
    const name = spec.replace('.spec.js', '');
    const result = spawnSync(process.execPath, [playwright, 'test', `tests/browser/${spec}`], {
        stdio: 'inherit',
        env: { ...process.env, ATELIER_REPORT_DIR: `${reports}/${name}` },
    });
    console.log(`${name} exit=${result.status ?? 1}`);
    failed ||= result.status !== 0;
}

process.exitCode = failed ? 1 : 0;
