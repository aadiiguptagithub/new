import { mkdirSync } from 'node:fs';
import { dirname, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const allowed = resolve(root, 'artifacts/test-reports');
const directory = resolve(root, process.env.ATELIER_REPORT_DIR || 'artifacts/test-reports/day-02/part-a');
const location = relative(allowed, directory);
if (location === '..' || location.startsWith(`..${sep}`) || resolve(allowed, location) !== directory) throw new Error('Report path must stay under artifacts/test-reports.');
mkdirSync(directory, { recursive: true });
export const reportPath = name => resolve(directory, name);
