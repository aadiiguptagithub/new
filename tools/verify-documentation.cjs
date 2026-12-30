const fs = require('node:fs');
const path = require('node:path');
const cp = require('node:child_process');
const crypto = require('node:crypto');
const assert = require('node:assert/strict');
const acorn = require('../laravel/node_modules/acorn');

const root = path.resolve(__dirname, '..');
process.chdir(root);
const argument = name => process.argv[process.argv.indexOf(name) + 1];
const baseline = process.argv.includes('--baseline') ? argument('--baseline') : 'e499223';
const stamp = new Date().toISOString().replace(/[:.]/g, '-');
const destination = process.argv.includes('--report') ? argument('--report') : `artifacts/test-reports/documentation/2026-11-28/verification-${stamp}.json`;
const reportPath = path.resolve(root, destination);
assert(reportPath.startsWith(path.join(root, 'artifacts/test-reports/documentation') + path.sep), 'Report must stay inside documentation evidence');
assert(!fs.existsSync(reportPath), 'Do not overwrite existing evidence; choose another report filename');
fs.mkdirSync(path.dirname(reportPath), { recursive:true });
const git = (...args) => cp.execFileSync('C:/Program Files/Git/cmd/git.exe', ['-c', 'safe.directory='+root.replaceAll('\\','/'), ...args], {encoding:'utf8', maxBuffer:6000000}).trimEnd();
const old = file => git('show', `${baseline}:${file}`);
const read = file => fs.readFileSync(path.join(root,file),'utf8');
const digest = value => crypto.createHash('sha256').update(value).digest('hex');
const script = (source,id) => {
  const match=source.match(new RegExp(`<script[^>]*id="${id}"[^>]*>([\\s\\S]*?)<\\/script>`));
  assert(match, 'Missing embedded '+id); return match[1];
};
const checks=[];
function check(name,action) {
  try { const detail=action(); checks.push({name,outcome:'pass',detail:detail??null}); }
  catch(error) { checks.push({name,outcome:'fail',error:error.message}); }
}
const docs=['PRD.md','ARCHITECTURE.md','RULES.md','DESIGN.md','TASKS.md','MEMORY.md'];
const html=read('README-checklist.html');
const oldHtml=old('README-checklist.html');
const catalog=JSON.parse(script(html,'data'));
const progress=JSON.parse(read('docs/module-status.json'));
const report={schema:1,clientDate:'2026-11-28',generatedAtUtc:new Date().toISOString(),scope:'Documentation/development contract only; no business implementation or runtime assessment',sourceCommit:git('rev-parse','HEAD'),baselineCommit:git('rev-parse',baseline),checks};

check('Six complete root documents exist',()=>{
  for(const file of docs){const value=read(file);assert(value.startsWith('# '),file+' needs a title');assert(value.split(/\s+/).length>=350,file+' is incomplete');assert(!/TODO|TBD|lorem ipsum/i.test(value),file+' contains a placeholder');}
  return docs.map(file=>({file,bytes:Buffer.byteLength(read(file)),sha256:digest(read(file))}));
});
check('AGENTS reading order and one-part contract',()=>{
  const instructions=read('AGENTS.md'); const expected=['AGENTS.md','RULES.md','MEMORY.md','TASKS.md','PRD.md','ARCHITECTURE.md','DESIGN.md','README.md','README-checklist.html'];
  expected.forEach((name,index)=>assert(instructions.includes(`${index+1}. ${name}`),'Missing ordered '+name));
  assert(instructions.includes('10. Latest relevant daily/part checkpoint'));
  assert(instructions.includes('Execute one part per run.'));
  assert(!instructions.includes('Current scope is\nDay 1'));
});
check('Canonical module progress preserved',()=>{
  assert.deepEqual(progress,JSON.parse(old('docs/module-status.json')));
  for(const id of ['F01','F02','F03','F04','F05']){assert.equal(progress.state[id].outcome,'pass');assert.equal(progress.state[id].done,true);assert(progress.state[id].checks.every(Boolean));}
  return {modules:catalog.modules.length,completedModules:catalog.modules.filter(item=>progress.state[item.id].done).map(item=>item.id)};
});
check('Checklist catalog and all embedded checkmarks preserved',()=>{
  assert.equal(script(html,'data'),script(oldHtml,'data'));
  assert.equal(script(html,'recorded-progress'),script(oldHtml,'recorded-progress'));
  assert.deepEqual(JSON.parse(script(html,'recorded-progress')),progress.state);
  assert(html.includes('id="part-wise-contract"'));
});
check('Checklist behavior/storage and script syntax preserved',()=>{
  const javascript=source=>[...source.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/g)].filter(match=>!match[1].includes('application/json')).map(match=>match[2]);
  assert.deepEqual(javascript(html),javascript(oldHtml));
  for(const source of javascript(html))acorn.parse(source,{ecmaVersion:'latest'});
});
check('README seven-day module order and exit gates unchanged',()=>{
  const current=read('README.md'), previous=old('README.md');
  const lines=(text,prefix)=>text.split(/\r?\n/).filter(line=>line.startsWith(prefix));
  assert.deepEqual(lines(current,'**Ordered modules:**'),lines(previous,'**Ordered modules:**'));
  assert.deepEqual(lines(current,'**Exit gate:**'),lines(previous,'**Exit gate:**'));
  assert.equal(lines(current,'**Ordered modules:**').length,7);
  assert(current.includes('Part-wise continuation amendment'));
  assert(!/Execute Day \d only \(/.test(current));
});
check('All existing criteria imported verbatim into PRD',()=>{
  const prd=read('PRD.md');
  for(const module of catalog.modules){
    assert(prd.includes(`### ${module.id} — ${module.title}`),'Missing '+module.id);
    module.checks.forEach((criterion,index)=>assert(prd.includes(`- [${progress.state[module.id].checks[index]?'x':' '}] ${module.id}.${index+1}: ${criterion}`),'Changed or lost '+module.id+'.'+(index+1)));
  }
  return {criteria:catalog.modules.reduce((sum,item)=>sum+item.checks.length,0)};
});
check('Every module mapped to consecutive ordered parts on its original day',()=>{
  const rows=[...read('TASKS.md').matchAll(/^\| (D([1-7])-[A-Z]+) \| ([A-Z]\d{2}) \|/gm)];
  assert(rows.length>=catalog.modules.length);
  assert.equal(new Set(rows.map(row=>row[1])).size,rows.length,'Duplicate part IDs');
  const order=[];
  for(const row of rows){const module=catalog.modules.find(item=>item.id===row[3]);assert(module,'Unknown module '+row[3]);assert.equal(module.day,Number(row[2]),'Moved module day');if(order.at(-1)!==row[3])order.push(row[3]);}
  assert.deepEqual(order,catalog.modules.map(module=>module.id),'Module reordered, omitted or duplicated out of sequence');
  for(let day=1;day<=7;day++)assert(read('TASKS.md').includes(`D${day}-GATE`),'Missing day assessment gate');
  return {implementationParts:rows.length,orderedModules:order.length,nextPart:'D2-A',implementationStarted:false};
});
check('Approved reference bytes unchanged',()=>{
  const expected={'reference-ui/atelier-boq-manager-orange-v61.html':'a0d67f1671dba98bf40be18a8e16d426c8ca097e16f99295dcdae132fbe11911','reference-ui/atelier-boq-super-admin-orange-v4.html':'f28187e08d4fb2c0272be7f792f2fc81275dbc616d591a90215aa2c2e1722e25'};
  for(const [file,hash] of Object.entries(expected))assert.equal(digest(fs.readFileSync(file)),hash);
  return expected;
});
check('Application, migrations, lockfiles and historical evidence untouched',()=>{
  assert.equal(git('diff','--name-only',baseline,'--','laravel','reference-ui','docs/module-status.json','docs/day-01.md','artifacts/test-reports/day-01','.github/workflows/ci.yml'),'');
  const snapshotPath='.tools/documentation-baseline-2026-11-28.json';
  if(fs.existsSync(snapshotPath)){
    const snapshot=JSON.parse(read(snapshotPath));let checked=0;
    for(const [file,hash] of Object.entries(snapshot))if(/^(laravel\/|reference-ui\/|artifacts\/test-reports\/day-01\/)|^docs\/(module-status\.json|day-01\.md)$/.test(file)){assert.equal(digest(fs.readFileSync(file)),hash,'Changed raw bytes: '+file);checked++;}
    return {rawFilesVerified:checked,databaseCommandsExecuted:false,servicesRestarted:false};
  }
  return {gitPreservationVerified:true,rawSnapshot:'not available on this checkout',databaseCommandsExecuted:false,servicesRestarted:false};
});
check('Actual versus planned architecture and MCP/tool blockers explicit',()=>{
  assert(read('ARCHITECTURE.md').includes('## Implemented checkpoint'));
  assert(read('ARCHITECTURE.md').includes('## Planned domain relationships'));
  for(const marker of ['ENV-CONTEXT7','ENV-SENTRY','ENV-STRIX'])assert(read('TASKS.md').includes(marker));
  assert(read('RULES.md').includes('not a claimed\n  Context7 run'));
  assert(read('MEMORY.md').includes('No Context7/Sentry/Strix successful execution is claimed.'));
  const availability='.tools/documentation-tool-availability-2026-11-28.json';
  return fs.existsSync(availability)?JSON.parse(read(availability)):{discovery:'Inspect session tool availability; not rerun by this standalone validator'};
});
check('Targeted UI differences recorded without invalidating historical passes',()=>{
  for(let index=1;index<=6;index++){const id='UI-'+String(index).padStart(2,'0');assert(read('TASKS.md').includes(id));assert(read('DESIGN.md').includes(id));}
  assert(read('DESIGN.md').includes('not new browser findings'));
  assert(read('DESIGN.md').includes('#b94308'));
  assert(read('DESIGN.md').includes('**18px**'));
});
check('All root-document local links resolve',()=>{
  const files=[...docs,'AGENTS.md','README.md'];let count=0;
  for(const file of files){const source=read(file).replace(/```[\s\S]*?```/g,'');for(const match of source.matchAll(/\[[^\]]*\]\(([^)]+)\)/g)){
    const target=match[1].split('#')[0];if(!target||/^[a-z]+:/i.test(target))continue;
    assert(fs.existsSync(path.resolve(path.dirname(path.join(root,file)),target)),'Broken link '+file+' → '+target);count++;
  }}
  return {localLinks:count};
});
check('No stale whole-day execution prompts in current README/checklist',()=>{
  for(const source of [read('README.md'),html]){
    assert(!source.includes('Stop at this day’s checkpoint; do not start the next day automatically.'));
    assert(!/Execute Day [1-7] only \(/.test(source));
  }
});

report.summary={checks:checks.length,passed:checks.filter(item=>item.outcome==='pass').length,failed:checks.filter(item=>item.outcome==='fail').length};
report.notExecuted=['Application/business test reruns','MySQL migrations/reset or data changes','Service/server restarts','Full Playwright/Strix assessments','Context7 documentation retrieval','Sentry runtime diagnostics'];
report.fileHashes=Object.fromEntries([...docs,'AGENTS.md','README.md','README-checklist.html','docs/module-status.json'].map(file=>[file,digest(fs.readFileSync(file))]));
fs.writeFileSync(reportPath,JSON.stringify(report,null,2)+'\n');
console.log(JSON.stringify({report:path.relative(root,reportPath).replaceAll('\\','/'),sourceCommit:report.sourceCommit,...report.summary,failures:checks.filter(item=>item.outcome==='fail')},null,2));
process.exitCode=report.summary.failed?1:0;
