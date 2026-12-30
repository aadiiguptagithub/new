import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
for (const file of readdirSync('resources/css').filter(name => name.endsWith('.css'))) {
    const path = `resources/css/${file}`;
    writeFileSync(path, readFileSync(path, 'utf8').replaceAll('; ', ';\n    ').replaceAll('{ ', '{\n    ').replaceAll(' }', '\n}'));
}
