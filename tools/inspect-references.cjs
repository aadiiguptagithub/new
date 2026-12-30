const fs = require('node:fs');
const crypto = require('node:crypto');
const files = ['README.md', 'README-checklist.html', ...fs.readdirSync('reference-ui').map(n => `reference-ui/${n}`)];
for (const file of files) {
  const source = fs.readFileSync(file, 'utf8');
  const scripts = [...source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)].map((m, i) => ({index:i, length:m[1].length, start:m[1].slice(0,180), end:m[1].slice(-300)}));
  const functions = [...new Set([...source.matchAll(/function\s+([\w$]+)\s*\(/g)].map(m => m[1]))];
  console.log(JSON.stringify({file, bytes:Buffer.byteLength(source), sha256:crypto.createHash('sha256').update(source).digest('hex'), lines:source.split(/\r?\n/).length, scripts, functions}));
}
