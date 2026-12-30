<?php

namespace App\Domain\Billing;

use App\Support\PhpPdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class SaasInvoicePdf
{
    public function hasRenderer(): bool
    {
        return PhpPdf::available() || (function_exists('proc_open') && $this->resolveBinary() !== null);
    }

    private function resolveBinary(): ?string
    {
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

    /**
     * The invoice as an A4 PDF: by Chromium where the server may run it, otherwise by the PHP writer.
     *
     * @param  array<string, mixed>  $paper  see SaasInvoiceDocument::paper()
     */
    public function renderBytes(array $paper): ?string
    {
        try {
            $bytes = $this->renderChromium($paper);
            if ($bytes !== null) {
                return $bytes;
            }
        } catch (RuntimeException) {
            // Shared hosting may deny child processes even with a configured binary.
        }
        try {
            $bytes = PhpPdf::write(view('platform.saas-invoices.pdf-portable', ['paper' => $paper])->render());
        } catch (RuntimeException) {
            return null;
        }

        return strlen($bytes) <= 15_000_000 ? $bytes : null;
    }

    /** @param array<string, mixed> $paper */
    private function renderChromium(array $paper): ?string
    {
        $binary = function_exists('proc_open') ? $this->resolveBinary() : null;
        if ($binary === null) {
            return null;
        }

        $temporary = storage_path('app/private/saas-invoices-tmp/'.(string) Str::ulid());
        File::ensureDirectoryExists($temporary, 0700);

        try {
            $font = resource_path('fonts/outfit-latin-wght-normal.woff2');
            File::put($temporary.'/invoice.html', view('platform.saas-invoices.pdf', [
                'paper' => $paper,
                'fontData' => is_file($font) ? base64_encode(File::get($font)) : '',
            ])->render());
            $source = 'file:///'.str_replace('\\', '/', $temporary).'/invoice.html';
            $output = $temporary.'/invoice.pdf';

            $process = new Process([
                $binary,
                '--headless',
                '--disable-background-networking',
                '--no-first-run',
                '--no-pdf-header-footer',
                '--host-resolver-rules=MAP * ~NOTFOUND',
                '--user-data-dir='.$temporary.'/profile',
                '--print-to-pdf='.$output,
                $source,
            ]);
            $process->setTimeout(60)->run();

            if (! $process->isSuccessful() || ! is_file($output) || filesize($output) < 500 || filesize($output) > 15_000_000) {
                return null;
            }

            $bytes = File::get($output, true);
            if (! str_starts_with($bytes, '%PDF-')) {
                return null;
            }

            return $bytes;
        } finally {
            File::deleteDirectory($temporary);
        }
    }
}
