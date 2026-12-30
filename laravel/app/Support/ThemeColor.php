<?php

namespace App\Support;

/**
 * A custom studio colour. White text sits on this colour (buttons, the active menu item), so a
 * colour that is too light is darkened until that text is readable.
 */
final class ThemeColor
{
    /** WCAG AA contrast for normal text against white. */
    private const MIN_CONTRAST = 4.5;

    /** Returns the colour as lowercase #rrggbb, or null when it is not a 6-digit hex colour. */
    public static function normalise(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^#[0-9a-fA-F]{6}$/', trim($value)) !== 1) {
            return null;
        }

        return strtolower(trim($value));
    }

    /** The same colour, darkened step by step until white text on it passes the contrast check. */
    public static function readable(string $hex): string
    {
        $rgb = array_map(hexdec(...), str_split(substr($hex, 1), 2));
        for ($step = 0; $step < 40 && self::contrastWithWhite($rgb) < self::MIN_CONTRAST; $step++) {
            $rgb = array_map(fn (int|float $channel): int => (int) floor($channel * 0.94), $rgb);
        }

        return sprintf('#%02x%02x%02x', ...$rgb);
    }

    /** @param array<int, int|float> $rgb */
    private static function contrastWithWhite(array $rgb): float
    {
        [$r, $g, $b] = array_map(function (int|float $channel): float {
            $c = $channel / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 1.05 / (0.2126 * $r + 0.7152 * $g + 0.0722 * $b + 0.05);
    }
}
