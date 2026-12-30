<?php

$local = base_path('../.tools/visit-ffmpeg/');
$binary = is_file($local.'ffmpeg.exe') ? 'ffmpeg.exe' : 'ffmpeg-local.exe';

return [
    'ffmpeg' => env('VISIT_FFMPEG', PHP_OS_FAMILY === 'Windows' && is_file($local.$binary) ? $local.$binary : 'ffmpeg'),
];
