import pino from 'pino';
import { Numbers } from './numbers.mjs';
import { Outbox } from './outbox.mjs';
import { makeServer } from './server.mjs';
import { Store } from './store.mjs';

/** Puts the parts together. Tests pass a pretend WhatsApp instead of the real one. */
export async function startBridge(config, { makeSocket, download, ...tuning }) {
    const log = pino({ level: config.logLevel });
    const store = new Store(config.folder, config.secret);
    const outbox = new Outbox(store, config, log);
    const numbers = new Numbers({ store, outbox, log, makeSocket, download, maximumSessions: config.maximumSessions, ...tuning });
    const server = makeServer({ numbers, secret: config.secret, log });
    await new Promise((ready, failed) => { server.once('error', failed).listen(config.port, config.host, ready); });
    store.tidy();
    const tidying = setInterval(() => store.tidy(), 3600000);
    outbox.start();
    numbers.resume();
    log.info({ host: config.host, port: server.address().port }, 'WhatsApp bridge is ready');
    let stopped = false;
    return {
        port: server.address().port, numbers, store,
        stop: async () => {
            if (stopped) return;
            stopped = true;
            clearInterval(tidying);
            outbox.stop();
            numbers.close();
            server.closeAllConnections();
            await new Promise((done) => { server.close(done); });
            // Baileys may still be saving a last key.
            await new Promise((done) => { setTimeout(done, 300); });
            store.close();
        },
    };
}
