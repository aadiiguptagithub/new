const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const readJSON = name => JSON.parse(fs.readFileSync(path.join(root,name),'utf8').replace(/^\uFEFF/,''));
const manifest = readJSON('artifacts/test-reports/day-01/v61-verification.json');
if (manifest.dayOneAcceptance !== 'pass' || manifest.checks.length !== 13 || manifest.checks.some(check=>check.exitCode!==0)) throw new Error('Verified Day 1 evidence required before recording passes');
const htmlPath = path.join(root,'README-checklist.html');
let html = fs.readFileSync(htmlPath,'utf8');
const catalog = JSON.parse(html.match(/id="data">([\s\S]*?)<\/script>/)[1]);
const {state} = readJSON('docs/module-status.json');
const notes = {
 F01:'V61 and unchanged Super Admin inventory/hash/architecture checks, lockfiles, strict Composer validation and API contract lint pass. All four Actions pins verified against official tags. Local CI-equivalent commands executed; remote GitHub Actions has not run.',
 F02:'Real MySQL migration rollback/reapply, transactions, composite FK rejection, concurrent lock competition, durable retry across worker processes, indexes and EXPLAIN pass. No Redis drivers or packages installed.',
 F03:'V61 reusable shell, context, navigation, chip filters, switch drawer, badges, tables and forms. Five Chromium tests pass with axe, keyboard/Escape, responsive 1440/768/390px and print checks. ESLint, Stylelint, zero duplication and budgets pass. JS 598 / CSS 3221 bytes gzip. Safe CSS coverage reviewed; dynamic/auth states preserved.',
 F04:'Actual password and Fortify TOTP enrollment/login on both panels, recovery reuse denial, reset/verification expiry and replay, CSRF, normalized rate limits, absolute expiry, isolated cookie tampering and sensitive revocation pass. Encrypted verification/reset notifications delivered through database worker to loopback Mailpit.',
 F05:'Actor-only workspace directory/switch, scoped opaque membership endpoint/policy, independent full role matrix, tenant A/B denial/suspension and cross-context write/delete rejection pass. Real MySQL composite session FK; tenant-namespaced cache and queued job finally cleanup pass. Future exports/files remain absent (404), not implemented or certified.'
};
for (const item of catalog.modules.filter(item=>item.day===1)) {
  state[item.id] = {...state[item.id],done:true,checks:item.checks.map(()=>true),outcome:'pass',commit:manifest.sourceCommit,environment:manifest.environment,evidence:'artifacts/test-reports/day-01/v61-verification.json',owner:'Codex',notes:notes[item.id]};
}
for (const item of catalog.modules.filter(item=>item.day>1)) {
  if (!state[item.id]?.done && state[item.id]?.outcome==='pending') state[item.id].notes='Not started. Day 1 local acceptance is verified; later business work remains on its assigned roadmap day.';
}
for (const item of catalog.suites.filter(item=>/^Q0[1-7]$/.test(item.id))) {
  state[item.id].notes=`Day 1 subset executed: ${manifest.results.pest.tests} Pest tests / ${manifest.results.pest.assertions} assertions and ${manifest.results.browser.tests} Chromium tests overall, zero failures/skips. See v61-verification.json. This is not a blanket pass for later business/provider/release scenarios.`;
  state[item.id].evidence='artifacts/test-reports/day-01/v61-verification.json';
  state[item.id].commit=manifest.sourceCommit;
}
fs.writeFileSync(path.join(root,'docs/module-status.json'),JSON.stringify({schema:1,exportedAt:new Date().toISOString(),state},null,2)+'\n');
const embedded = `<script type="application/json" id="recorded-progress">${JSON.stringify(state).replaceAll('<','\\u003c')}</script>`;
html = html.replace(/<script type="application\/json" id="recorded-progress">[\s\S]*?<\/script>/,embedded);
fs.writeFileSync(htmlPath,html);
console.log(`F01–F05 evidence synchronized for ${manifest.sourceCommit}; later module states preserved.`);
