<?php

namespace App\Domain\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** One place for how the app talks to Meta: the API version, the connection settings and what an error means. */
final class MetaGraph
{
    public const HOST = 'https://graph.facebook.com/';

    /** Address of a Graph object, for example url('123', 'leads'). */
    public static function url(string ...$path): string
    {
        return self::HOST.config('services.meta.graph_version', 'v25.0').'/'.implode('/', array_map(rawurlencode(...), $path));
    }

    public static function client(string $token, int $timeout = 15): PendingRequest
    {
        return Http::timeout($timeout)->connectTimeout(6)->withoutRedirecting()->withOptions(self::tlsOptions())->withToken($token)->acceptJson();
    }

    /** The next page of a list, or '' at the end. A link to any other host is not followed. */
    public static function nextPage(Response $response): string
    {
        $next = $response->json('paging.next');

        return is_string($next) && str_starts_with($next, self::HOST) ? $next : '';
    }

    /**
     * What went wrong, in words the studio can act on. Meta answers a dead token with HTTP 400 and code 190,
     * so the code counts and not only the HTTP status.
     *
     * @return array{kind: 'token'|'permission'|'busy'|'away'|'other', message: string}
     */
    public static function trouble(Response $response): array
    {
        $code = (int) $response->json('error.code');
        $status = $response->status();
        $kind = match (true) {
            in_array($code, [102, 190], true) || ($status === 401 && $code === 0) => 'token',
            in_array($code, [4, 17, 32, 341, 613], true) || ($code >= 80000 && $code <= 80014) || $status === 429 => 'busy',
            in_array($code, [3, 10], true) || ($code >= 200 && $code <= 299) || ($status === 403 && $code === 0) => 'permission',
            in_array($code, [1, 2], true) || $status >= 500 => 'away',
            default => 'other',
        };
        $said = trim((string) $response->json('error.message'));

        return ['kind' => $kind, 'message' => Str::limit(match ($kind) {
            'token' => 'The Meta access token has expired or was removed. Generate a new one and save it.',
            'permission' => 'Meta refuses access: a permission is missing on the token, the page or in Leads Access Manager.',
            'busy' => 'Meta asked us to slow down for a few minutes.',
            'away' => 'Meta did not answer properly.',
            default => 'Meta refused the request.',
        }.($said !== '' ? ' Meta says: '.$said : ' (HTTP '.$status.')'), 240, '')];
    }

    /** @return array{kind: 'away', message: string} */
    public static function unreachable(ConnectionException $exception): array
    {
        // Only the reason, such as "Could not resolve host": the rest of the text is the address with its numbers.
        self::noteOutage(preg_match('/cURL error \d+: [^(]+/', $exception->getMessage(), $said) === 1 ? trim($said[0]) : 'No answer');

        return ['kind' => 'away', 'message' => 'Meta could not be reached.'];
    }

    /** An outage gets one line in the log every ten minutes, however many requests it stops. Fetching goes on by itself. */
    public static function noteOutage(string $reason): void
    {
        if (Cache::add('meta-outage', 1, 600)) {
            Log::warning('Meta could not be reached. The app tries again by itself.', ['reason' => $reason]);
        }
    }

    /** @return array<string, string> */
    public static function tlsOptions(): array
    {
        $bundle = 'c:/xampp/apache/bin/curl-ca-bundle.crt';

        return ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && is_file($bundle) ? ['verify' => $bundle] : [];
    }
}
