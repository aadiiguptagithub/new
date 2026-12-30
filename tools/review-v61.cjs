const fs = require('node:fs');
const cp = require('node:child_process');
const crypto = require('node:crypto');
const acorn = require('../laravel/node_modules/acorn');
const postcss = require('../laravel/node_modules/postcss');
const hash = value => crypto.createHash('sha256').update(value).digest('hex');
const current = fs.readFileSync('reference-ui/atelier-boq-manager-orange-v61.html', 'utf8');
const previous = cp.execFileSync('C:/Program Files/Git/cmd/git.exe', ['-c','safe.directory=C:/xampp/htdocs/atelier-boq','show','6bf4961:reference-ui/atelier-boq-manager-orange-v40.html'], {encoding:'utf8', maxBuffer:4000000});
function inspect(source) {
  const functions = {}, comments = [], styles = {}, scripts = [];
  for (const match of source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)) {
    const code = match[1];
    const ast = acorn.parse(code, {ecmaVersion:'latest', onComment:(_block,text) => comments.push(text.trim())});
    let nodes = 0;
    function walk(node) {
      if (!node || typeof node !== 'object') return;
      if (node.type) nodes++;
      if (node.type === 'FunctionDeclaration' && node.id) functions[node.id.name] = hash(code.slice(node.start,node.end));
      if (node.type === 'AssignmentExpression' && node.left.type === 'Identifier' && /Function/.test(node.right.type)) functions[node.left.name] = hash(code.slice(node.start,node.end));
      for (const value of Object.values(node)) if (Array.isArray(value)) value.forEach(walk); else if (value && typeof value === 'object') walk(value);
    }
    walk(ast); scripts.push({bytes:Buffer.byteLength(code),nodes,sha256:hash(code)});
  }
  for (const match of source.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)) {
    postcss.parse(match[1]).walkRules(rule => {
      const scope = []; let parent = rule.parent;
      while (parent?.type === 'atrule') { scope.unshift('@'+parent.name+' '+parent.params); parent=parent.parent; }
      const key = scope.join(' / ')+' / '+rule.selector;
      styles[key] = {...styles[key]};
      rule.walkDecls(declaration => { styles[key][declaration.prop] = declaration.value; });
    });
  }
  return {bytes:Buffer.byteLength(source),sha256:hash(source),scripts,functions,styles,comments};
}
const old = inspect(previous), final = inspect(current);
const difference = (a,b) => ({added:Object.keys(b).filter(k=>!(k in a)),removed:Object.keys(a).filter(k=>!(k in b)),changed:Object.keys(b).filter(k=>k in a && JSON.stringify(a[k])!==JSON.stringify(b[k]))});
const report = {previous:{bytes:old.bytes,sha256:old.sha256},current:{bytes:final.bytes,sha256:final.sha256,scripts:final.scripts},functions:difference(old.functions,final.functions),styles:difference(old.styles,final.styles),versionNotes:final.comments.filter(c=>/V4[1-9]|V5\d|V6[01]|spacing|filter/i.test(c)),resolvedStyles:final.styles};
fs.writeFileSync('docs/v61-reference-diff.json', JSON.stringify(report,null,2)+'\n');
console.log(JSON.stringify({current:report.current,functions:report.functions,styles:{added:report.styles.added.length,changed:report.styles.changed.length,removed:report.styles.removed.length},versionNotes:report.versionNotes},null,2));
