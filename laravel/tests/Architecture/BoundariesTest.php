<?php

test('F01 domain source does not depend on HTTP or prototype persistence', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app/Domain'));
    $count = 0;
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $source = file_get_contents($file->getPathname());
            expect($source)->not->toContain('App\\Http', 'Illuminate\\Http', 'localStorage', 'Redis::', 'withoutGlobalScopes(');
            $count++;
        }
    }
    expect($count)->toBeGreaterThan(10);
});
