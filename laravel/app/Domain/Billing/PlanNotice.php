<?php

namespace App\Domain\Billing;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Entitlements\SubscriptionStatus;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The line at the top of every workspace page while the company's plan is ended, ending or on hold. */
final class PlanNotice
{
    /** Days before the end of a trial from which the owner sees it coming. */
    public const TRIAL_WARNING_DAYS = 3;

    public function __construct(private ProRenewal $renewal, private FreeLimitCountdown $countdown) {}

    /**
     * @param  bool  $canRenew  the person can open Plan & Billing
     * @return ?array{tone: string, title: string, text: string}
     */
    public function current(bool $canRenew): ?array
    {
        $plan = $this->renewal->subscription();
        if ($plan === null) {
            return null;
        }
        $status = SubscriptionStatus::from((string) $plan->status);
        $effective = $status->effective($plan->ends_at, $plan->grace_ends_at);
        $free = BillingCycle::amountFromVersion($plan, (string) $plan->cycle) === 0;
        $ask = $canRenew ? 'Renew it or choose another plan in Plan & Billing.' : 'Please ask the studio owner to renew it.';
        if ($effective === SubscriptionStatus::Suspended) {
            return ['tone' => 'danger', 'title' => 'The plan of this studio is on hold', 'text' => 'You can look at everything, but new work cannot be saved. '
                .($canRenew ? 'Please contact support.' : 'Please ask the studio owner.')];
        }
        // Only a studio without a paid plan can be asked to choose one before old data goes.
        $overLimit = $effective === SubscriptionStatus::Expired || $free ? $this->countdown->current() : null;
        if ($overLimit?->deletes_on !== null && $canRenew) {
            return ['tone' => 'danger', 'title' => 'Old data of this studio will be deleted on '.$overLimit->deletes_on,
                'text' => 'Without a paid plan it keeps more than the Free plan allows: '.$overLimit->data.'. Choose a plan before that day to keep everything.'];
        }
        if ($effective === SubscriptionStatus::Expired) {
            // A free plan is only waiting for its automatic renewal.
            return $free && $status !== SubscriptionStatus::Expired && $status !== SubscriptionStatus::Trial ? null
                : ['tone' => 'danger', 'title' => 'The '.$plan->name.' plan of this studio has ended', 'text' => ($overLimit?->deletes_on === null ? 'Everything saved is safe, but new work cannot be saved. ' : 'New work cannot be saved. ').$this->waiting($plan, $canRenew).$ask];
        }
        if ($overLimit !== null && $canRenew) {
            return ['tone' => 'warning', 'title' => 'This studio keeps more than the Free plan allows', 'text' => ucfirst($overLimit->data).'. Choose a plan in Plan & Billing to go on adding new work.'];
        }
        // What is still running concerns only the person who can pay.
        if (! $canRenew || $free) {
            return null;
        }
        if ($effective === SubscriptionStatus::Grace) {
            return ['tone' => 'warning', 'title' => 'Your '.$plan->name.' plan ended on '.DisplayTime::format($plan->ends_at, 'd M Y'),
                'text' => 'Everything keeps working until '.DisplayTime::format($plan->grace_ends_at, 'd M Y').'. '.$ask];
        }
        if ($effective === SubscriptionStatus::Trial && CarbonImmutable::parse($plan->ends_at, 'UTC')->lessThanOrEqualTo(now()->addDays(self::TRIAL_WARNING_DAYS))) {
            return ['tone' => 'warning', 'title' => 'Your trial of '.$plan->name.' ends on '.DisplayTime::format($plan->ends_at, 'd M Y'), 'text' => 'Choose a plan in Plan & Billing to go on after that.'];
        }

        return null;
    }

    /** Enquiries still come in after the plan has ended. The person who can renew it learns how many are waiting. */
    private function waiting(object $plan, bool $canRenew): string
    {
        $leads = $canRenew ? DB::table('leads')->where('tenant_id', app(TenantContext::class)->id())->where('created_at', '>=', $plan->ends_at)->count() : 0;

        return $leads === 0 ? '' : number_format($leads).' new '.($leads === 1 ? 'lead was' : 'leads were').' saved since '.DisplayTime::format($plan->ends_at, 'd M').' and '.($leads === 1 ? 'waits' : 'wait').' in Leads. ';
    }
}
