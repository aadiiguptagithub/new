<?php

namespace App\Console\Commands;

use App\Domain\Entitlements\BillingCycle;
use App\Domain\Platform\Actions\SaasEmails;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('renewals:refresh')]
#[Description('Build platform work items for current trial and renewal deadlines')]
class RefreshRenewalWork extends Command
{
    /** How long a company whose plan or trial has ended stays on the renewals list, so it can still be won back. */
    public const KEEP_ENDED_DAYS = 90;

    public function handle(SaasEmails $emails): int
    {
        $created = 0;
        $threshold = now()->addDays(14);
        // A free plan renews itself and has nothing to collect, so it never becomes renewal work.
        $paid = BillingCycle::sqlAmountCase('s', 'v').' > 0';
        DB::table('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->where('t.status', 'active')->whereIn('s.status', ['trial', 'active', 'grace'])->where('s.ends_at', '<=', $threshold)
            ->where(fn ($due) => $due->where('s.status', 'trial')->orWhereRaw($paid))
            ->select(['s.id', 's.tenant_id', 's.ends_at', 's.status'])->chunkById(100, function ($rows) use (&$created) {
                $values = $rows->map(fn ($row) => ['tenant_id' => $row->tenant_id, 'subscription_id' => $row->id,
                    'due_at' => $row->ends_at, 'kind' => $row->status === 'trial' ? 'trial-end' : 'renewal', 'created_at' => now()])->all();
                $created += DB::table('renewal_work')->insertOrIgnore($values);
            }, 's.id', 'id');

        $current = function ($query) use ($paid): void {
            $query->selectRaw('1')->from('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
                ->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
                ->whereColumn('s.id', 'renewal_work.subscription_id')->whereColumn('s.tenant_id', 'renewal_work.tenant_id')
                ->whereColumn('s.ends_at', 'renewal_work.due_at')->where('t.status', 'active')
                ->where(fn ($query) => $query->where(fn ($trial) => $trial->where('renewal_work.kind', 'trial-end')->where('s.status', 'trial'))
                    ->orWhere(fn ($renewal) => $renewal->where('renewal_work.kind', 'renewal')->whereIn('s.status', ['active', 'grace'])->whereRaw($paid))
                    ->orWhere(fn ($ended) => $ended->where('s.status', 'expired')->where('s.ends_at', '>', now()->subDays(self::KEEP_ENDED_DAYS))));
        };
        $resolved = DB::table('renewal_work')->whereNull('resolved_at')->whereNotExists($current)->update(['resolved_at' => now()]);

        DB::table('renewal_work')->whereNotNull('resolved_at')->whereExists($current)->update(['resolved_at' => null]);

        $now = CarbonImmutable::now('UTC');
        DB::table('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->where('t.status', 'active')->where('s.status', 'active')->where('s.ends_at', '>', $now)->where('s.ends_at', '<=', $now->addDays(7))
            ->whereRaw(BillingCycle::sqlAmountCase('s', 'v').' > 0')
            ->select(['s.id', 's.tenant_id', 's.public_id', 's.ends_at'])->chunkById(100, function ($rows) use ($emails) {
                foreach ($rows as $row) {
                    $emails->enqueue((int) $row->tenant_id, 'subscription-renewal', $row->public_id.':'.CarbonImmutable::parse($row->ends_at, 'UTC')->getTimestamp(),
                        ['ends_at' => $row->ends_at, 'renewal_date' => DisplayTime::format($row->ends_at, 'd F Y')]);
                }
            }, 's.id', 'id');

        $this->tellOwners($emails, $now);

        $this->info("Renewal work created: {$created}. Resolved: {$resolved}.");

        return self::SUCCESS;
    }

    /** One email when a trial is about to end, when a paid plan runs on its extra days, and when the plan is over. */
    private function tellOwners(SaasEmails $emails, CarbonImmutable $now): void
    {
        $paid = BillingCycle::sqlAmountCase('s', 'v').' > 0';
        $recent = $now->subDays(3);
        $moments = [
            'trial-ending' => fn ($due) => $due->where('s.status', 'trial')->where('s.ends_at', '>', $now)->where('s.ends_at', '<=', $now->addDays(3)),
            'plan-grace' => fn ($due) => $due->whereIn('s.status', ['active', 'grace'])->where('s.ends_at', '<=', $now)->where('s.ends_at', '>', $recent)
                ->where('s.grace_ends_at', '>', $now)->whereRaw($paid),
            // An older end than three days is history: nobody is written to about it.
            'plan-ended' => fn ($due) => $due->whereRaw($paid)->where(fn ($over) => $over
                ->where(fn ($trial) => $trial->whereIn('s.status', ['trial', 'expired'])->where('s.ends_at', '<=', $now)->where('s.ends_at', '>', $recent))
                ->orWhere(fn ($plan) => $plan->whereIn('s.status', ['active', 'grace', 'expired'])->where('s.grace_ends_at', '<=', $now)->where('s.grace_ends_at', '>', $recent))),
        ];
        foreach ($moments as $template => $due) {
            DB::table('tenant_subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
                ->where('t.status', 'active')->where($due)
                ->select(['s.id', 's.tenant_id', 's.public_id', 's.ends_at', 's.grace_ends_at', 'v.name'])
                ->chunkById(100, function ($rows) use ($emails, $template): void {
                    foreach ($rows as $row) {
                        $emails->enqueue((int) $row->tenant_id, $template, $row->public_id.':'.CarbonImmutable::parse($row->ends_at, 'UTC')->getTimestamp(), [
                            'ends_at' => $row->ends_at, 'plan' => (string) $row->name, 'date' => DisplayTime::format($row->ends_at, 'd F Y'),
                        ] + ($template === 'plan-grace' ? ['until' => DisplayTime::format($row->grace_ends_at, 'd F Y')] : []));
                    }
                }, 's.id', 'id');
        }
    }
}
