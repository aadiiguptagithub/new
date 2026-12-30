import { startBridge } from './bridge.mjs';
import { readConfig } from './config.mjs';
import { download, makeSocket } from './whatsapp.mjs';

let bridge;
try {
    bridge = await startBridge(readConfig(process.env), { makeSocket, download });
} catch (error) {
    console.error(`The WhatsApp bridge could not start: ${error.message}`);
    process.exit(1);
}
for (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => { void bridge.stop().then(() => process.exit(0)); });
