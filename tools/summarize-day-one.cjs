const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname,'..');
const reportDir = path.join(root,'artifacts/test-reports/day-01');
const read = name => fs.readFileSync(path.join(reportDir,name),'utf8').replace(/^\uFEFF/,'');
const manifest = JSON.parse(read('v61-verification.json'));
if (manifest.checks.length !== 13 || manifest.checks.some(check => check.exitCode !== 0)) throw new Error('Final verification is incomplete or failed');
const xml = read('v61-coverage.xml');
const attr = (source,name) => Number(source.match(new RegExp(`\\b${name}="(\\d+)"`))?.[1] || 0);
const files = [...xml.matchAll(/<file name="([^"]+)">([\s\S]*?)<\/file>/g)].map(([,name,body]) => {
  const metrics = body.match(/<metrics[^>]+\/>/)[0];
  return {name:name.replaceAll('\\','/').split('/laravel/app/').pop(), statements:attr(metrics,'statements'), covered:attr(metrics,'coveredstatements')};
});
function totals(selected) {
  const statements = selected.reduce((sum,file)=>sum+file.statements,0);
  const covered = selected.reduce((sum,file)=>sum+file.covered,0);
  return {statements,covered,percent:Number((covered/statements*100).toFixed(2))};
}
const coverage = {
  scope:'PHPUnit process only; independent HTTP browser/queue workers are not merged. Line coverage, not branch coverage or production certification.',
  application:totals(files),
  domain:totals(files.filter(file=>file.name.startsWith('Domain/'))),
  tenantAuthorization:totals(files.filter(file=>file.name.startsWith('Domain/Tenancy/') || file.name.startsWith('Policies/') || file.name==='Http/Middleware/ResolveTenant.php' || file.name==='Domain/Identity/Permission.php')),
  files,
};
if (coverage.domain.percent < 80 || coverage.tenantAuthorization.percent < 90) throw new Error('Measured domain or tenant authorization target not reached');
fs.writeFileSync(path.join(reportDir,'v61-coverage-summary.json'),JSON.stringify(coverage,null,2)+'\n');
const suite = read('v61-final.xml').match(/<testsuite\s[^>]+>/)[0];
const browser = read('browser.xml').match(/<testsuites\s[^>]+>/)[0];
manifest.results = {pest:{tests:attr(suite,'tests'),assertions:attr(suite,'assertions'),failures:attr(suite,'failures'),errors:attr(suite,'errors'),skipped:attr(suite,'skipped')}, browser:{tests:attr(browser,'tests'),failures:attr(browser,'failures'),errors:attr(browser,'errors'),skipped:attr(browser,'skipped')}, coverage};
if (manifest.results.pest.failures || manifest.results.pest.errors || manifest.results.browser.failures || manifest.results.browser.errors || manifest.results.pest.skipped || manifest.results.browser.skipped || !manifest.results.browser.tests || !manifest.results.pest.tests) throw new Error('A test failed, skipped or was not executed');
manifest.dayOneAcceptance = 'pass';
manifest.notRun = ['Remote GitHub Actions execution','Day 2–7 business modules and provider certifications','Staging ASVS/ZAP, load tests, backup restore and production release gates'];
fs.writeFileSync(path.join(reportDir,'v61-verification.json'),JSON.stringify(manifest,null,2)+'\n');
console.log(JSON.stringify({sourceCommit:manifest.sourceCommit,pest:manifest.results.pest,browser:manifest.results.browser,coverage:{application:coverage.application,domain:coverage.domain,tenantAuthorization:coverage.tenantAuthorization}},null,2));
