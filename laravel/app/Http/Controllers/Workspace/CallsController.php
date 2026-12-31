<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\WorkScheduleClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CallsController extends Controller
{
    private const FILTERS = ['all', 'missed', 'incoming', 'outgoing', 'manual'];

    public function __invoke(Request $request): View
    {
        $membership = $request->attributes->get('membership');
        abort_unless($membership !== null && Permission::EditLeads->allowedForMembership($membership), 403);

        $tenantId = app(TenantContext::class)->id();
        $userId = (int) $request->user()->id;
        $membershipId = (int) ($membership->membership_id ?? $membership->id ?? 0);
        $canViewAll = Permission::ViewAllLeads->allowedForMembership($membership);

        $filter = strtolower(trim((string) $request->query('filter', 'all')));
        if (! in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }

        $rawDate = trim((string) $request->query('date', ''));
        $selectedDate = null;
        $utcStart = null;
        $utcEnd = null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) === 1) {
            try {
                $parsed = CarbonImmutable::createFromFormat('Y-m-d', $rawDate, WorkScheduleClock::TIMEZONE);
                if ($parsed !== false && $parsed->format('Y-m-d') === $rawDate) {
                    $selectedDate = $rawDate;
                    $utcStart = $parsed->startOfDay()->utc()->toDateTimeString();
                    $utcEnd = $parsed->endOfDay()->utc()->toDateTimeString();
                }
            } catch (\Throwable) {
                $selectedDate = null;
            }
        }

        // Missed count strictly from synced calls matching the same visibility & ambiguous-user rules.
        $missedQuery = $this->syncedBaseQuery($tenantId, $membershipId, $userId, $canViewAll)
            ->where('cl.direction', 'missed');
        if ($utcStart !== null && $utcEnd !== null) {
            $missedQuery->whereBetween('cl.started_at', [$utcStart, $utcEnd]);
        }
        $missedCount = (int) $missedQuery->count();

        $manualQuery = $this->manualBaseQuery($tenantId, $membershipId, $canViewAll)
            ->selectRaw(
                "'manual' as source_kind, 1 as source_rank, la.id as row_id, la.created_at as event_at, ".
                'l.public_id as lead_public_id, l.url_reference as lead_url_reference, l.name as lead_name, '.
                'l.phone as phone, NULL as direction, 0 as duration_sec, NULL as sim_slot, '.
                "'matched' as match_status, la.body as body, la.details as details, u.name as actor_name"
            );

        $syncedQuery = $this->syncedBaseQuery($tenantId, $membershipId, $userId, $canViewAll)
            ->selectRaw(
                "'synced' as source_kind, 0 as source_rank, cl.id as row_id, cl.started_at as event_at, ".
                'l.public_id as lead_public_id, l.url_reference as lead_url_reference, l.name as lead_name, '.
                'cl.phone_raw as phone, cl.direction as direction, cl.duration_sec as duration_sec, cl.sim_slot as sim_slot, '.
                'cl.match_status as match_status, NULL as body, NULL as details, u.name as actor_name'
            );

        if ($utcStart !== null && $utcEnd !== null) {
            $manualQuery->whereBetween('la.created_at', [$utcStart, $utcEnd]);
            $syncedQuery->whereBetween('cl.started_at', [$utcStart, $utcEnd]);
        }

        $union = match ($filter) {
            'manual' => $manualQuery,
            'missed' => $syncedQuery->where('cl.direction', 'missed'),
            'incoming' => $syncedQuery->where('cl.direction', 'incoming'),
            'outgoing' => $syncedQuery->where('cl.direction', 'outgoing'),
            default => $syncedQuery->unionAll($manualQuery),
        };

        $calls = DB::query()
            ->fromSub($union, 'calls_feed')
            ->orderByDesc('event_at')
            ->orderBy('source_rank')
            ->orderByDesc('row_id')
            ->paginate(20)
            ->withQueryString();

        return view('workspace.calls.index', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'calls' => $calls,
            'filter' => $filter,
            'selectedDate' => $selectedDate,
            'missedCount' => $missedCount,
            'canViewAll' => $canViewAll,
        ]);
    }

    private function manualBaseQuery(int $tenantId, int $membershipId, bool $canViewAll): Builder
    {
        return DB::table('lead_activity as la')
            ->join('leads as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'la.tenant_id')
                    ->on('l.id', '=', 'la.lead_id');
            })
            ->leftJoin('users as u', 'u.id', '=', 'la.user_id')
            ->where('la.tenant_id', $tenantId)
            ->where('la.kind', 'lead.call')
            ->when(! $canViewAll, fn (Builder $q) => $q->where('l.assignee_id', $membershipId));
    }

    private function syncedBaseQuery(int $tenantId, int $membershipId, int $userId, bool $canViewAll): Builder
    {
        return DB::table('call_logs as cl')
            ->leftJoin('leads as l', function ($join): void {
                $join->on('l.tenant_id', '=', 'cl.tenant_id')
                    ->on('l.id', '=', 'cl.lead_id');
            })
            ->leftJoin('users as u', 'u.id', '=', 'cl.user_id')
            ->where('cl.tenant_id', $tenantId)
            ->where(function (Builder $q) use ($membershipId, $userId, $canViewAll): void {
                if ($canViewAll) {
                    $q->whereNotNull('cl.lead_id')
                        ->orWhere(function (Builder $amb) use ($userId): void {
                            $amb->whereNull('cl.lead_id')->where('cl.user_id', $userId);
                        });
                } else {
                    $q->where(function (Builder $owned) use ($membershipId): void {
                        $owned->whereNotNull('cl.lead_id')->where('l.assignee_id', $membershipId);
                    })->orWhere(function (Builder $amb) use ($userId): void {
                        $amb->whereNull('cl.lead_id')->where('cl.user_id', $userId);
                    });
                }
            });
    }
}
