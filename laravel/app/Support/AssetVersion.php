<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Identifies the front-end build a page was rendered against.
 *
 * The panels swap page content without a full reload. When a new build is
 * deployed, tabs that are already open still hold the old stylesheet, so the
 * panel compares this value and does one full reload when it changes.
 */
final class AssetVersion
{
    private static ?string $current = null;

    public static function current(): string
    {
        if (self::$current === null) {
            $manifest = public_path('build/manifest.json');
            $stamp = is_file($manifest) ? (string) filemtime($manifest) : 'dev';
            self::$current = substr(md5($stamp), 0, 12);
        }

        return self::$current;
    }
}
