<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Panel;
use App\Http\PanelResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HostBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->path() === 'up' && in_array($request->getHost(), ['127.0.0.1', 'localhost'], true)) {
            if ($request->query('warm') === '1' && app()->isLocal() && function_exists('opcache_compile_file')) {
                $this->warmLocalOpcache();
            }

            return $next($request);
        }
        $area = PanelResolver::area($request);
        if ($area === 'forms') {
            $response = $next($request);
            if (! $request->is('capture/*/forms.js', '*/capture/*/forms.js')) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }
            $origins = $request->attributes->get('widget_origins', []);
            $ancestors = $origins === [] ? "'none'" : implode(' ', $origins);
            $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self' data: https://*.basemaps.cartocdn.com https://server.arcgisonline.com https://tile.openstreetmap.org; frame-src https://www.google.com https://maps.google.com; form-action 'self'; frame-ancestors {$ancestors}; base-uri 'none'; object-src 'none'");
            if ($origins === []) {
                $response->headers->set('X-Frame-Options', 'DENY');
            }
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            // "same-origin", not "no-referrer": with no-referrer a browser posts the hosted enquiry form with
            // "Origin: null", and over plain http it sends no Sec-Fetch-Site either, so the form was refused (403).
            // Other sites still get no referrer.
            $response->headers->set('Referrer-Policy', 'same-origin');
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self)');
            if ($request->isSecure()) {
                $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
            }

            return $response;
        }
        $website = $area === 'website';
        $panel = $website ? null : PanelResolver::forRequest($request);
        $original = config('session');
        $guard = Auth::getDefaultDriver();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        app()->forgetInstance('redirect');
        config(['session.cookie' => $panel?->cookie() ?? 'atelier_website_session', 'session.domain' => null,
            'session.path' => config('tenancy.single_host') && $panel !== null ? PanelResolver::path($request, '/') : '/',
            'session.lifetime' => $panel?->idleTimeoutMinutes() ?? 20, 'session.encrypt' => true,
            'session.secure' => $request->isSecure() || (bool) ($original['secure'] ?? false) || app()->environment('production'),
            'session.lottery' => $panel === Panel::Platform ? [0, 100] : $original['lottery']]);
        if ($panel !== null) {
            Auth::shouldUse($panel->guard());
            View::share('atelierIconSprite', true);
        }
        try {
            $request->attributes->set('_active_http_dispatch', true);
            $response = $next($request);
            if (! $request->is('brand-asset/*', '*/brand-asset/*', 'workspace-brand/*', '*/workspace-brand/*', 'capture/*/forms.js', '*/capture/*/forms.js')) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }
            if ($panel !== null) {
                $response->setVary('X-Panel-Fragment', false);
            }
            $checkout = $request->attributes->get('allow_razorpay_checkout') === true;
            $checkoutScript = $checkout ? ' https://checkout.razorpay.com' : '';
            $checkoutNetwork = $checkout ? ' https://checkout.razorpay.com https://api.razorpay.com' : '';
            $checkoutFrames = $checkout ? "; frame-src{$checkoutNetwork}" : '';
            [$captchaScripts, $captchaFrames] = match ($request->attributes->get('login_captcha_provider')) {
                'google-v2', 'google-v3' => [' https://www.google.com https://www.gstatic.com', ' https://www.google.com https://recaptcha.google.com'],
                'turnstile' => [' https://challenges.cloudflare.com', ' https://challenges.cloudflare.com'],
                default => ['', ''],
            };
            $mapFrames = $panel === Panel::Workspace ? ' https://www.google.com https://maps.google.com' : '';
            $mapImgs = $panel === Panel::Workspace ? ' https://*.basemaps.cartocdn.com https://server.arcgisonline.com https://tile.openstreetmap.org' : '';
            $frameList = trim($captchaFrames.($checkout ? $checkoutNetwork : '').$mapFrames);
            $frames = $frameList !== '' ? "; frame-src {$frameList}" : '';
            $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self'{$checkoutScript}{$captchaScripts}; style-src 'self'; font-src 'self'; img-src 'self' data:{$mapImgs}; connect-src 'self'{$checkoutNetwork}{$captchaScripts}; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'{$frames}");
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            // A form with a mistake goes back to the page it was sent from. Without a referrer the only hint is the
            // last address the session saw, and that can be a photo or a drawer the page loaded afterwards.
            $response->headers->set('Referrer-Policy', 'same-origin');
            $geoPolicy = $panel === Panel::Workspace ? 'geolocation=(self)' : 'geolocation=()';
            // The studio's pages load one into another without a new document, so the first page decides for "Record voice" of a site visit.
            $microphone = $panel === Panel::Workspace ? 'microphone=(self)' : 'microphone=()';
            $response->headers->set('Permissions-Policy', "camera=(), {$microphone}, {$geoPolicy}");
            if ($request->isSecure()) {
                $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
            }

            return $response;
        } finally {
            View::share('atelierIconSprite', false);
            $request->attributes->remove('_active_http_dispatch');
            $request->attributes->remove('platform_settings_all');
            $request->attributes->remove('membership');
            $request->attributes->remove('active_client');
            $request->attributes->remove('active_project');
            config(['session' => $original]);
            Auth::forgetGuards();
            Auth::shouldUse($guard);
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
            app()->forgetInstance('redirect');
        }
    }

    private function warmLocalOpcache(): void
    {
        @set_time_limit(180);
        $this->warmRuntimeBladeViews();

        $directories = [
            app_path(),
            config_path(),
            base_path('routes'),
            base_path('bootstrap/cache'),
            storage_path('framework/views'),
        ];

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = $file->getRealPath();
                if (is_string($path) && (! function_exists('opcache_is_script_cached') || ! opcache_is_script_cached($path))) {
                    @opcache_compile_file($path);
                }
            }
        }
    }

    private function warmRuntimeBladeViews(): void
    {
        $compiler = app('blade.compiler');
        foreach (config('view.paths', []) as $viewRoot) {
            if (! is_string($viewRoot) || ! is_dir($viewRoot)) {
                continue;
            }

            $resolvedRoot = realpath($viewRoot) ?: $viewRoot;
            $prefixLength = strlen($resolvedRoot) + 1;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($resolvedRoot, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $realPath = $file->getRealPath();
                if (! is_string($realPath)) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($realPath, $prefixLength));
                $runtimePath = $resolvedRoot.'/'.$relative;
                if ($compiler->isExpired($runtimePath)) {
                    $compiler->compile($runtimePath);
                }
            }
        }
    }
}
