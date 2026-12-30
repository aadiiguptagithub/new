const postcss = require('../laravel/node_modules/postcss');
const parser = require('../laravel/node_modules/postcss-selector-parser');
const {compare, selectorSpecificity} = require('../laravel/node_modules/@csstools/selector-specificity');

module.exports = function normalizeReferenceCss(root) {
    const rules = new Map();
    const conditions = new Map();
    const comments = [];
    for (const node of root.nodes) {
        if (node.type === 'comment') { comments.push(node.clone()); continue; }
        if (node.type === 'atrule') {
            const params = node.params.replace(/\s+/g, ' ').replace(/:\s*/g, ':').trim();
            const key = node.name+' '+params;
            if (!conditions.has(key)) conditions.set(key, postcss.atRule({name: node.name, params}));
            for (const child of node.nodes ?? []) conditions.get(key).append(child.clone());
            continue;
        }
        if (node.type !== 'rule') continue;
        for (const selector of node.selectors) {
            const declarations = rules.get(selector) ?? new Map();
            for (const declaration of node.nodes.filter(child => child.type === 'decl')) {
                const prior = declarations.get(declaration.prop);
                if (prior?.important && !declaration.important) continue;
                const longhands = {padding: ['padding-top', 'padding-right', 'padding-bottom', 'padding-left'], margin: ['margin-top', 'margin-right', 'margin-bottom', 'margin-left'], overflow: ['overflow-x', 'overflow-y']}[declaration.prop] ?? [];
                for (const property of longhands) {
                    if (!declarations.get(property)?.important || declaration.important) declarations.delete(property);
                }
                declarations.delete(declaration.prop);
                declarations.set(declaration.prop, declaration.clone());
            }
            rules.delete(selector);
            if (declarations.size) rules.set(selector, declarations);
        }
    }
    root.removeAll();
    for (const comment of comments) root.append(comment);
    const ordered = [...rules].map(([selector, declarations]) => ({selector, declarations, specificity: selectorSpecificity(parser().astSync(selector).nodes[0])}));
    ordered.sort((left, right) => compare(left.specificity, right.specificity));
    for (const entry of ordered) root.append(postcss.rule({selector: entry.selector}).append(...entry.declarations.values()));
    for (const condition of conditions.values()) {
        normalizeReferenceCss(condition);
        if (condition.nodes.length) root.append(condition);
    }
    root.walk(node => { node.raws = {}; });
    return root;
};
