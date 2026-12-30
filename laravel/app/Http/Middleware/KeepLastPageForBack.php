<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Back" after a refused page must lead to the last page the person saw. Laravel remembers the last GET of the
 * session as that page, so a picture, style sheet, script or JSON call made by the page would take its place: a
 * mistyped filter in the address then "went back" to the favicon image. Such requests are marked the way browsers
 * mark a prefetch, which Laravel already leaves out, so they never become the previous page (and no longer make the
 * session row be written for that alone).
 */
class KeepLastPageForBack
{
    /** What a browser loads for a page, as opposed to the page itself (the Sec-Fetch-Dest header). */
    private const PARTS_OF_A_PAGE = ['image', 'style', 'script', 'font', 'audio', 'video', 'track', 'manifest'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $this->isNotAPage($request)) {
            $request->headers->set('Sec-Purpose', 'prefetch');
        }

        return $next($request);
    }

    private function isNotAPage(Request $request): bool
    {
        if (in_array($request->headers->get('Sec-Fetch-Dest'), self::PARTS_OF_A_PAGE, true) || $request->expectsJson()) {
            return true;
        }
        // Browsers that do not send Sec-Fetch-Dest still say what they are loading.
        $accept = (string) $request->headers->get('Accept');

        return str_starts_with($accept, 'image/') || str_starts_with($accept, 'text/css');
    }
}
