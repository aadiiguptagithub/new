<?php

namespace App\Domain\Ai;

use App\Domain\Entitlements\PlanExtras;
use App\Domain\Identity\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How many requests a day one studio, and one person in it, may send to the AI. All ways to the AI count together:
 * questions, form fills, voice notes and voice commands.
 *
 * With the app's shared key the plan decides, also a free or trial plan, because the owner of the app pays for it.
 * A plan without a number, and a studio with its own key, have the standard limit.
 */
final class AiBudget
{
    /** One person's share of the standard limit, so nobody can use up the whole team's day. Somebody who works alone has all of it. */
    public const MEMBER_DAILY_REQUESTS = 200;

    private const DAY = 86400;

    public function __construct(private AiConnectionStore $connections) {}

    /**
     * Counts this request, or says why it may not go.
     *
     * @param  array{source?: string}  $runtime  the connection that will be used
     */
    public function refusal(int $tenantId, int $userId, array $runtime): ?string
    {
        $planLimit = ($runtime['source'] ?? '') === 'platform_shared' ? $this->planLimit($tenantId) : null;
        $limit = $planLimit ?? AiCompanyControl::DAILY_REQUESTS;
        $studio = AiCompanyControl::dayKey($tenantId);
        $own = 'atelier:'.config('app.env').':ai-member-day:'.$tenantId.':'.$userId;

        if ($planLimit === 0) {
            return 'Your plan does not include the app\'s shared AI. '.$this->wayOut();
        }
        if (RateLimiter::tooManyAttempts($studio, $limit)) {
            return $planLimit === null
                ? 'This workspace has used today\'s AI assistant allowance. It resets within 24 hours.'
                : 'Your plan includes '.number_format($limit).($limit === 1 ? ' AI question' : ' AI questions').' a day, and today\'s are used up. They come back within 24 hours. '.$this->wayOut();
        }
        if (RateLimiter::tooManyAttempts($own, self::share($limit))
            && DB::table('memberships')->where('tenant_id', $tenantId)->where('status', 'active')->where('user_id', '<>', $userId)->exists()) {
            return 'You have used your share of today\'s AI assistant allowance. The rest is kept for your team. It resets within 24 hours.';
        }
        RateLimiter::hit($studio, self::DAY);
        RateLimiter::hit($own, self::DAY);

        return null;
    }

    /** Requests a day this studio has now. */
    public function limit(int $tenantId): int
    {
        return ($this->connections->usesOwnKey($tenantId) ? null : $this->planLimit($tenantId)) ?? AiCompanyControl::DAILY_REQUESTS;
    }

    /** The number the SaaS Admin set on the plan of this studio; null when there is none. It counts whatever the state of the subscription is. */
    public function planLimit(int $tenantId): ?int
    {
        $version = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->orderByDesc('id')->value('plan_version_id');

        return $version === null ? null : PlanExtras::aiPerDay((int) $version);
    }

    /** What a plan says about the shared AI. */
    public static function label(?int $perDay): string
    {
        return match (true) {
            $perDay === null => 'Standard, up to '.number_format(AiCompanyControl::DAILY_REQUESTS).' a day',
            $perDay === 0 => 'Not included',
            default => 'Up to '.number_format($perDay).' a day',
        };
    }

    /** Half of the day, as with the standard limit. */
    private static function share(int $limit): int
    {
        return $limit === AiCompanyControl::DAILY_REQUESTS ? self::MEMBER_DAILY_REQUESTS : max(1, (int) ceil($limit / 2));
    }

    private function wayOut(): string
    {
        return Gate::allows(Permission::ManageCompany->value)
            ? 'For more, save your own AI key in Settings → AI Connect or choose a bigger plan.'
            : 'For more, ask the studio owner.';
    }
}
