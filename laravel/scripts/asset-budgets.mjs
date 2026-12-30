import { readFileSync, readdirSync, statSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
const totals = { js: 0, css: 0 };
for (const file of readdirSync('public/build/assets')) {
    const kind = file.split('.').pop();
    if (kind in totals && statSync(`public/build/assets/${file}`).isFile()) totals[kind] += gzipSync(readFileSync(`public/build/assets/${file}`)).length;
}
console.log(JSON.stringify({ gzipBytes: totals, limits: { js: 102400, css: 61440 } }));
if (totals.js > 102400 || totals.css > 61440) process.exitCode = 1;
