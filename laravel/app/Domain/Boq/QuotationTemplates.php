<?php

namespace App\Domain\Boq;

final class QuotationTemplates
{
    public const DEFAULT = 'editorial';

    /**
     * The designs. They differ in layout only: the colour is that of the studio's theme (PaperColors).
     * "edge" and "head" tell the PHP PDF writer, which reads no stylesheet, how the paper is framed and whether the
     * head of the table is dark.
     *
     * @return array<string, array{name: string, subtitle: string, edge: string, head: string}>
     */
    public static function all(): array
    {
        $design = fn (string $name, string $subtitle, string $edge, string $head): array => compact('name', 'subtitle', 'edge', 'head');

        return [
            'editorial' => $design('Atelier Editorial', 'Accent rule on top and tinted room sections', 'top', 'soft'),
            'executive' => $design('Executive Dark', 'Deep header band and a bold total block', 'band', 'dark'),
            'minimal' => $design('Swiss Minimal', 'Gallery grid with hairline rules', 'top', 'soft'),
            'signature' => $design('Studio Signature', 'Left accent rail, split hero cards and room pills', 'rail', 'soft'),
            'formal' => $design('Classic Formal', 'Framed turnkey estimate with a ruled table', 'frame', 'soft'),
            'terracotta' => $design('Terracotta Rail', 'Wide left rail, serif title and a grand total bar', 'rail', 'soft'),
            'gallery' => $design('Heritage Frame', 'Centred header in a fine frame with a total badge', 'frame', 'soft'),
            'obsidian' => $design('Obsidian Overlap', 'Deep hero, floating client card and striped rows', 'band', 'dark'),
            'nordic' => $design('Nordic Slate', 'Reference pill, deep total banner and carded items', 'top', 'dark'),
            'olive' => $design('Olive Atelier', 'Top bar, ruled grand total and bordered item cards', 'top', 'soft'),
            'forest' => $design('Forest Banded', 'Deep left rail, tinted party cards and banded rows', 'rail', 'soft'),
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function normalize(?string $value): string
    {
        return is_string($value) && array_key_exists($value, self::all()) ? $value : self::DEFAULT;
    }
}
