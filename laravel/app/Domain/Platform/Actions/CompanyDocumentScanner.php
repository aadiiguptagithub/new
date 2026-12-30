<?php

namespace App\Domain\Platform\Actions;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class CompanyDocumentScanner
{
    /** Whether a file may be taken now: a scanner works, or this server is allowed to do without one. */
    public function available(): bool
    {
        if ($this->configured()) {
            return true;
        }
        $required = config('company_documents.required');

        return $required === null || $required === ''
            ? blank(config('company_documents.scanner')) && blank(config('company_documents.definitions'))
            : ! filter_var($required, FILTER_VALIDATE_BOOL);
    }

    public function configured(): bool
    {
        $executable = config('company_documents.scanner');
        $definitions = config('company_documents.definitions');

        return is_string($executable) && is_file($executable) && is_string($definitions) && is_dir($definitions)
            && (is_file($definitions.'/main.cvd') || is_file($definitions.'/main.cld'))
            && $this->hasFreshDailyDefinitions($definitions);
    }

    public function clean(string $path): bool
    {
        if (! $this->configured()) {
            throw new RuntimeException('Company document scanner unavailable.');
        }

        $scan = new Process([config('company_documents.scanner'), '--database='.config('company_documents.definitions'), '--no-summary', '--alert-exceeds-max=yes', '--', $path]);
        try {
            $status = $scan->setTimeout(60)->run();
        } catch (Throwable) {
            throw new RuntimeException('Company document scan could not complete.');
        }

        return match ($status) {
            0 => true,
            1 => false,
            default => throw new RuntimeException('Company document scan could not complete.'),
        };
    }

    private function hasFreshDailyDefinitions(string $directory): bool
    {
        $maximumHours = filter_var(config('company_documents.max_signature_age_hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($maximumHours === false) {
            return false;
        }

        $now = now();
        $minimum = $now->copy()->subHours($maximumHours)->timestamp;
        $maximum = $now->addMinutes(5)->timestamp;
        $found = false;
        foreach (['daily.cvd', 'daily.cld'] as $name) {
            $path = $directory.'/'.$name;
            if (! is_file($path)) {
                continue;
            }

            $found = true;
            $header = @file_get_contents($path, false, null, 0, 512);
            $fields = is_string($header) && strlen($header) === 512 ? explode(':', trim($header)) : [];
            $builtAt = $fields[8] ?? '';
            if (($fields[0] ?? '') !== 'ClamAV-VDB' || ! ctype_digit($builtAt) || (int) $builtAt < $minimum || (int) $builtAt > $maximum) {
                return false;
            }
        }

        return $found;
    }
}
