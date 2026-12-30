import { createServer } from 'node:http';
import { Refusal } from './numbers.mjs';
import { isSigned } from './sign.mjs';

const MAX_BODY = 9 * 1024 * 1024;
const MAX_FILE = 16 * 1024 * 1024;
const SESSION = '[0-9A-Z]{26}';
const ROUTES = [
    ['GET', /^\/sessions$/, 'list'], ['GET', new RegExp(`^/sessions/(${SESSION})$`), 'show'], ['PUT', new RegExp(`^/sessions/(${SESSION})$`), 'start'],
    ['DELETE', new RegExp(`^/sessions/(${SESSION})$`), 'remove'], ['POST', new RegExp(`^/sessions/(${SESSION})/messages$`), 'send'],
    ['GET', new RegExp(`^/sessions/(${SESSION})/files/([\\w.-]{1,120})$`), 'file'],
];

async function read(request) {
    const parts = [];
    let size = 0;
    for await (const part of request) {
        size += part.length;
        if (size > MAX_BODY) throw new Refusal(413, 'too_large', 'This call is too large.');
        parts.push(part);
    }
    return Buffer.concat(parts);
}

function checked(body) {
    let input;
    try { input = JSON.parse(body); } catch { throw new Refusal(400, 'invalid', 'This call is not valid JSON.'); }
    const is = (value, pattern) => typeof value === 'string' && pattern.test(value);
    const file = input?.file;
    const valid = is(input?.ref, /^[\w-]{8,64}$/) && (is(input.to, /^[1-9]\d{7,14}$/) || (input.to === undefined && is(input.recipient, /^\d{5,30}@lid$/)))
        && ['text', 'image', 'document'].includes(input.type) && (input.text === undefined || (typeof input.text === 'string' && input.text.length <= 4096))
        && (input.type === 'text' ? Boolean(input.text) && !file : is(file?.mime, /^[\w.+-]+\/[\w.+-]+$/) && is(file?.name, /^[^\\/\0]{1,200}$/) && is(file?.data, /^[A-Za-z0-9+/]+={0,2}$/));
    if (!valid) throw new Refusal(422, 'invalid', 'This message is not complete.');
    return { ...input, file: file ? { ...file, data: Buffer.from(file.data, 'base64') } : undefined };
}

/** The door for the CRM. Every call is signed; there is no other way in. */
export function makeServer({ numbers, secret, log }) {
    const server = createServer(async (request, response) => {
        const answer = (status, body) => {
            response.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
            response.end(JSON.stringify(body));
        };
        try {
            const body = await read(request);
            const { method, url } = request;
            if (!isSigned(secret, { time: request.headers['x-bridge-time'], given: request.headers['x-bridge-signature'], method, path: url, body })) throw new Refusal(401, 'unsigned', 'This call is not signed.');
            const route = ROUTES.map(([verb, path, name]) => ({ verb, name, match: path.exec(url) })).find(({ verb, match }) => verb === method && match);
            if (!route) throw new Refusal(404, 'no_route', 'There is nothing at this address.');
            const [, id, file] = route.match;
            if (route.name === 'list') answer(200, { sessions: numbers.list() });
            else if (route.name === 'show') answer(200, await numbers.show(id));
            else if (route.name === 'start') answer(202, numbers.start(id));
            else if (route.name === 'remove') { await numbers.remove(id); answer(200, { removed: true }); }
            else if (route.name === 'send') answer(201, await numbers.send(id, checked(body)));
            else {
                const found = await numbers.file(id, file, MAX_FILE);
                response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'X-File-Type': found.mime, 'Content-Length': found.data.length, 'Cache-Control': 'no-store' });
                response.end(found.data);
            }
        } catch (error) {
            if (response.headersSent) { response.destroy(); return; }
            if (!(error instanceof Refusal)) log.error({ reason: error.name }, 'a call failed');
            answer(error instanceof Refusal ? error.status : 500, { code: error.code ?? 'failed', message: error instanceof Refusal ? error.message : 'The bridge could not do this.' });
        }
    });
    server.requestTimeout = 60000;
    server.headersTimeout = 10000;
    return server;
}
