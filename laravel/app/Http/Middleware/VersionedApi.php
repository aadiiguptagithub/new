<?php

namespace App\Http\Middleware;

use App\Http\PanelResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class VersionedApi
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::matches($request)) {
            return $next($request);
        }
        // Versioned routes always speak JSON, while existing web routes retain
        // their HTML/redirect behavior and the same session authentication.
        $request->headers->set('Accept', 'application/json');
        if (in_array(PanelResolver::area($request), ['workspace', 'platform'], true)) {
            $body = $request->getContent();
            if (strlen($body) > 1048576) {
                return self::response(new JsonResponse(['message' => 'Request body exceeds 1 MiB.', 'code' => 'PAYLOAD_TOO_LARGE'], 413));
            }
            if ($body !== '' && ! in_array(strtolower(explode(';', $request->header('Content-Type', ''))[0]), ['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
                return self::response(new JsonResponse(['message' => 'Use JSON or form data.', 'code' => 'UNSUPPORTED_MEDIA_TYPE'], 415));
            }
            // Webhook controllers verify the unchanged raw bytes/signature first.
            if ($request->isJson() && $body !== '' && ! $request->is('api/v1/billing/webhooks/razorpay', 'saas-admin/api/v1/billing/webhooks/razorpay')) {
                try {
                    $decoded = json_decode($body, flags: JSON_THROW_ON_ERROR, depth: 64);
                    // Laravel's JSON request helpers and existing empty action
                    // clients encode no fields as []; preserve that empty input.
                    if (! is_object($decoded) && $decoded !== []) {
                        throw new JsonException;
                    }
                } catch (JsonException) {
                    return self::response(new JsonResponse(['message' => 'Use a valid JSON object.', 'code' => 'INVALID_JSON'], 400));
                }
            }
            Validator::make($request->query(), ['page' => ['sometimes', 'integer', 'between:1,10000'], 'per_page' => ['sometimes', 'integer', 'between:1,100'], 'tenant_id' => ['prohibited']])->validate();
        }

        return self::response($next($request));
    }

    public static function response(Response $response): Response
    {
        $response->headers->set('X-API-Version', '1');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $status = $response->getStatusCode();
        if ($status < 400) {
            return $response;
        }
        $data = json_decode($response->getContent() ?: '{}', true);
        $code = match ($status) {
            400 => 'BAD_REQUEST', 401 => 'UNAUTHENTICATED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND', 405 => 'METHOD_NOT_ALLOWED',
            409 => 'CONFLICT', 413 => 'PAYLOAD_TOO_LARGE', 415 => 'UNSUPPORTED_MEDIA_TYPE', 419 => 'CSRF_MISMATCH', 422 => 'VALIDATION_FAILED', 429 => 'RATE_LIMITED',
            default => $status >= 500 ? 'SERVER_ERROR' : 'HTTP_ERROR',
        };
        $message = match (true) {
            $status >= 500 => 'An unexpected error occurred.',
            $status === 404 => 'Resource not found.',
            default => is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : (Response::$statusTexts[$status] ?? 'Request failed.'),
        };
        $existing = is_array($data) ? ($data['code'] ?? null) : null;
        $body = ['message' => $message, 'code' => $status < 500 && is_string($existing) && preg_match('/\A[A-Z][A-Z0-9_]{0,63}\z/', $existing) ? $existing : $code];
        if ($status === 422 && is_array($data) && is_array($data['errors'] ?? null)) {
            $body['errors'] = $data['errors'];
        }
        if ($response instanceof JsonResponse) {
            $response->setData($body);
        } else {
            $response->setContent(json_encode($body, JSON_THROW_ON_ERROR));
            $response->headers->set('Content-Type', 'application/json');
        }

        return $response;
    }

    public static function matches(Request $request): bool
    {
        return $request->is('api/v1/*') || (config('tenancy.single_host') && $request->is('app/api/v1/*', 'saas-admin/api/v1/*'));
    }
}
