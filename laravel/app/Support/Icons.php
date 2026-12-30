<?php

namespace App\Support;

final class Icons
{
    /** @var array<string, string> */
    public const PATHS = [
        'shield' => '<path d="M12 3 4 6v6c0 5 8 9 8 9s8-4 8-9V6zM8 12l3 3 5-6"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'calculator' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8.500 7h7v3h-7zM8.500 14h.01M12 14h.01M15.500 14h.01M8.500 17.500h.01M12 17.500h.01M15.500 17.500h.01"/>',
        'school' => '<path d="m2 9 10-5 10 5-10 5zM6 11.500V17c0 1.400 2.700 3 6 3s6-1.600 6-3v-5.500M22 9v6"/>',
        'bolt' => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        'filter' => '<path d="M4 6h16M7 12h10M10 18h4"/>',
        'folder' => '<path d="M3 7V5h7l2 2h9v13H3z"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/>',
        'close' => '<path d="m6 6 12 12M6 18 18 6"/>',
        'forward' => '<path d="m9 6 6 6-6 6"/>',
        'up' => '<path d="m6 15 6-6 6 6"/>',
        'down' => '<path d="m6 9 6 6 6-6"/>',
        'star' => '<path d="m12 3.5 2.6 5.3 5.9.9-4.25 4.1 1 5.8L12 16.9l-5.25 2.7 1-5.8L3.5 9.7l5.9-.9z"/>',
        'back' => '<path d="m15 6-6 6 6 6"/>',
        'edit' => '<path d="m4 20 4-.8L20 7.2 16.8 4 4.8 16zM14.5 6.3l3.2 3.2"/>',
        'eye' => '<path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.5"/>',
        'ban' => '<circle cx="12" cy="12" r="9"/><path d="m6 6 12 12"/>',
        'add' => '<path d="M12 5v14M5 12h14"/>',
        'search' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
        'copy' => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/>',
        'trash' => '<path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13m-9 0V4h6v3"/>',
        'archive' => '<path d="M3 6h18M5 6v13a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V6M10 11h4M4 3h16v3H4z"/>',
        'more' => '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>',
        'arrow-out' => '<path d="M7 17 17 7M9 7h8v8"/>',
        'user-off' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.500 20v-1a6.500 6.500 0 0 1 11-4.700M16 14l5 5m0-5-5 5"/>',
        'phone-off' => '<path d="M10.700 13.300A19.500 19.500 0 0 1 5.200 13a19.800 19.800 0 0 1-2.900-8.700A2 2 0 0 1 4.300 2h3a2 2 0 0 1 2 1.700c.1 1 .3 1.900.7 2.800a2 2 0 0 1-.5 2.100L8.200 9.900M14 15.700l.9-.9a2 2 0 0 1 2.100-.5c.9.4 1.800.6 2.800.7a2 2 0 0 1 1.700 2v3a2 2 0 0 1-2.200 2 19.800 19.800 0 0 1-8.300-2.900M21 3 3 21"/>',
        'chevron' => '<path d="m8 10 4 4 4-4"/>',
        'chart' => '<path d="M4 20V4M4 20h16M8 16v-5M13 16V7M18 16v-9"/>',
        'message' => '<path d="M4 4h16v12H9l-5 4zM8 8h8M8 12h5"/>',
        'link' => '<path d="m9 15 6-6M7 13l-2 2a3 3 0 0 0 4 4l3-3M12 8l3-3a3 3 0 0 1 4 4l-2 2"/>',
        'attach' => '<path d="m20 11-8.5 8.5a5 5 0 0 1-7-7L13 4a3.3 3.3 0 0 1 4.7 4.7L9.4 17a1.7 1.7 0 0 1-2.4-2.4L14.5 7"/>',
        'sound' => '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5zM15.5 9a4.2 4.2 0 0 1 0 6M18 6.5a8 8 0 0 1 0 11"/>',
        'mute' => '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5zM16 9.5l5 5M21 9.5l-5 5"/>',
        'bell' => '<path d="M6 9a6 6 0 0 1 12 0v6l2 3H4l2-3zM10 21h4"/>',
        'home' => '<path d="m3 10 9-7 9 7v10H3zM9 20v-6h6v6"/>',
        'pin' => '<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
        'material-check' => '<path fill="currentColor" stroke="none" d="M9 16.17 4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/>',
        'whatsapp' => '<path fill="currentColor" stroke="none" d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm0 18.15c-1.48 0-2.93-.4-4.2-1.15l-.3-.18-3.12.82.83-3.04-.2-.31a8.21 8.21 0 0 1-1.26-4.38c0-4.54 3.7-8.23 8.25-8.23 2.2 0 4.27.86 5.82 2.41a8.18 8.18 0 0 1 2.42 5.83c0 4.54-3.7 8.23-8.24 8.23Zm4.52-6.16c-.25-.12-1.47-.72-1.69-.81-.23-.08-.39-.12-.56.12-.17.25-.64.81-.78.97-.14.17-.29.19-.54.06-.25-.12-1.05-.39-1.99-1.23-.74-.66-1.23-1.47-1.38-1.72-.14-.25-.02-.38.11-.51.11-.11.25-.29.37-.43.12-.14.17-.25.25-.41.08-.17.04-.31-.02-.43-.06-.12-.56-1.35-.76-1.84-.2-.48-.41-.42-.56-.43h-.48c-.17 0-.43.06-.66.31-.23.25-.87.85-.87 2.07 0 1.22.89 2.4 1.01 2.56.12.17 1.75 2.67 4.24 3.74.59.26 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.47-.6 1.67-1.18.21-.58.21-1.07.15-1.18-.06-.1-.23-.17-.48-.29Z"/>',
        'warning' => '<path d="M12 3 2 21h20L12 3Zm0 6v5m0 3h.01"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2A19.8 19.8 0 0 1 11.2 19a19.5 19.5 0 0 1-6-6 19.8 19.8 0 0 1-2.9-8.7A2 2 0 0 1 4.3 2h3a2 2 0 0 1 2 1.7c.1 1 .3 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.2 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.4 1.8.6 2.8.7a2 2 0 0 1 1.6 2.1Z"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M8 15h2m4 0h2"/>',
        'subscription' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-13 5 2 2 5-4"/>',
        'group' => '<circle cx="9" cy="8" r="3"/><path d="M2 20v-2a7 7 0 0 1 14 0v2M16 5a3 3 0 0 1 0 6m2 3a5 5 0 0 1 4 5v1"/>',
        'building' => '<rect x="5" y="3" width="14" height="18" rx="1"/><path d="M9 7h1m4 0h1m-6 4h1m4 0h1m-6 4h1m4 0h1m-5 6v-3h4v3"/>',
        'layers' => '<path d="m12 3 10 5-10 5L2 8zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
        'file' => '<path d="M5 3h9l5 5v13H5zM14 3v5h5M8 12h8m-8 4h8"/>',
        'book' => '<path d="M12 6c-3-2-6-2-9-1v14c3-1 6-1 9 1 3-2 6-2 9-1V5c-3-1-6-1-9 1zm0 0v14"/>',
        'form' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="m7 8 1 1 2-2m3 1h4m-10 5 1 1 2-2m3 1h4m-10 5h10"/>',
        'clipboard' => '<rect x="8" y="3" width="8" height="4" rx="1"/><path d="M8 5H5v16h14V5h-3M8 11h8m-8 4h6"/>',
        'palette' => '<path d="M12 3a9 9 0 1 0 0 18h1a2 2 0 0 0 1.5-3.3A1.5 1.5 0 0 1 16 15h2a3 3 0 0 0 3-3 9 9 0 0 0-9-9Z M7 11h.1M10 7h.1m4 0h.1m3 4h.1"/>',
        'list' => '<path d="M4 6h.1M4 12h.1M4 18h.1M8 6h12M8 12h12M8 18h12"/>',
        'template' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 9v11m4-7h4m-4 3h4"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
        'headset' => '<path d="M4 13v-2a8 8 0 0 1 16 0v2m0 4v1a3 3 0 0 1-3 3h-4"/><rect x="3" y="12" width="4" height="6" rx="1"/><rect x="17" y="12" width="4" height="6" rx="1"/>',
        'package' => '<path d="m12 3 9 5v9l-9 5-9-5V8zm-9 5 9 5 9-5m-9 5v9M7 5.8l9 5V15"/>',
        'receipt' => '<path d="M5 3l2 1 3-1 2 1 2-1 3 1 2-1v18l-2-1-3 1-2-1-2 1-3-1-2 1zm3 5h8m-8 4h8m-8 4h5"/>',
        'card' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
        'megaphone' => '<path d="M5 9h4l9-4v14l-9-4H5a3 3 0 0 1 0-6zm3 6 2 6h3l-2-5m10-6v4"/>',
        'history' => '<path d="M3 11a9 9 0 1 1 2 7M3 5v6h6m3-4v5l3 2"/>',
        'cloud' => '<path d="M7 19a5 5 0 0 1-1-10 6 6 0 0 1 11 1 4.5 4.5 0 0 1 1 9zm5-2v-5m-2 2 2-2 2 2"/>',
        'settings' => '<path d="m10 3-.6 3-2.4 1-2.6-1.5-2 3.5 2.3 2v2l-2.3 2 2 3.5L7 17l2.4 1 .6 3h4l.6-3 2.4-1 2.6 1.5 2-3.5-2.3-2v-2l2.3-2-2-3.5L17 7l-2.4-1-.6-3z"/><circle cx="12" cy="12" r="3"/>',
        'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.2a2.5 2.5 0 1 1 3.6 2.3c-.8.4-1.1.9-1.1 1.7m0 2.8h.01"/>',
        'sparkle' => '<path d="m12 3 1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8zM19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9zM5 16l.7 1.6L7.3 18.3l-1.6.7L5 20.6l-.7-1.6-1.6-.7 1.6-.7z"/>',
        'send' => '<path d="m22 2-7 20-4-9-9-4ZM22 2 11 13"/>',
        'external' => '<path d="M14 4h6v6M10 14 20 4M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>',
        'bookmark' => '<path d="M6 4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v17l-6-3.8L6 21V4Z"/>',
        'columns' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16M15 4v16"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-2.64-6.36L21 8M21 3v5h-5"/>',
        'grip' => '<circle cx="9" cy="6" r="1" fill="currentColor" stroke="none"/><circle cx="15" cy="6" r="1" fill="currentColor" stroke="none"/><circle cx="9" cy="12" r="1" fill="currentColor" stroke="none"/><circle cx="15" cy="12" r="1" fill="currentColor" stroke="none"/><circle cx="9" cy="18" r="1" fill="currentColor" stroke="none"/><circle cx="15" cy="18" r="1" fill="currentColor" stroke="none"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'plug' => '<path d="M12 22v-5M9 8V2m6 6V2M6 8h12v4a6 6 0 0 1-12 0V8Z"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3.6 9h16.8M3.6 15h16.8M12 3a14.5 14.5 0 0 1 0 18M12 3a14.5 14.5 0 0 0 0 18"/>',
        'code' => '<path d="m16 18 6-6-6-6M8 6l-6 6 6 6"/>',
        'sliders' => '<path d="M4 21v-7m0-4V3m8 18v-9m0-4V3m8 18v-5m0-4V3M1 14h6m2-6h6m2 8h6"/>',
        'bold' => '<path d="M7 5h6a3.500 3.500 0 0 1 0 7H7zM7 12h7a3.500 3.500 0 0 1 0 7H7z"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.500" cy="9.500" r="1.500"/><path d="m4 18 5-5 3 3 4-4 4 4"/>',
        'italic' => '<path d="M11 5h6M7 19h6M14 5l-4 14"/>',
        'pause' => '<path d="M9 5v14M15 5v14"/>',
        'play' => '<path d="M7 4.5v15l12-7.5z"/>',
        'qr' => '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h2v2h-2zM18 14h2M14 18v2M18 18h2v2h-2z"/>',
        'smile' => '<circle cx="12" cy="12" r="9"/><path d="M8.500 14.500a4.500 4.500 0 0 0 7 0M9 9.500h.01M15 9.500h.01"/>',
        'strike' => '<path d="M4 12h16M16.500 7.500C16 6 14.300 5 12 5c-2.600 0-4.500 1.300-4.500 3.300M7.500 16c.5 1.800 2.300 3 4.700 3 2.700 0 4.600-1.400 4.600-3.500"/>',
        'ticks' => '<path d="m2 13 4 4L15 7M11 16l1.500 1L22 7"/>',
    ];

    /** Other names the pages use for the same drawings. */
    private const ALIASES = ['users' => 'group', 'chat' => 'message', 'alert' => 'warning', 'info' => 'help', 'location' => 'pin'];

    public static function known(string $name): string
    {
        $name = self::ALIASES[$name] ?? $name;

        return isset(self::PATHS[$name]) ? $name : 'grid';
    }

    public static function svgBody(string $name): string
    {
        return self::PATHS[self::known($name)];
    }
}
