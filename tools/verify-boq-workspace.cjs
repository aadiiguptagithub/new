const fs = require('node:fs');
const path = require('node:path');
const {spawn, execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..').replaceAll('\\', '/');
process.env.PLAYWRIGHT_BROWSERS_PATH ??= root+'/.tools/browsers';
const {chromium} = require(root+'/laravel/node_modules/@playwright/test');
const filename = 'd4d-browser-client-reference-'+require('node:crypto').randomBytes(8).toString('hex')+'.json';
const env = {...process.env, APP_ENV: 'testing', BOQ_CALCULATION_FIXTURE: filename};
const fixture = mode => execFileSync(root+'/.tools/php/php.exe', ['tests/Support/client-reference-fixture.php', mode], {cwd: root+'/laravel', env, encoding: 'utf8'});
let browser, server, owned = false;
const report = {passed: false, checks: [], errors: []};
(async () => {
    try {
        await new Promise((resolve,reject)=>{const probe=require('node:net').createServer();probe.once('error',reject);probe.listen(18085,'127.0.0.1',()=>probe.close(resolve));});
        owned = true; assert.equal(fixture('setup'), 'Client fixture ready');
        const local = JSON.parse(fs.readFileSync(root+'/.tools/'+filename, 'utf8'));
        server = spawn(root+'/.tools/php/php.exe', ['-S','127.0.0.1:18085','-t',root+'/laravel/public',root+'/tools/dev-router.php'], {cwd:root+'/laravel/public',env,stdio:'ignore'});
        for(let i=0;i<50;i++){try{if((await fetch('http://127.0.0.1:18085/up')).ok)break;}catch{}await new Promise(resolve=>setTimeout(resolve,100));}
        browser=await chromium.launch({headless:true,args:['--host-resolver-rules=MAP *.atelier.test 127.0.0.1','--no-proxy-server']});
        const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage();
        page.on('pageerror',error=>report.errors.push(error.message));const base='http://app.atelier.test:18085';
        await page.goto(base+'/login');await page.getByLabel('Email address',{exact:true}).fill(local.email);await page.getByLabel('Password',{exact:true}).fill(local.password);await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.waitForURL(base+'/');
        await page.goto(base+'/leads/'+local.lead);await page.getByRole('button',{name:'Create lead BOQ',exact:true}).click();await page.waitForURL(/\/boqs\/[A-Z0-9]{26}$/);
        const scope=page.url().split('/').at(-1);const url=base+'/boqs/'+scope;const api=base+'/api/v1/boqs/'+scope;
        const csrf=await page.locator('input[name="_token"]').first().inputValue();
        const applied=await context.request.post(base+'/api/v1/boq-templates/'+local.scope+'/apply',{headers:{Accept:'application/json','X-CSRF-TOKEN':csrf},data:{request_key:require('node:crypto').randomUUID(),revision:3,target:scope,target_revision:1}});assert.equal(applied.status(),200);
        await page.goto(url);await page.getByRole('link',{name:'Measure / edit',exact:true}).click();
        await page.locator('[name="rows[0][Q]"]').fill('10');
        for(const [name,value]of Object.entries({waste_percent:'10',markup_percent:'25',discount_percent:'10',tax_percent:'18'}))await page.locator('[name="'+name+'"]').fill(value);
        await page.getByRole('button',{name:'Calculate & save version',exact:true}).click();await page.getByRole('heading',{name:'Calculation v1',exact:true}).waitFor();
        await page.goto(url);let data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();assert.equal(data.boq.totals.grand_total_minor,159300);
        report.checks.push('Lead → draft BOQ → apply reusable room → real measurement → exact 159300 paise');
        await page.getByRole('button',{name:'Budget & additional work',exact:true}).click();const settings=page.locator('#boq-settings');
        await settings.locator('[name="budget"]').fill('2000');await settings.locator('[name="additional_charge"]').fill('10');await settings.locator('[name="charge_tax_percent"]').fill('18');await settings.getByRole('button',{name:'Save settings',exact:true}).click();await page.waitForURL(url);
        await page.getByRole('button',{name:'Save BOQ version',exact:true}).click();await page.waitForURL(url);
        data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();assert.equal(data.boq.totals.grand_total_minor,160480);assert.equal(data.versions.length,1);
        const move=page.getByRole('button',{name:'Move / include',exact:true});await move.click();const dialog=page.locator('dialog[open]');await dialog.locator('select[name="included"]').selectOption('0');await dialog.getByRole('button',{name:'Save item placement',exact:true}).click();await page.waitForURL(url);
        data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();assert.equal(data.boq.totals.grand_total_minor,1180);assert.equal(data.boq.ready,false);assert.equal(data.versions.length,1);
        await page.getByRole('button',{name:'Move / include',exact:true}).click();await page.locator('dialog[open] select[name="included"]').selectOption('1');await page.locator('dialog[open]').getByRole('button',{name:'Save item placement',exact:true}).click();await page.waitForURL(url);
        await page.getByRole('button',{name:'Save BOQ version',exact:true}).click();await page.waitForURL(url);data=await(await context.request.get(api,{headers:{Accept:'application/json'}})).json();assert.equal(data.versions.length,2);
        report.checks.push('Budget/additional work tax → immutable version → exclude/reinclude retains history and exact totals');
        const csv=await context.request.get(url+'/export');assert.equal(csv.status(),200);assert((await csv.text()).includes('160480'));
        for(const width of [1440,768,390]){await page.setViewportSize({width,height:844});assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));}
        await page.emulateMedia({media:'print'});assert(!(await page.locator('.sidebar').isVisible()));assert(!(await page.getByRole('button',{name:'Save BOQ version',exact:true}).isVisible()));
        assert.deepEqual(report.errors,[]);report.checks.push('CSV totals, 1440/768/390px no document overflow; print hides navigation/actions');report.passed=true;
    } finally {
        if(browser)await browser.close();if(server)server.kill();
        try {
            report.cleanup = false;
            if(owned&&fs.existsSync(root+'/.tools/'+filename))assert.equal(fixture('cleanup'),'Client fixture cleanup passed');
            report.cleanup = true;
        } finally { fs.writeFileSync(root+'/artifacts/test-reports/day-04/part-e/browser.json',JSON.stringify(report,null,2)+'\n'); }
    }
    console.log('D4-E real HTTP/MySQL BOQ browser flow and fixture cleanup passed.');
})().catch(error=>{console.error(error);process.exitCode=1;});
