<?php

namespace App\Http\Middleware;

use App\Domain\Integrations\MetaAutoSync;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets any visit bring new Meta leads in on a server without a cron job, once the visitor has their page. */
final class LookForMetaLeads
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        MetaAutoSync::fromVisit($request);
    }
}
