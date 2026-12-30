<?php

namespace App\Support;

use Illuminate\Http\Request;

final class PerPage
{
    public const OPTIONS = [10, 20, 25, 50, 100];

    public const ALL_LIMIT = 100;

    public const VALIDATION_RULE = ['nullable', 'regex:/\A(?:all|[1-9][0-9]?|100)\z/i'];

    public static function isAll(?Request $request = null, string $param = 'per_page'): bool
    {
        $req = $request ?? (app()->bound('request') ? request() : null);
        $isLeadAjax = $req !== null && $req->headers->has('X-Lead-Table-Ajax');
        if ($req === null || (! $isLeadAjax && $req->expectsJson()) || $req->routeIs('*.api.*')) {
            return false;
        }

        $raw = $req->query($param);

        return is_string($raw) && strtolower(trim($raw)) === 'all';
    }

    public static function resolve(int $default = 25, ?Request $request = null, string $param = 'per_page'): int
    {
        $req = $request ?? (app()->bound('request') ? request() : null);
        $isLeadAjax = $req !== null && $req->headers->has('X-Lead-Table-Ajax');
        if ($req === null || (! $isLeadAjax && $req->expectsJson()) || $req->routeIs('*.api.*')) {
            return $default;
        }

        $raw = $req->query($param);
        if ($raw === null && $param !== 'per_page') {
            return $default;
        }

        if (is_string($raw) && strtolower(trim($raw)) === 'all') {
            return self::ALL_LIMIT;
        }

        $requested = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($requested) && in_array($requested, self::OPTIONS, true) ? $requested : $default;
    }
}
