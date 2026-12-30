<?php

// WhatsApp module: official WhatsApp Business Platform (Cloud API), and numbers linked with a QR code through the bridge.
return [
    // Shows the WhatsApp menu, pages and API. Off until this server is ready for it.
    'enabled' => (bool) env('WHATSAPP_ENABLED', false),

    // Only a developer's own computer may point this at the pretend Meta of tools/start-whatsapp-demo.ps1.
    'graph_url' => env('APP_ENV') === 'local' ? (string) env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com') : 'https://graph.facebook.com',
    'graph_version' => (string) env('WHATSAPP_GRAPH_VERSION', 'v27.0'),

    // The program in whatsapp-bridge/ that holds numbers linked with a QR code. Without both values no QR code is offered.
    // Plain http is accepted on this computer only. The secret has 32 or more characters and is the same on both sides.
    'bridge_url' => (string) env('WHATSAPP_BRIDGE_URL', ''),
    'bridge_secret' => (string) env('WHATSAPP_BRIDGE_SECRET', ''),

    // Numbers of each kind a company can have when its plan sets no limit of its own.
    'max_numbers' => 20,

    // Largest file staff can send, and the largest file kept from a customer.
    'upload_kilobytes' => 5120,
    'download_bytes' => 16 * 1024 * 1024,

    'campaign_contacts' => 10000,
];
