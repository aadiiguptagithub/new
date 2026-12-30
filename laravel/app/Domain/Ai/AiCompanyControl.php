<?php

namespace App\Domain\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What the SaaS admin decides about the AI of one company, and how much that company used it.
 *
 * The switch is a row of its own in ai_connections, so the company's own connection and key stay as they are.
 * The month's counters are one small row per company and month.
 */
final class AiCompanyControl
{
    /** AI requests one workspace may make per day, across all of its users, when its plan says nothing else (see AiBudget). */
    public const DAILY_REQUESTS = 400;

    public const SWITCHED_OFF = 'AI is switched off for this studio by the app\'s support team. Everything else keeps working. Please contact support to switch it on again.';

    /** On unless the SaaS admin switched it off. */
    public function enabled(int $tenantId): bool
    {
        $on = DB::table('ai_connections')->where('scope_key', self::scopeKey($tenantId))->value('enabled');

        return $on === null || (bool) $on;
    }

    /** The caller checks the right of the SaaS admin and writes the audit record. */
    public function set(int $tenantId, bool $on): void
    {
        $now = now();
        DB::table('ai_connections')->upsert([
            'scope_key' => self::scopeKey($tenantId), 'scope_type' => 'control', 'tenant_id' => $tenantId, 'enabled' => $on,
            'share_with_workspaces' => false, 'provider' => 'none', 'base_url' => '', 'model' => '', 'created_at' => $now, 'updated_at' => $now,
        ], ['scope_key'], ['enabled', 'updated_at']);
        Cache::forget('ai_status_badge:tenant:'.$tenantId);
    }

    /**
     * What this company used of the AI in the current month (Indian time).
     *
     * requests: questions, form fills, voice notes and voice commands sent to the AI. tokens: what the AI providers
     * reported for them; null when none of them reported anything. No provider reports a price, so there is no cost.
     *
     * @return array{month: string, requests: int, tokens: int|null, today: int, daily_limit: int}
     */
    public function usage(int $tenantId): array
    {
        $month = self::month();
        $stored = DB::table('idempotency_keys')->where('scope', self::usageScope($tenantId, $month))->where('operation', 'ai-usage')->value('response');
        $counts = is_string($stored) ? (json_decode($stored, true) ?: []) : [];
        $tokens = (int) ($counts['tokens'] ?? 0);
        $limit = app(AiBudget::class)->limit($tenantId);

        return [
            'month' => $month,
            'requests' => (int) ($counts['requests'] ?? 0),
            'tokens' => $tokens > 0 ? $tokens : null,
            'today' => min($limit, (int) RateLimiter::attempts(self::dayKey($tenantId))),
            'daily_limit' => $limit,
        ];
    }

    /** Adds to this month's counters: one statement, so requests at the same moment all count. */
    public function count(int $tenantId, int $requests, int $tokens = 0): void
    {
        if ($tenantId <= 0 || ($requests <= 0 && $tokens <= 0)) {
            return;
        }
        $month = self::month();
        $scope = self::usageScope($tenantId, $month);
        $hash = hash('sha256', $scope);
        DB::statement(
            'INSERT INTO idempotency_keys (scope, operation, key_hash, payload_hash, response, status_code, created_at, expires_at) VALUES (?, ?, ?, ?, ?, 200, ?, ?) '
            ."ON DUPLICATE KEY UPDATE response = JSON_SET(response, '$.requests', CAST(JSON_EXTRACT(response, '$.requests') AS UNSIGNED) + ?, '$.tokens', CAST(JSON_EXTRACT(response, '$.tokens') AS UNSIGNED) + ?)",
            [$scope, 'ai-usage', $hash, $hash, json_encode(['requests' => $requests, 'tokens' => $tokens], JSON_THROW_ON_ERROR), now(), now()->addMonths(13), $requests, $tokens],
        );
    }

    /** The counter behind the daily limit of a workspace. */
    public static function dayKey(int $tenantId): string
    {
        return 'atelier:'.config('app.env').':ai-workspace-day:'.$tenantId;
    }

    public static function scopeKey(int $tenantId): string
    {
        return 'control:tenant:'.$tenantId;
    }

    private static function usageScope(int $tenantId, string $month): string
    {
        return 'ai-usage:tenant:'.$tenantId.':'.$month;
    }

    private static function month(): string
    {
        return CarbonImmutable::now('Asia/Kolkata')->format('Y-m');
    }
}
