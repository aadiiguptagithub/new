<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Http\Controllers\Controller;
use App\Support\PerPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Enquiries from the public website's contact and quote forms. */
class WebsiteLeadController extends Controller
{
    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'closed' => 'Closed'];

    public function index(Request $request): View
    {
        Gate::authorize('manage', PlatformUser::class);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'in:new,contacted,closed'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
            'per_page' => PerPage::VALIDATION_RULE,
        ]);

        $leads = DB::table('website_leads')
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(trim((string) ($filters['q'] ?? '')), function ($query, $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(fn ($sub) => $sub->where('name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('email', 'like', $like));
            })
            ->orderByDesc('id')
            ->paginate(PerPage::resolve(25, $request))
            ->appends($filters);

        $summary = DB::table('website_leads')
            ->selectRaw('count(*) as total')
            ->selectRaw("sum(status = 'new') as fresh")
            ->selectRaw("sum(status = 'contacted') as contacted")
            ->selectRaw('sum(created_at >= ?) as recent', [now()->subDays(7)])
            ->first();

        return view('platform.website-leads.index', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'leads' => $leads,
            'filters' => $filters,
            'statuses' => self::STATUSES,
            'kpis' => [
                'total' => (int) ($summary->total ?? 0),
                'new' => (int) ($summary->fresh ?? 0),
                'contacted' => (int) ($summary->contacted ?? 0),
                'recent' => (int) ($summary->recent ?? 0),
            ],
        ]);
    }

    public function update(Request $request, string $lead, RecordPlatformAudit $audit): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $data = $request->validate([
            'status' => ['required', 'in:new,contacted,closed'],
            // The list the admin was looking at, so saving a status returns to the same place.
            'return_q' => ['nullable', 'string', 'max:80'],
            'return_status' => ['nullable', 'in:new,contacted,closed'],
            'return_page' => ['nullable', 'integer', 'between:1,10000'],
        ]);

        $row = DB::table('website_leads')->where('public_id', $lead)->first(['id', 'status']);
        abort_if($row === null, 404);
        if ($row->status !== $data['status']) {
            DB::table('website_leads')->where('id', $row->id)->update(['status' => $data['status'], 'updated_at' => now()]);
            $audit->handle($request->user()?->getAuthIdentifier(), 'website-lead.status', $lead, null, ['from' => $row->status, 'to' => $data['status']]);
        }

        $list = array_filter([
            'q' => $data['return_q'] ?? null,
            'status' => $data['return_status'] ?? null,
            'page' => $data['return_page'] ?? null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        return redirect()->route('platform.website-leads.index', $list)->with('status', 'Lead marked as '.strtolower(self::STATUSES[$data['status']]).'.');
    }
}
