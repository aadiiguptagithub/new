<?php

// Cache only public, content-hashed build assets. Authenticated HTML stays no-store.
$publicPath = dirname(__DIR__).'/laravel/public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)
    && is_string($path)
    && preg_match('~\A/build/assets/[a-zA-Z0-9_-]+-[a-zA-Z0-9_-]{8}\.(css|js|woff2)\z~', $path, $match)
    && is_file($file = $publicPath.$path)) {
    $etag = '"'.basename($path).'"';
    header('Cache-Control: public, max-age=31536000, immutable');
    header('ETag: '.$etag);
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: '.match ($match[1]) {
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'woff2' => 'font/woff2',
    });
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
    } else {
        header('Content-Length: '.filesize($file));
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            readfile($file);
        }
    }

    return true;
}

return require dirname(__DIR__).'/laravel/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
