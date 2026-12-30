<?php

namespace App\Http\Controllers;

use App\Domain\Platform\Actions\PlatformSettings;
use App\Support\LogoOnDark;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BrandAssetController extends Controller
{
    public function __invoke(string $kind, PlatformSettings $settings): BinaryFileResponse|Response
    {
        abort_unless(in_array($kind, ['logo', 'favicon'], true), 404);
        $branding = $settings->read('branding');
        $file = $branding[$kind.'_path'] ?? null;
        abort_unless(is_string($file) && preg_match('/\A[a-z0-9_-]+\.(png|jpe?g|webp|ico)\z/i', $file) === 1, 404);

        $path = storage_path('app/branding/'.$file);
        abort_unless(is_file($path), 404);

        if ($kind === 'logo' && request()->query('tone') === 'light') {
            $path = LogoOnDark::file($path) ?? $path;
        }

        return response()->file($path, [
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
