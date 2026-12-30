import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { reportPath } from './report-path.mjs';

const binary = fileURLToPath(new URL('../node_modules/jscpd/bin/jscpd', import.meta.url));
const result = spawnSync(process.execPath, [binary, 'app', 'resources', '--min-lines', '12', '--min-tokens', '100', '--threshold', '0', '--reporters', 'console,json', '--output', reportPath('duplication')], { stdio: 'inherit' });
if (result.error) throw result.error;
process.exitCode = result.status ?? 1;
