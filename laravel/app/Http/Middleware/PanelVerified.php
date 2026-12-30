<?php

namespace App\Http\Middleware;

use App\Http\PanelResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PanelVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()->hasVerifiedEmail()) {
            return $request->expectsJson() ? response()->json(['message' => 'Email verification required.'], 403) : redirect(PanelResolver::path($request, '/verify-email'));
        }

        return $next($request);
    }
}
