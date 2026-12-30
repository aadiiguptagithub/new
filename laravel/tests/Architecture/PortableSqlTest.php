<?php

// The live server runs MariaDB, the tests run on MySQL. These forms work on MySQL only and gave a 500 on the live server.
test('SQL in the app has no form that only MySQL understands', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', FilesystemIterator::SKIP_DOTS));
    $found = [];
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        foreach (['/->>\s*[\'"\\\\]/' => 'column->>path', '/\bAS JSON\)/i' => 'CAST(… AS JSON)', '/\bMEMBER OF\s*\(/i' => 'MEMBER OF'] as $pattern => $name) {
            if (preg_match($pattern, file_get_contents($file->getPathname())) === 1) {
                $found[] = $name.' in '.$file->getFilename();
            }
        }
    }

    expect($found)->toBe([]);
});
