// Presentation only: selected approved V61 components, scoped to the client panel.
const fs = require('node:fs');
const postcss = require('../laravel/node_modules/postcss');
const selectorParser = require('../laravel/node_modules/postcss-selector-parser');
const source = fs.readFileSync('reference-ui/atelier-boq-manager-orange-v61.html', 'utf8');
const mapping = {
    'page-head': 'page-heading', 'head-buttons': 'page-heading-actions',
    'panel': 'card', 'panel-heading': 'card-heading', 'panel-sub': 'card-subtitle',
    'panel-actions': 'card-actions', 'panel-body': 'card-body',
    'btn': 'button', 'btn-primary': 'button-primary', 'btn-sm': 'button-small', 'btn-soft': 'button-soft',
    'nav-btn': 'nav-link', 'nav-label': 'nav-heading',
    'drawer-head': 'drawer-heading', 'drawer-foot': 'drawer-footer',
    'modal-head': 'drawer-heading', 'modal-body': 'drawer-body', 'modal-foot': 'drawer-footer',
    'table-foot': 'table-footer', 'client-table': 'client-table',
};
const components = new Set([...Object.keys(mapping), 'feature-stat-grid', 'feature-stat', 'v28-lead-kpis', 'v28-kpi-icon',
    'v35-leads', 'v35-interested', 'v35-contact', 'v35-follow', 'v35-priority', 'v35-ref', 'v35-missing', 'v35-icons',
    'v35-pager', 'v35-lead-panel', 'v52-lead-identity', 'v52-lead-divider', 'v35-follow-due',
    'client-person', 'client-avatar', 'v47-contact-actions', 'v47-call', 'v47-whatsapp',
    'field', 'form-grid', 'form-section', 'field-help', 'input', 'pill', 'status', 'table-scroll',
    'table-wrap', 'filterbar', 'filter-left', 'filter-right', 'filter-select', 'search-wrap', 'panel-sub',
    'empty', 'empty-icon', 'tiny-note', 'section-space', 'grid-two', 'tabs', 'tab', 'icon-btn']);
const root = postcss.root();
components.delete('nav-btn');
components.delete('nav-label');
const variables = new Map();
let copied = 0;
async function main() {
    const path = require('node:path');
    const {pathToFileURL} = require('node:url');
    process.env.PLAYWRIGHT_BROWSERS_PATH ??= path.resolve('.tools/browsers');
    const {chromium} = require('../laravel/node_modules/@playwright/test');
    const browser = await chromium.launch({headless: true});
    let styles;
    try {
        const page = await browser.newPage();
        await page.route('https://**/*', route => route.abort());
        await page.goto(pathToFileURL(path.resolve('reference-ui/atelier-boq-manager-orange-v61.html')).href, {waitUntil: 'domcontentloaded'});
        const views = await page.locator('.side [data-view]').evaluateAll(nodes => [...new Set(nodes.map(node => node.dataset.view))]);
        for (const view of views) {
            const control = page.locator('.side [data-view="'+view+'"]').first();
            await control.evaluate(node => node.click());
        }
        styles = await page.locator('style').evaluateAll(nodes => nodes.map(node => node.textContent));
    } finally {
        await browser.close();
    }
for (const style of styles) {
    const css = postcss.parse(style);
    css.walkRules(rule => {
        if (rule.selector === ':root' && rule.parent.type === 'root') {
            rule.walkDecls(decl => variables.set(decl.prop, decl.value));
        }
        if (/invoice|installment|payment|kanban|budget-estimate|delivery-term|scope-exclusion/i.test(rule.selector)) return;
        const selectors = [];
        selectorParser(selectorsRoot => {
            selectorsRoot.each(selector => {
                let selected = false;
                let unsupported = false;
                selector.walkClasses(node => {
                    if (components.has(node.value)) selected = true;
                    if (/^(side|main|topbar|content|workspace|overlay|modal|drawer|v\d+-|quote|boq)/.test(node.value) && !components.has(node.value)) unsupported = true;
                });
                selector.walkIds(node => { if (node.value === 'appContent') node.value = 'main'; });
                if (!selected || unsupported) return;
                selector.walkClasses(node => {
                    if (node.value === 'active' && selector.toString().includes('.nav-btn')) {
                        node.replaceWith(selectorParser.attribute({attribute: 'aria-current', operator: '=', value: 'page', quoteMark: '"'}));
                    } else if (mapping[node.value]) node.value = mapping[node.value];
                });
                const text = selector.toString().trim();
                if (/^(html|body|:root)(\s|$|[.:#])/.test(text)) return;
                selectors.push("body[data-panel='workspace'] " + text);
            });
        }).processSync(rule.selector);
        if (!selectors.length) return;
        const clone = postcss.rule({selector: selectors.join(',\n')});
        rule.nodes.filter(node => node.type === 'decl').filter(node =>
            !rule.selector.includes('.btn-primary') || !/^(background(?:-.*)?|border-color|color)$/.test(node.prop)
        ).forEach(node => clone.append(node.clone()));
        let output = clone;
        for (let parent = rule.parent; parent.type === 'atrule'; parent = parent.parent) {
            if (parent.name !== 'media' && parent.name !== 'supports') return;
            output = postcss.atRule({name: parent.name, params: parent.params}).append(output);
        }
        root.append(output);
        copied++;
    });
}
const tokens = postcss.rule({selector: "body[data-panel='workspace']"});
const used = new Set([...root.toString().matchAll(/var\((--[\w-]+)/g)].map(match => match[1]));
for (const name of used) if (variables.has(name)) tokens.append({prop: name, value: variables.get(name)});
root.prepend(tokens);
root.prepend(postcss.comment({text: 'Extracted V61 presentation components. Regenerate with tools/extract-workspace-reference.cjs; runtime adaptations are in workspace.css.'}));
require('./normalize-reference-css.cjs')(root);
fs.writeFileSync('laravel/resources/css/workspace-reference.css', root.toString()+'\n');
console.log(JSON.stringify({selectedReferenceRules: copied,bytes: Buffer.byteLength(root.toString())}));
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
