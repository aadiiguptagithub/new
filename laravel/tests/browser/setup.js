import { execFileSync } from 'node:child_process';

export default function setup() {
    execFileSync(process.env.ATELIER_PHP || 'php', ['artisan', 'foundation:browser-fixtures', '--no-interaction'], { env: { ...process.env, APP_ENV: 'testing' }, stdio: 'pipe' });
}
