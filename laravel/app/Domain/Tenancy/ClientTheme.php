<?php

namespace App\Domain\Tenancy;

/**
 * The studio themes. The colours of each are in resources/css/themes.css; Custom is mixed there from a
 * colour the studio picks. A new key must be at most 16 characters and must not be a name in LEGACY.
 */
enum ClientTheme: string
{
    case Ivory = 'ivory';
    case Cobalt = 'cobalt';
    case Emerald = 'emerald';
    case Amber = 'amber';
    case Crimson = 'crimson';
    case Slate = 'slate';
    case Lagoon = 'lagoon';
    case Sage = 'sage';
    case Sandstone = 'sandstone';
    case Lavender = 'lavender';
    case Mulberry = 'mulberry';
    case Harbor = 'harbor';
    case Evergreen = 'evergreen';
    case Walnut = 'walnut';
    case Midnight = 'midnight';
    case Carbon = 'carbon';
    case ForestNight = 'forest-night';
    case DeepSea = 'deep-sea';
    case Aubergine = 'aubergine';
    case Ember = 'ember';
    case Custom = 'custom';

    public const DEFAULT_CUSTOM_COLOR = '#4f46e5';

    /** Names used before the list was cut to six, mapped to the closest colour kept. */
    private const LEGACY = [
        'navy' => 'ivory', 'indigo' => 'ivory', 'plum' => 'ivory',
        'sapphire' => 'cobalt',
        'cypress' => 'emerald', 'olive' => 'emerald', 'teal' => 'emerald',
        'espresso' => 'amber', 'orange' => 'amber',
        'obsidian' => 'slate',
    ];

    /** @return list<self> the ready-made themes, without Custom */
    public static function presets(): array
    {
        return collect(self::cases())->reject(fn (self $theme): bool => $theme === self::Custom)->values()->all();
    }

    /** @return array<string, string> key => name of the ready-made themes */
    public static function labels(): array
    {
        return array_combine(array_column(self::presets(), 'value'), array_map(fn (self $theme): string => $theme->label(), self::presets()));
    }

    /** Reads a saved value, including the names of colours that no longer exist. */
    public static function fromStored(?string $value): self
    {
        $value = (string) $value;

        return self::tryFrom(self::LEGACY[$value] ?? $value) ?? self::Ivory;
    }

    /** @return array<string, string> old name => the colour that replaced it */
    public static function legacyMap(): array
    {
        return self::LEGACY;
    }

    /** The whole theme is dark: menu, page and cards. */
    public function isDark(): bool
    {
        return in_array($this, [self::Midnight, self::Carbon, self::ForestNight, self::DeepSea, self::Aubergine, self::Ember], true);
    }

    /** The menu is dark, also where the page beside it is light. */
    public function hasDarkMenu(): bool
    {
        return $this->isDark() || in_array($this, [self::Harbor, self::Evergreen, self::Walnut], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Ivory => 'Indigo',
            self::Cobalt => 'Sky Blue',
            self::Emerald => 'Emerald',
            self::Amber => 'Sunset Orange',
            self::Crimson => 'Rose',
            self::Slate => 'Graphite',
            self::Lagoon => 'Lagoon',
            self::Sage => 'Sage',
            self::Sandstone => 'Sandstone',
            self::Lavender => 'Lavender',
            self::Mulberry => 'Mulberry',
            self::Harbor => 'Harbour',
            self::Evergreen => 'Evergreen',
            self::Walnut => 'Walnut',
            self::Midnight => 'Midnight',
            self::Carbon => 'Carbon',
            self::ForestNight => 'Forest Night',
            self::DeepSea => 'Deep Sea',
            self::Aubergine => 'Aubergine',
            self::Ember => 'Ember',
            self::Custom => 'Custom colour',
        };
    }

    public function subtitle(): string
    {
        return match ($this) {
            self::Ivory => 'White sidebar · Indigo buttons & icons',
            self::Cobalt => 'White sidebar · Sky blue buttons & icons',
            self::Emerald => 'White sidebar · Emerald buttons & icons',
            self::Amber => 'White sidebar · Orange buttons & icons',
            self::Crimson => 'White sidebar · Rose buttons & icons',
            self::Slate => 'White sidebar · Graphite buttons & icons',
            self::Lagoon => 'White sidebar · Deep teal on a cool page',
            self::Sage => 'White sidebar · Muted green on a soft page',
            self::Sandstone => 'White sidebar · Warm brown on a sand page',
            self::Lavender => 'White sidebar · Soft violet on a pale page',
            self::Mulberry => 'White sidebar · Plum pink on a pale page',
            self::Harbor => 'Navy sidebar · Steel blue on a light page',
            self::Evergreen => 'Dark green sidebar · Green on a light page',
            self::Walnut => 'Dark brown sidebar · Clay on a light page',
            self::Midnight => 'Dark theme · Navy surfaces, blue buttons',
            self::Carbon => 'Dark theme · Neutral grey surfaces',
            self::ForestNight => 'Dark theme · Green-black surfaces',
            self::DeepSea => 'Dark theme · Deep teal surfaces',
            self::Aubergine => 'Dark theme · Purple-black surfaces',
            self::Ember => 'Dark theme · Warm brown surfaces, amber buttons',
            self::Custom => 'White sidebar · Your own colour from the picker',
        };
    }
}
