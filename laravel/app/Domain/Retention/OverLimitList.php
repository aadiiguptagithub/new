<?php

namespace App\Domain\Retention;

use App\Support\DisplayTime;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The companies above the Free limit as SaaS Admin sees them. It is counted live, so it can be read before the rule is switched on. */
class OverLimitList
{
    public function __construct(private FreeLimitExcess $excess, private FreeLimitRules $rules) {}

    /** @return array{companies: LengthAwarePaginator, over: int, counting: int, exempt: int, deleted: int} */
    public function page(Request $request): array
    {
        $over = $this->excess->all();
        /** @var Collection<int, \stdClass> $notices */
        $notices = FreeLimitRules::available()
            ? DB::table(FreeLimitRules::TABLE)->where(fn ($rows) => $rows->where('exempt', true)->orWhereNotNull('started_at')->orWhereNotNull('deleted_at'))->get()->keyBy('tenant_id') : collect();
        $exempt = $notices->filter(fn (object $notice): bool => (bool) $notice->exempt);
        // First whoever loses data next, then the others above the limit, then those that are left alone.
        $ids = collect(array_keys($over))->merge($exempt->keys())->unique()->map(intval(...))
            ->sortBy(fn (int $id): string => ($exempt->has($id) ? '2' : '1').($notices->get($id)->delete_after ?? '9').str_pad((string) $id, 12, '0', STR_PAD_LEFT))->values();
        $perPage = PerPage::resolve(10, $request);
        $page = max(1, (int) $request->integer('page', 1));
        $companies = DB::table('tenants as t')->join('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')->join('plan_versions as v', 'v.id', '=', 's.plan_version_id')
            ->whereIn('t.id', $shown = $ids->forPage($page, $perPage)->all())->get(['t.id', 't.public_id', 't.name', 'v.name as plan', 's.status', 's.ends_at', 'v.monthly_amount_minor', 'v.annual_amount_minor'])->keyBy('id');

        return [
            'companies' => (new LengthAwarePaginator(collect($shown)->map(fn (int $id): ?object => $this->row($companies->get($id), $over[$id] ?? [], $notices->get($id)))->filter()->values(),
                $ids->count(), $perPage, $page, ['path' => $request->url()]))->withQueryString(),
            'over' => count($over),
            'counting' => $notices->filter(fn (object $notice): bool => $notice->delete_after !== null && isset($over[(int) $notice->tenant_id]))->count(),
            'exempt' => $exempt->count(),
            'deleted' => $notices->filter(fn (object $notice): bool => $notice->deleted_at !== null)->count(),
        ];
    }

    private function row(?object $company, array $excess, ?object $notice): ?object
    {
        if ($company === null) {
            return null;
        }
        $free = (int) $company->monthly_amount_minor === 0 && (int) $company->annual_amount_minor === 0;
        [$state, $tone, $note] = match (true) {
            (bool) $notice?->exempt => ['Left alone', 'neutral', 'You decided that nothing of it is deleted.'],
            ! $this->rules->on() => ['Not told', 'neutral', 'The rule is off.'],
            $notice?->started_at === null => ['Starts soon', 'neutral', 'It is found with the next hourly check.'],
            $notice->delete_after === null => ['Reminded', 'warning', 'Since '.DisplayTime::format($notice->started_at, 'd M Y').'. Nothing is deleted.'],
            $notice->told_at === null => ['Not seen yet', 'warning', 'No email was sent and the owner has not signed in. Nothing is deleted before that.'],
            default => ['Counting', 'danger', 'Told on '.DisplayTime::format($notice->told_at, 'd M Y').'.'],
        };

        return (object) [
            'public_id' => $company->public_id, 'name' => $company->name, 'plan' => $company->plan,
            'plan_note' => $free ? 'Free plan' : 'Ended on '.DisplayTime::format($company->ends_at, 'd M Y'),
            'excess' => $excess === [] ? 'Within the Free limit now' : ucfirst(FreeLimitExcess::inWords($excess)),
            'to_delete' => $excess === [] ? null : FreeLimitExcess::toDelete($excess),
            'exempt' => (bool) $notice?->exempt, 'state' => $state, 'tone' => $tone, 'note' => $note,
            'date' => $notice?->delete_after === null || $notice->exempt ? null : DisplayTime::format($notice->delete_after, 'd M Y'),
        ];
    }
}
