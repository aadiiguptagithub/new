// Read-only official documentation transport. Send public technical queries only.
const { mkdirSync, writeFileSync } = require('node:fs');
const { resolve } = require('node:path');
const endpoint = 'https://mcp.context7.com/mcp';
let nextId = 1;
async function rpc(method, params) {
    const id = nextId++;
    const response = await fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
        body: JSON.stringify({ jsonrpc: '2.0', id, method, params }),
        signal: AbortSignal.timeout(30000),
    });
    const body = await response.text();
    let message;
    try { message = JSON.parse(body); } catch {
        message = body.split(/\r?\n/).filter(line => line.startsWith('data:')).map(line => {
            try { return JSON.parse(line.slice(5)); } catch { return null; }
        }).find(value => value?.id === id);
    }
    if (!response.ok || !message || message.error) throw new Error(`Context7 MCP request failed (HTTP ${response.status}).`);
    return message.result;
}
async function main() {
    const [operation, library, query, version] = process.argv.slice(2);
    if (!['resolve', 'query'].includes(operation) || !library || !query) throw new Error('Usage: node tools/context7-mcp.cjs resolve <library> <public-query> OR query <libraryId> <public-query> [version]');
    await rpc('initialize', { protocolVersion: '2025-03-26', capabilities: {}, clientInfo: { name: 'atelier-docs', version: '1.0.0' } });
    const tool = operation === 'resolve' ? 'resolve-library-id' : 'query-docs';
    const args = operation === 'resolve' ? { libraryName: library, query } : { libraryId: library, query, ...(version ? { version } : {}) };
    const result = await rpc('tools/call', { name: tool, arguments: args });
    if (result.isError) throw new Error('Context7 returned a tool error.');
    const directory = resolve(__dirname, '../.tools');
    mkdirSync(directory, { recursive: true });
    const output = resolve(directory, 'context7-last.json');
    writeFileSync(output, JSON.stringify({ endpoint, retrievedAtUtc: new Date().toISOString(), tool, arguments: args, result }, null, 2));
    console.log(JSON.stringify({ endpoint, tool, outcome: 'retrieved', output }));
    for (const item of result.content ?? []) if (item.type === 'text') console.log(item.text);
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
