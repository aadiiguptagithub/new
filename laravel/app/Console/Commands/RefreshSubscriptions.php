<?php

namespace App\Console\Commands;

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

#[Signature('subscriptions:refresh')]
#[Description('Apply due subscription expiry transitions and renew free plans')]
class RefreshSubscriptions extends Command
{
    public static function due(): Builder
    {
        $now = now();

        $freeVersions = DB::table('plan_versions')
            ->where('monthly_amount_minor', 0)->where('annual_amount_minor', 0)
            ->where(fn (Builder $q) => $q->whereNull('quarterly_amount_minor')->orWhere('quarterly_amount_minor', 0))
            ->where(fn (Builder $q) => $q->whereNull('half_yearly_amount_minor')->orWhere('half_yearly_amount_minor', 0))
            ->select('id');

        return DB::table('tenant_subscriptions')
            ->where(fn (Builder $due) => $due
                ->where(fn (Builder $lapsed) => $lapsed->where('ends_at', '<=', $now)
                    ->where(fn (Builder $rows) => $rows->whereIn('status', ['trial', 'active'])
                        ->orWhere(fn (Builder $grace) => $grace->where('status', 'grace')->where('grace_ends_at', '<=', $now))))
                // Free plans never lapse: they are renewed shortly before their period ends.
                ->orWhere(fn (Builder $free) => $free->whereIn('status', ['active', 'grace', 'expired'])
                    ->where('ends_at', '<=', $now->copy()->addDays(ManageSubscriptions::FREE_RENEW_AHEAD_DAYS))
                    ->whereIn('plan_version_id', $freeVersions)));
    }

    public function handle(ManageSubscriptions $subscriptions): int
    {
        $changed = 0;
        self::due()->select(['id', 'tenant_id'])->chunkById(100, function ($rows) use ($subscriptions, &$changed) {
            foreach ($rows as $row) {
                $changed += (int) $subscriptions->refreshTenant($row->tenant_id);
            }
        });
        $this->info('Subscription transitions applied: '.$changed);

        return self::SUCCESS;
    }
}
