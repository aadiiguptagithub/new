<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * A4 PDFs written by PHP alone, for servers without Chromium (shared hosting). Nothing is fetched: pictures
 * travel inside the page and remote addresses are refused. The fonts and their metrics ship with the app, so
 * the server never has to write into its own code folders.
 */
final class PhpPdf
{
    public static function available(): bool
    {
        return class_exists(Dompdf::class);
    }

    /**
     * @param  string|null  $foot  small text at the bottom left of every page, with "Page 2 of 5" on the right
     * @param  bool  $cover  the first page is a cover and carries no such line
     */
    public static function write(string $html, ?string $foot = null, bool $cover = false): string
    {
        if (! self::available()) {
            throw new RuntimeException('PDF renderer is unavailable.');
        }
        $cache = storage_path('framework/cache/pdf-fonts');
        File::ensureDirectoryExists($cache);
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setAllowedProtocols(['data://']);
        $options->setFontDir(resource_path('fonts/pdf'));
        $options->setFontCache($cache);
        $writer = new Dompdf($options);
        $writer->setPaper('A4');
        $writer->loadHtml($html, 'UTF-8');
        $writer->render();
        if ($foot !== null) {
            self::number($writer, $foot, $cover);
        }
        $bytes = (string) $writer->output();
        if (! str_starts_with($bytes, '%PDF-') || strlen($bytes) < 500) {
            throw new RuntimeException('PDF generation failed.');
        }

        return $bytes;
    }

    private static function number(Dompdf $writer, string $foot, bool $cover): void
    {
        $canvas = $writer->getCanvas();
        $metrics = $writer->getFontMetrics();
        $font = $metrics->getFont('outfit') ?? $metrics->getFont('dejavu sans');
        $canvas->page_script(function (int $page, int $pages, $canvas, FontMetrics $metrics) use ($foot, $cover, $font): void {
            if ($cover && $page === 1) {
                return;
            }
            $grey = [0.42, 0.45, 0.5];
            $count = 'Page '.$page.' of '.$pages;
            $y = $canvas->get_height() - 30;
            $canvas->text(34, $y, $foot, $font, 7.5, $grey);
            $canvas->text($canvas->get_width() - 34 - $metrics->getTextWidth($count, $font, 7.5), $y, $count, $font, 7.5, $grey);
        });
    }
}
