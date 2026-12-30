<?php

namespace App\Support;

use Illuminate\View\FileViewFinder;

/**
 * On Windows `artisan view:cache` names a compiled view after the file's real path
 * (C:\app\resources\views\leads\index.blade.php) while a web request looked the same view up as
 * C:\app\resources\views/leads/index.blade.php. The two names gave two different cache files, so
 * the warm cache was never used and every page compiled its views again on its first visit.
 * Both sides now use the real path. Linux paths are returned untouched.
 */
final class WindowsViewFinder extends FileViewFinder
{
    protected function findInPaths($name, $paths)
    {
        $found = parent::findInPaths($name, $paths);
        if (DIRECTORY_SEPARATOR !== '\\') {
            return $found;
        }
        $real = realpath($found);

        return $real === false ? $found : $real;
    }
}
