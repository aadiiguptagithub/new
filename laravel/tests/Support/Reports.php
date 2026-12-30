<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;

final class Reports
{
    public static function path(string $filename): string
    {
        $directory = getenv('ATELIER_REPORT_DIR') ?: 'artifacts/test-reports/day-02/part-a';
        if (! preg_match('~\Aartifacts/test-reports/[a-zA-Z0-9/_-]+\z~', $directory) || basename($filename) !== $filename) {
            throw new \InvalidArgumentException('Reports must stay under artifacts/test-reports.');
        }
        File::ensureDirectoryExists(base_path('../'.$directory));

        return base_path('../'.$directory.'/'.$filename);
    }
}
