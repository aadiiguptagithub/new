<?php

namespace App\Domain\Tenancy;

use App\Domain\Platform\Actions\PlatformSettings;
use App\Support\ThemeColor;
use Illuminate\Support\Facades\DB;

/**
 * The colours of what goes out on paper or by email: quotations, invoices and mail pages. They come from the theme
 * of the panel that sends them, so a studio in Emerald sends an emerald quotation. The paper itself stays white.
 */
final class PaperColors
{
    /**
     * Each theme as [its button colour, its deep tone]: --theme-btn-end and --theme-primary of resources/css/themes.css.
     * The web pages read the same pairs from resources/css/paper-colors.css.
     */
    public const THEMES = [
        'ivory' => ['#4338ca', '#1e1b4b'],
        'cobalt' => ['#0369a1', '#082f49'],
        'emerald' => ['#047857', '#022c22'],
        'amber' => ['#c2410c', '#431407'],
        'crimson' => ['#be123c', '#4c0519'],
        'slate' => ['#334155', '#0f172a'],
        'lagoon' => ['#0f766e', '#0b3b3a'],
        'sage' => ['#4a6b52', '#26382c'],
        'sandstone' => ['#84572b', '#3d2b1a'],
        'lavender' => ['#6a4bc4', '#2e1f5e'],
        'mulberry' => ['#942866', '#4a1036'],
        'harbor' => ['#1f5391', '#12233d'],
        'evergreen' => ['#256b53', '#14302a'],
        'walnut' => ['#964a30', '#3a2a22'],
        'midnight' => ['#2f62cf', '#24449a'],
        'carbon' => ['#5b6270', '#3b404b'],
        'forest-night' => ['#24795a', '#17503c'],
        'deep-sea' => ['#177382', '#0f4f5a'],
        'aubergine' => ['#7a4fc2', '#4c2d85'],
        'ember' => ['#a85417', '#6b3510'],
    ];

    /**
     * "main" stands under white text, "deep" fills large areas, "soft" lies behind text and "light" is text on "deep".
     *
     * @return array{theme: string, custom: ?string, main: string, deep: string, soft: string, line: string, light: string}
     */
    public static function of(ClientTheme $theme, ?string $custom = null): array
    {
        $own = $theme === ClientTheme::Custom ? ThemeColor::readable(ThemeColor::normalise($custom) ?? ClientTheme::DEFAULT_CUSTOM_COLOR) : null;
        [$main, $deep] = $own === null ? self::THEMES[$theme->value] : [$own, self::mix($own, '#0b1020', 38)];

        return ['theme' => $theme->value, 'custom' => $own, 'main' => $main, 'deep' => $deep,
            'soft' => self::mix($main, '#ffffff', 8), 'line' => self::mix($main, '#e2e7f0', 14), 'light' => self::mix($main, '#ffffff', 32)];
    }

    /** @return array{theme: string, custom: ?string, main: string, deep: string, soft: string, line: string, light: string} */
    public static function ofStudio(int $tenantId): array
    {
        $studio = DB::table('tenants')->where('id', $tenantId)->first(['ui_theme', 'ui_theme_color']);

        return self::of(ClientTheme::fromStored($studio->ui_theme ?? null), $studio->ui_theme_color ?? null);
    }

    /** @return array{theme: string, custom: ?string, main: string, deep: string, soft: string, line: string, light: string} */
    public static function ofPlatform(): array
    {
        $theme = ClientTheme::fromStored((string) (app(PlatformSettings::class)->read('branding')['brand_theme'] ?? ''));

        // SaaS Admin has no colour picker: there an old "custom" value shows as Indigo.
        return self::of($theme === ClientTheme::Custom ? ClientTheme::Ivory : $theme);
    }

    /** So many percent of one colour in another, as color-mix(in srgb, …) does it. */
    private static function mix(string $colour, string $into, int $percent): string
    {
        [$a, $b] = array_map(fn (string $hex): array => array_map(hexdec(...), str_split(substr($hex, 1), 2)), [$colour, $into]);

        return sprintf('#%02x%02x%02x', ...array_map(fn (int|float $x, int|float $y): int => (int) round(($x * $percent + $y * (100 - $percent)) / 100), $a, $b));
    }
}
