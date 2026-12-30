import { execFileSync } from 'node:child_process';

export default function teardown() {
    execFileSync(process.env.ATELIER_PHP || 'php', ['artisan', 'foundation:browser-fixtures', '--cleanup', '--no-interaction'], { env: { ...process.env, APP_ENV: 'testing' }, stdio: 'pipe' });
}
