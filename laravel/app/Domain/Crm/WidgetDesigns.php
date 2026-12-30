<?php

namespace App\Domain\Crm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class WidgetDesigns
{
    public const DEFAULT = 'atelier-warm';

    /** The side panel of the designs that have one. */
    public const PROMISE = [
        'eyebrow' => 'STUDIO PROMISE',
        'title' => 'Tailored Interior Costing & Design',
        'points' => ['Room-wise transparent BOQ', '3D concept & material guidance', 'Dedicated project lead'],
        'foot' => '100% obligation-free consultation',
    ];

    /**
     * 10 production interior-studio website popup widget designs.
     *
     * @return array<string, array{
     *     name: string,
     *     tagline: string,
     *     badge: string,
     *     swatch: string,
     *     surface: string,
     *     theme: string,
     *     accent: string,
     *     layout: string
     * }>
     */
    public static function all(): array
    {
        return [
            'atelier-warm' => [
                'name' => 'Signature Terracotta',
                'tagline' => 'Warm terracotta studio header with soft cream card',
                'badge' => 'FREE 3D DESIGN CONSULTATION',
                'swatch' => '#c45212',
                'surface' => '#fffaf6',
                'theme' => 'orange',
                'accent' => 'orange',
                'layout' => 'card',
            ],
            'minimal' => [
                'name' => 'Swiss Minimal Clean',
                'tagline' => 'Crisp white architectural popup with charcoal hairline inputs',
                'badge' => 'INTERIOR ENQUIRY',
                'swatch' => '#111827',
                'surface' => '#ffffff',
                'theme' => 'light',
                'accent' => 'navy',
                'layout' => 'minimal',
            ],
            'split' => [
                'name' => 'Split Studio Showcase',
                'tagline' => '2-column modal with dark studio highlights rail & clean form',
                'badge' => 'TURNKEY INTERIORS & BOQ',
                'swatch' => '#1e293b',
                'surface' => '#f8fafc',
                'theme' => 'light',
                'accent' => 'navy',
                'layout' => 'split',
            ],
            'obsidian-gold' => [
                'name' => 'Obsidian & Champagne Gold',
                'tagline' => 'Luxury dark charcoal modal with warm champagne-gold CTA',
                'badge' => 'BESPOKE LUXURY INTERIORS',
                'swatch' => '#b8892d',
                'surface' => '#181c24',
                'theme' => 'light',
                'accent' => 'orange',
                'layout' => 'card',
            ],
            'emerald-luxe' => [
                'name' => 'Forest Emerald Studio',
                'tagline' => 'Deep botanical emerald header band with soft sage accents',
                'badge' => 'BOOK FREE SITE & BOQ ESTIMATE',
                'swatch' => '#14533e',
                'surface' => '#f3f8f6',
                'theme' => 'light',
                'accent' => 'emerald',
                'layout' => 'card',
            ],
            'nordic-sage' => [
                'name' => 'Nordic Sage & Linen',
                'tagline' => 'Scandinavian sage-mint border frame with calm slate-teal CTA',
                'badge' => 'HOME & MODULAR CONSULTATION',
                'swatch' => '#23534e',
                'surface' => '#f2f7f5',
                'theme' => 'light',
                'accent' => 'emerald',
                'layout' => 'card',
            ],
            'royal-navy' => [
                'name' => 'Executive Navy & Brass',
                'tagline' => 'Architectural navy banner with warm brass accent stripe',
                'badge' => 'GET ROOM-WISE COST ESTIMATE',
                'swatch' => '#142d4e',
                'surface' => '#f7f9fc',
                'theme' => 'light',
                'accent' => 'navy',
                'layout' => 'card',
            ],
            'sandstone-arch' => [
                'name' => 'Sandstone Villa Frame',
                'tagline' => 'Earthy travertine frame, classic serif heading & espresso CTA',
                'badge' => 'PRIVATE STUDIO CONSULTATION',
                'swatch' => '#6b5340',
                'surface' => '#faf6f0',
                'theme' => 'orange',
                'accent' => 'orange',
                'layout' => 'card',
            ],
            'glass-modern' => [
                'name' => 'Modern Indigo Studio',
                'tagline' => 'Sleek indigo top gradient with soft floating input fields',
                'badge' => 'INSTANT PROJECT ENQUIRY',
                'swatch' => '#3730a3',
                'surface' => '#f6f7ff',
                'theme' => 'light',
                'accent' => 'indigo',
                'layout' => 'card',
            ],
            'editorial-serif' => [
                'name' => 'Olive Editorial Gallery',
                'tagline' => 'Centered magazine-style serif header with olive-stone accents',
                'badge' => 'ARCHITECTURAL & INTERIOR STUDIO',
                'swatch' => '#5c6649',
                'surface' => '#f7f8f4',
                'theme' => 'light',
                'accent' => 'emerald',
                'layout' => 'minimal',
            ],
        ];
    }

    /**
     * Exact customizable color slots for every one of the 10 popup designs.
     *
     * @return array<string, list<array{key: string, label: string, var: string, default: string, swatch?: bool}>>
     */
    public static function colorSlots(): array
    {
        return [
            'atelier-warm' => [
                ['key' => 'head_bg', 'label' => 'Header background', 'var' => '--pw-head-bg', 'default' => '#c45212', 'swatch' => true],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#ffffff'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#ffffff'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#ffffff'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#fffaf6'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#182230'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#c45212'],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Card border', 'var' => '--pw-border', 'default' => '#ead8cc'],
            ],
            'minimal' => [
                ['key' => 'head_bg', 'label' => 'Header background', 'var' => '--pw-head-bg', 'default' => '#ffffff'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#111827'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#111827'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#525866'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#ffffff'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#111827'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#111827', 'swatch' => true],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Card border', 'var' => '--pw-border', 'default' => '#d1d5db'],
            ],
            'split' => [
                ['key' => 'rail_bg', 'label' => 'Left panel background', 'var' => '--pw-rail-bg', 'default' => '#1e293b', 'swatch' => true],
                ['key' => 'rail_accent', 'label' => 'Left panel highlight', 'var' => '--pw-rail-accent', 'default' => '#fbbf24'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#b45309'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#0f172a'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#5b6677'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#ffffff'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#0f172a'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#0f172a'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#1e293b'],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
            ],
            'obsidian-gold' => [
                ['key' => 'head_bg', 'label' => 'Header background', 'var' => '--pw-head-bg', 'default' => '#12161d'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#eab308'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#f8fafc'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#cbd5e1'],
                ['key' => 'surface', 'label' => 'Modal background', 'var' => '--pw-surface', 'default' => '#181c24'],
                ['key' => 'input_bg', 'label' => 'Input background', 'var' => '--pw-input-bg', 'default' => '#0e1218'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#e2e8f0'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#f8fafc'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#b8892d', 'swatch' => true],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#17120a'],
            ],
            'emerald-luxe' => [
                ['key' => 'head_bg', 'label' => 'Header background', 'var' => '--pw-head-bg', 'default' => '#14533e', 'swatch' => true],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#d1fae5'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#ffffff'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#dcfce7'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#f4f9f7'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#14382c'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#14533e'],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Card border', 'var' => '--pw-border', 'default' => '#c5ddd4'],
            ],
            'nordic-sage' => [
                ['key' => 'head_bg', 'label' => 'Header band', 'var' => '--pw-head-bg', 'default' => '#e3efe9'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#23534e'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#163532'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#496662'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#f3f7f5'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#163532'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#23534e', 'swatch' => true],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Frame border', 'var' => '--pw-border', 'default' => '#b8d1c9'],
            ],
            'royal-navy' => [
                ['key' => 'head_bg', 'label' => 'Header banner', 'var' => '--pw-head-bg', 'default' => '#142d4e', 'swatch' => true],
                ['key' => 'stripe', 'label' => 'Bottom accent stripe', 'var' => '--pw-stripe', 'default' => '#d97706'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#fbbf24'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#ffffff'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#dbeafe'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#f7f9fc'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#142d4e'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#142d4e'],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
            ],
            'sandstone-arch' => [
                ['key' => 'head_bg', 'label' => 'Header band', 'var' => '--pw-head-bg', 'default' => '#f3ece1'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#8a5a3b'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#2d241c'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#695d52'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#faf6f0'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#2d241c'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#6b5340', 'swatch' => true],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Frame border', 'var' => '--pw-border', 'default' => '#cbbba8'],
            ],
            'glass-modern' => [
                ['key' => 'head_start', 'label' => 'Header gradient start', 'var' => '--pw-head-start', 'default' => '#312e81'],
                ['key' => 'stripe', 'label' => 'Header gradient end', 'var' => '--pw-stripe', 'default' => '#4338ca'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#e0e7ff'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#ffffff'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#e0e7ff'],
                ['key' => 'surface', 'label' => 'Form background', 'var' => '--pw-surface', 'default' => '#f7f8ff'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#1e1b4b'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#3730a3', 'swatch' => true],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Card border', 'var' => '--pw-border', 'default' => '#c7d2fe'],
            ],
            'editorial-serif' => [
                ['key' => 'stripe', 'label' => 'Top accent bar', 'var' => '--pw-stripe', 'default' => '#7f8868'],
                ['key' => 'badge_ink', 'label' => 'Badge text', 'var' => '--pw-badge-ink', 'default' => '#5c6649'],
                ['key' => 'head_ink', 'label' => 'Heading text', 'var' => '--pw-head-ink', 'default' => '#292f21'],
                ['key' => 'head_muted', 'label' => 'Subtitle text', 'var' => '--pw-head-muted', 'default' => '#616856'],
                ['key' => 'surface', 'label' => 'Card background', 'var' => '--pw-surface', 'default' => '#f8f9f5'],
                ['key' => 'label_ink', 'label' => 'Field label text', 'var' => '--pw-label-ink', 'default' => '#292f21'],
                ['key' => 'ink', 'label' => 'Input & form text', 'var' => '--pw-ink', 'default' => '#182230'],
                ['key' => 'accent', 'label' => 'Button color', 'var' => '--pw-accent', 'default' => '#4c563c', 'swatch' => true],
                ['key' => 'btn_ink', 'label' => 'Button text', 'var' => '--pw-btn-ink', 'default' => '#ffffff'],
                ['key' => 'border', 'label' => 'Card & divider border', 'var' => '--pw-border', 'default' => '#cfd5c5'],
            ],
        ];
    }

    /**
     * Read sanitized custom design palettes for a tenant.
     *
     * @return array<string, array<string, string>>
     */
    public static function tenantPalettes(int $tenantId): array
    {
        if (! Schema::hasColumn('tenants', 'widget_design_palettes')) {
            return [];
        }
        $raw = DB::table('tenants')->where('id', $tenantId)->value('widget_design_palettes');
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? self::sanitizePalettes($decoded) : [];
    }

    /**
     * Merge saved tenant overrides over factory defaults for every design.
     *
     * @param  array<string, array<string, string>>  $saved
     * @return array<string, array<string, string>>
     */
    public static function resolvedPalettes(array $saved = []): array
    {
        $clean = self::sanitizePalettes($saved);
        $resolved = [];
        foreach (self::colorSlots() as $design => $slots) {
            $resolved[$design] = [];
            foreach ($slots as $slot) {
                $key = $slot['key'];
                $resolved[$design][$key] = $clean[$design][$key] ?? $slot['default'];
            }
        }

        return $resolved;
    }

    /**
     * Strict `#rrggbb` sanitizer for untrusted palette maps.
     *
     * @param  array<mixed>  $input
     * @return array<string, array<string, string>>
     */
    public static function sanitizePalettes(array $input): array
    {
        $slotsByDesign = self::colorSlots();
        $out = [];
        foreach ($input as $design => $colors) {
            if (! is_string($design) || ! isset($slotsByDesign[$design]) || ! is_array($colors)) {
                continue;
            }
            $validKeys = array_column($slotsByDesign[$design], 'key');
            foreach ($colors as $k => $hex) {
                if (is_string($k) && in_array($k, $validKeys, true) && is_string($hex) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $hex) === 1) {
                    $out[$design][$k] = strtolower($hex);
                }
            }
        }

        return $out;
    }

    /**
     * The colours a studio saved for a design, as the custom properties of its stylesheet.
     *
     * @param  array<string, array<string, string>>  $saved  sanitized palettes
     * @return array<string, string>
     */
    public static function vars(array $saved, string $design): array
    {
        $colors = $saved[$design] ?? [];
        $vars = [];
        foreach (self::colorSlots()[$design] as $slot) {
            if (isset($colors[$slot['key']])) {
                $vars[$slot['var']] = $colors[$slot['key']];
            }
        }
        if ($design === 'editorial-serif' && isset($colors['surface'])) {
            $vars['--pw-head-bg'] = $colors['surface'];
        }
        if (! isset($colors['label_ink']) && isset($colors['ink'])) {
            $vars['--pw-label-ink'] = $colors['ink'];
        }
        if (! isset($colors['head_muted']) && isset($colors['head_ink'])) {
            $vars['--pw-head-muted'] = 'color-mix(in srgb, '.$colors['head_ink'].' 82%, transparent)';
        }

        return $vars;
    }

    /**
     * What a published form looks like, for the hosted page, the popup on a website and the previews in the panel.
     *
     * @return array<string, mixed>
     */
    public static function form(object $form): array
    {
        $appearance = $form->appearance === null ? [] : json_decode($form->appearance, true, flags: JSON_THROW_ON_ERROR);
        $fields = json_decode($form->fields, true, flags: JSON_THROW_ON_ERROR);
        $design = self::resolve($appearance['design'] ?? null, $appearance['layout'] ?? null, $appearance['accent'] ?? null, $form->theme ?? null);

        return [
            'design' => $design,
            'font' => $appearance['font'] ?? 'outfit',
            'badge' => self::all()[$design]['badge'],
            'title' => $form->title,
            'intro' => $appearance['intro'] ?? '',
            'button' => $appearance['button'] ?? 'Book Free Consultation',
            'fields' => $fields,
            'steps' => LeadFormSchema::wizard($fields, $appearance),
            'contactStep' => $appearance['contact_step'] ?? LeadFormSchema::CONTACT_STEP,
            'promise' => self::PROMISE,
        ];
    }

    /** The stylesheet the popup carries into the studio's website: the form, one design and the dialog around it. */
    public static function css(string $design): string
    {
        $css = implode('', array_map(static fn (string $file): string => (string) file_get_contents(resource_path("css/widget/{$file}.css")), ['base', $design, 'popup']));

        return trim((string) preg_replace(['~/\*.*?\*/~s', '/\s+/'], ['', ' '], $css));
    }

    /**
     * Render strict CSP-safe (`style-src 'self'`) CSS custom property overrides for saved palettes.
     *
     * @param  array<string, array<string, string>>  $saved
     */
    public static function renderCss(array $saved, ?string $onlyDesign = null): string
    {
        $clean = self::sanitizePalettes($saved);
        $slotsByDesign = self::colorSlots();
        $rules = [];

        foreach ($clean as $design => $colors) {
            if ($onlyDesign !== null && $design !== $onlyDesign) {
                continue;
            }
            if ($colors === [] || ! isset($slotsByDesign[$design])) {
                continue;
            }
            $swatchKey = array_column(array_filter($slotsByDesign[$design], static fn (array $slot): bool => $slot['swatch'] ?? false), 'key')[0] ?? '';
            $decls = [];
            foreach (self::vars($clean, $design) as $var => $value) {
                $decls[] = "{$var}: {$value};";
            }
            $rules[] = "html body .public-widget.pw-shell[data-widget-design='{$design}'] { ".implode(' ', $decls).' }';
            if (isset($colors['accent']) || isset($colors['btn_ink'])) {
                $ctaDecls = [];
                if (isset($colors['accent'])) {
                    $ctaDecls[] = 'background: '.$colors['accent'].' !important;';
                    $ctaDecls[] = 'border-color: '.$colors['accent'].' !important;';
                }
                if (isset($colors['btn_ink'])) {
                    $ctaDecls[] = 'color: '.$colors['btn_ink'].' !important;';
                }
                $rules[] = "html body .ws-browser-stage[data-widget-design='{$design}'] .ws-site-cta { ".implode(' ', $ctaDecls).' }';
            }
            if (isset($colors[$swatchKey])) {
                $rules[] = "html body .ws-design-swatch[data-ws-swatch='{$design}'] { background: {$colors[$swatchKey]}; }";
            }
        }

        return "/* Tenant custom popup design palettes */\n".implode("\n", $rules)."\n";
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return list<string> */
    public static function acceptedInputKeys(): array
    {
        return array_values(array_unique([...self::keys(), 'card']));
    }

    public static function resolve(?string $design, ?string $layout = null, ?string $accent = null, ?string $theme = null): string
    {
        if (is_string($design) && array_key_exists($design, self::all())) {
            return $design;
        }
        if ($design === 'card') {
            return self::DEFAULT;
        }
        if ($layout === 'split') {
            return 'split';
        }
        if ($layout === 'minimal') {
            return 'minimal';
        }
        if ($accent === 'navy') {
            return 'royal-navy';
        }
        if ($accent === 'emerald') {
            return 'emerald-luxe';
        }
        if ($accent === 'indigo') {
            return 'glass-modern';
        }
        if ($theme === 'light') {
            return 'minimal';
        }

        return self::DEFAULT;
    }

    /**
     * @return array{name: string, tagline: string, badge: string, swatch: string, surface: string, theme: string, accent: string, layout: string}
     */
    public static function meta(?string $design, ?string $layout = null, ?string $accent = null, ?string $theme = null): array
    {
        $key = self::resolve($design, $layout, $accent, $theme);

        return self::all()[$key];
    }
}
