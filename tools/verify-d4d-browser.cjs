const {spawn,execFileSync}=require('node:child_process');
const fs=require('node:fs');
const assert=require('node:assert/strict');
const root=require('node:path').resolve(__dirname,'..').replaceAll('\\','/');
process.env.PLAYWRIGHT_BROWSERS_PATH=root+'/.tools/browsers';
const {chromium}=require(root+'/laravel/node_modules/@playwright/test');
const env={...process.env,APP_ENV:'testing'};
const php=root+'/.tools/php/php.exe';
const fixture=mode=>execFileSync(php,['tests/Support/boq-calculation-browser-fixture.php',mode],{cwd:root+'/laravel',env,encoding:'utf8'});
let server,browser,created=false,report;
(async()=>{
 try {
  await new Promise((resolve,reject)=>{const probe=require('node:net').createServer();probe.once('error',reject);probe.listen(18082,'127.0.0.1',()=>probe.close(resolve));});
  assert.equal(fixture('setup'),'Isolated fixture ready');created=true;
  const local=JSON.parse(fs.readFileSync(root+'/.tools/d4d-browser-local.json','utf8'));
  server=spawn(php,['-S','127.0.0.1:18082','-t',root+'/laravel/public',root+'/tools/dev-router.php'],{cwd:root+'/laravel/public',env,stdio:'ignore'});
  let ready=false;
  for(let i=0;i<50;i++){try{const r=await fetch('http://127.0.0.1:18082/up');if(r.ok){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,200));}
  assert(ready,'Isolated server started');
  browser=await chromium.launch({headless:true,args:['--host-resolver-rules=MAP app.atelier.test 127.0.0.1','--no-proxy-server']});
  const context=await browser.newContext({viewport:{width:1440,height:1000}});
  const page=await context.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));
  const base='http://app.atelier.test:18082';
  await page.goto(base+'/login');
  await page.getByLabel('Email address',{exact:true}).fill(local.email);
  await page.getByLabel('Password',{exact:true}).fill(local.password);
  await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await page.waitForURL(base+'/',{timeout:15000});
  const path='/boq-templates/'+local.scope+'/lines/'+local.line+'/calculation';
  await page.goto(base+'/boq-templates/'+local.scope);
  await page.getByRole('link',{name:'Measurement & costing',exact:true}).click();
  await page.locator('[name="method"]').selectOption('area_lw');
  await page.locator('[name="rows[0][L]"]').fill('10');
  await page.locator('[name="rows[0][W]"]').fill('2');
  await page.getByRole('button',{name:'Add measurement row',exact:true}).click();
  await page.locator('[name="rows[1][L]"]').fill('5');
  await page.locator('[name="rows[1][W]"]').fill('2');
  for(const [field,value] of Object.entries({waste_percent:'10',markup_percent:'25',discount_percent:'10',tax_percent:'18'}))await page.locator('[name="'+field+'"]').fill(value);
  await page.getByRole('button',{name:'Calculate & save version',exact:true}).click();
  await page.getByRole('heading',{name:'Calculation v1',exact:true}).waitFor();
  const api=base+'/api/v1'+path;
  let data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();
  assert.equal(data.current.result.measured_quantity,'30.0000');assert.equal(data.current.result.total_minor,477900);assert.equal(data.history.total,1);
  await page.locator('[name="method"]').selectOption('formula');
  await page.locator('[name="formula"]').fill('(L*W)/(N-N)');
  await page.getByRole('button',{name:'Calculate & save version',exact:true}).click();
  await page.waitForLoadState('networkidle');
  await page.getByText(/Division by zero/).first().waitFor({timeout:5000});
  data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();assert.equal(data.history.total,1);
  await page.locator('[name="method"]').selectOption('area_lw');
  await page.locator('[name="formula"]').fill('');
  await page.locator('[name="billable_waste"]').selectOption('1');
  await page.getByRole('button',{name:'Calculate & save version',exact:true}).click();
  await page.getByRole('heading',{name:'Calculation v2',exact:true}).waitFor();
  data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();assert.equal(data.current.result.total_minor,525690);assert.equal(data.history.total,2);
  const layouts=[];
  for(const width of [1440,768,390]){
   await page.setViewportSize({width,height:1000});
   await page.getByText(/^Version 1 ·/).click();
   const dimensions=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth}));
   assert(dimensions.scroll<=width,'No page overflow at '+width+': '+dimensions.scroll);
   await page.getByText(/^Version 1 ·/).click();layouts.push(width);
  }
  await page.getByRole('button',{name:'Remove row',exact:true}).last().click();
  assert.equal(await page.locator('[data-measurement-rows] tr').count(),1);
  assert(await page.getByRole('button',{name:'Remove row',exact:true}).isDisabled());
  const csrf=await context.request.post(base+path,{form:{method:'manual'}});assert.equal(csrf.status(),419);
  assert.deepEqual(errors,[]);
  report={passed:true,backend:'real HTTP Laravel / existing MySQL test schema',checks:['isolated owner login','multi-row area calculation','server paise total 477900','formula zero division rejected without new snapshot','second immutable version total 525690','history retained','row removal and last-row guard','missing CSRF rejected 419','zero JS errors','no overflow with expanded history'],viewports:layouts,fixture:'unique generated tenant/user cleaned up; no shared seed/reset'};
 } finally {if(browser)await browser.close();if(server)server.kill();if(created)assert.equal(fixture('cleanup'),'Fixture cleanup passed');}
 if(report){fs.writeFileSync(root+'/artifacts/test-reports/day-04/part-d/browser-e2e.json',JSON.stringify(report,null,2)+'\n');console.log('D4-D real HTTP/MySQL browser E2E and isolated fixture cleanup passed');}
})().catch(e=>{console.error(e);process.exitCode=1;});
