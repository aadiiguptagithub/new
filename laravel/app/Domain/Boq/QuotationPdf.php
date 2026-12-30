<?php

namespace App\Domain\Boq;

use App\Support\PhpPdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class QuotationPdf
{
    public function path(object $delivery): string
    {
        if (! ctype_digit((string) $delivery->tenant_id) || ! Str::isUlid($delivery->public_id)) {
            throw new RuntimeException('Invalid private document identity.');
        }

        return storage_path('app/private/quotations/'.$delivery->tenant_id.'/'.$delivery->public_id.'.pdf');
    }

    /** A PDF can be made here: by Chromium where the server may run it, otherwise by the PHP writer. */
    public function hasRenderer(): bool
    {
        return PhpPdf::available() || $this->chromium() !== null;
    }

    /** The Chromium binary, when this server has one and lets PHP start it. */
    private function chromium(): ?string
    {
        if (! function_exists('proc_open')) {
            return null;
        }
        $binary = config('boq.chromium_binary');
        if ($binary === false) {
            return null;
        }
        if (is_string($binary) && is_file($binary)) {
            return $binary;
        }
        $matches = app()->isProduction() ? [] : glob(base_path('../.tools/browsers/chromium_headless_shell-*/chrome-headless-shell-win64/chrome-headless-shell.exe'));

        return isset($matches[0]) && is_file($matches[0]) ? $matches[0] : null;
    }

    public function render(object $delivery, array $snapshot): string
    {
        $destination = $this->path($delivery);
        File::ensureDirectoryExists(dirname($destination), 0700);
        $paper = $this->paper($delivery, $snapshot);
        try {
            $this->printWithChromium($delivery, $paper, $destination);
        } catch (RuntimeException $failure) {
            // Shared hosting usually has no Chromium, or forbids starting it: there PHP writes the PDF.
            if (! PhpPdf::available()) {
                throw $failure;
            }
            $this->printWithPhp($paper, $destination);
        }

        return hash_file('sha256', $destination);
    }

    /**
     * What both renderers print.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function paper(object $delivery, array $snapshot): array
    {
        $quote = isset($delivery->quotation_id, $delivery->tenant_id)
            ? DB::table('boq_quotations')
                ->where('tenant_id', $delivery->tenant_id)
                ->where('id', $delivery->quotation_id)
                ->first(['tenant_id', 'template', 'status', 'created_by'])
            : null;

        return [
            'snapshot' => $snapshot,
            'templateKey' => QuotationTemplates::normalize($quote->template ?? null),
            'statusLabel' => $quote !== null ? ucfirst(str_replace('_', ' ', (string) $quote->status)) : 'Quotation',
        ] + ($quote !== null ? app(QuotationBranding::class)->of($quote) : []);
    }

    /** @param  array<string, mixed>  $paper */
    private function printWithChromium(object $delivery, array $paper, string $destination): void
    {
        $binary = $this->chromium();
        if ($binary === null) {
            throw new RuntimeException('PDF renderer is unavailable.');
        }
        $temporary = $this->temporaryPath($delivery);
        if (is_dir($temporary)) {
            File::deleteDirectory($temporary);
        }
        File::makeDirectory($temporary, 0700);
        try {
            $font = is_file(resource_path('fonts/outfit-latin-wght-normal.woff2'))
                ? resource_path('fonts/outfit-latin-wght-normal.woff2')
                : base_path('node_modules/@fontsource-variable/outfit/files/outfit-latin-wght-normal.woff2');
            $fontData = is_file($font) ? base64_encode(File::get($font)) : '';
            File::put($temporary.'/document.html', view('workspace.quotations.print', $paper + ['fontData' => $fontData])->render());
            $source = 'file:///'.str_replace('\\', '/', $temporary).'/document.html';
            $process = new Process([$binary, '--headless', '--disable-background-networking', '--no-first-run', '--no-pdf-header-footer',
                '--host-resolver-rules=MAP * ~NOTFOUND', '--user-data-dir='.$temporary.'/profile', '--print-to-pdf='.$temporary.'/output.pdf', $source]);
            $process->setTimeout(90)->run();
            $output = $temporary.'/output.pdf';
            $size = is_file($output) ? filesize($output) : false;
            if (! $process->isSuccessful() || $size === false || $size < 500 || $size > 20_000_000) {
                throw new RuntimeException('PDF generation failed.');
            }
            if (file_get_contents($output, false, null, 0, 5) !== '%PDF-') {
                throw new RuntimeException('Invalid PDF output.');
            }
            File::move($output, $destination);
        } finally {
            // This directory is generated under this tenant's private directory, never from request paths.
            File::deleteDirectory($temporary);
        }
    }

    /**
     * The same quotation on a plain table layout, written by PHP alone.
     *
     * @param  array<string, mixed>  $paper
     */
    private function printWithPhp(array $paper, string $destination): void
    {
        $snapshot = $paper['snapshot'];
        $bytes = PhpPdf::write(view('workspace.quotations.print-portable', $paper)->render(),
            $snapshot['company']['name'].'  ·  '.QuotationSheet::identity($snapshot).'  ·  '.$snapshot['number'].'  ·  V'.$snapshot['edition'], cover: true);
        if (strlen($bytes) > 20_000_000) {
            throw new RuntimeException('PDF generation failed.');
        }
        File::put($destination, $bytes);
    }

    public function verifiedPath(object $delivery): string
    {
        $path = $this->path($delivery);
        abort_unless(is_string($delivery->pdf_hash) && is_file($path) && hash_equals($delivery->pdf_hash, hash_file('sha256', $path)), 404);

        return $path;
    }

    public function bytes(object $delivery): int
    {
        $size = filesize($this->path($delivery));
        if ($size === false) {
            throw new RuntimeException('The generated PDF is missing.');
        }

        return $size;
    }

    public function temporaryPath(object $delivery): string
    {
        return dirname($this->path($delivery)).'/render-'.$delivery->public_id;
    }
}
