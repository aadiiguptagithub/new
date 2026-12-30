const fs = require('node:fs');
const path = require('node:path');
(async () => {
  const response = await fetch('https://xdebug.org/files/php_xdebug-3.5.3-8.4-nts-vs17-x86_64.dll');
  if (!response.ok) throw new Error(`Official download returned ${response.status}`);
  fs.writeFileSync(path.resolve(__dirname, '../.tools/php/ext/php_xdebug-3.5.3-8.4-nts-vs17-x86_64.dll'), Buffer.from(await response.arrayBuffer()));
})().catch(error => { console.error(error.message); process.exitCode = 1; });
