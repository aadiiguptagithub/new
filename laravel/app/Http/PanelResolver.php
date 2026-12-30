<?php

namespace App\Http;

use App\Domain\Identity\Panel;
use Illuminate\Http\Request;

class PanelResolver
{
    public static function forRequest(Request $request): Panel
    {
        return match (self::area($request)) {
            'platform' => Panel::Platform,
            'workspace' => Panel::Workspace,
            default => abort(404),
        };
    }

    public static function area(Request $request): string
    {
        $host = config('tenancy.single_host');
        if (is_string($host) && $host !== '') {
            abort_unless($request->getHost() === $host, 404);
            $segment = explode('/', $request->decodedPath())[0];

            return match ($segment) {
                'app' => 'workspace',
                'saas-admin' => 'platform',
                'forms' => 'forms',
                default => 'website',
            };
        }

        return match ($request->getHost()) {
            config('tenancy.platform_host') => 'platform',
            config('tenancy.workspace_host') => 'workspace',
            config('tenancy.forms_host') => 'forms',
            config('tenancy.website_host') => 'website',
            default => abort(404),
        };
    }

    public static function path(Request $request, string $path): string
    {
        if (! config('tenancy.single_host')) {
            return $path;
        }

        return '/'.(self::forRequest($request) === Panel::Platform ? 'saas-admin' : 'app').($path === '/' ? '' : $path);
    }
}
