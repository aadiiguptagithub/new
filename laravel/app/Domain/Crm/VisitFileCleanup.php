<?php

namespace App\Domain\Crm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class VisitFileCleanup
{
    public static function schedule(int $tenant, array $paths): void
    {
        $ids = [];
        foreach (array_unique($paths) as $path) {
            $ids[] = DB::table('visit_file_cleanup')->insertGetId([
                'tenant_id' => $tenant, 'path' => $path, 'created_at' => now(),
            ]);
        }
        if ($ids) {
            DB::afterCommit(static fn () => self::run($ids));
        }
    }

    public static function run(?array $ids = null): void
    {
        $query = DB::table('visit_file_cleanup')->orderBy('id');
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        } else {
            $query->limit(200);
        }
        foreach ($query->get() as $row) {
            try {
                $prefix = 'tenants/'.$row->tenant_id.'/visits/';
                $path = $row->path;
                if (! str_starts_with($path, $prefix) ||
                    ! preg_match('~^[0-9A-Z]{26}/(?:[0-9A-Z]{26}/)?[0-9A-Z]{26}\.(webp|pdf|webm|docx|xlsx)$~D', substr($path, strlen($prefix)))) {
                    throw new \RuntimeException('Invalid media path');
                }
                $absolute = storage_path('app/private');
                foreach (explode('/', $path) as $part) {
                    $absolute .= DIRECTORY_SEPARATOR.$part;
                    if (is_link($absolute)) {
                        throw new \RuntimeException('Linked media path');
                    }
                }
                if (file_exists($absolute) && ! unlink($absolute)) {
                    throw new \RuntimeException('Cannot remove visit media');
                }
                $dir = dirname($absolute);
                while ($dir !== storage_path('app/private/tenants/'.$row->tenant_id.'/visits') && basename($dir) !== 'visits') {
                    if (! is_dir($dir) || ! @rmdir($dir)) {
                        break;
                    }
                    $dir = dirname($dir);
                }
                DB::table('visit_file_cleanup')->where('id', $row->id)->delete();
            } catch (\Throwable) {
                Log::warning('Visit media removal pending retry', ['cleanup_id' => $row->id]);
            }
        }
    }
}
