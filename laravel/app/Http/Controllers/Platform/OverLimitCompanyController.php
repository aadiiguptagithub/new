<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** One company in the list of those above the Free limit: leave its data alone, or give it more days. */
class OverLimitCompanyController extends Controller
{
    public function __construct(private FreeLimitCountdown $countdown, private RunPlanMutation $mutations, private RecordPlatformAudit $audit) {}

    public function exempt(Request $request, string $company): RedirectResponse
    {
        $data = $this->validated($request, ['exempt' => ['required', 'boolean']]);
        $exempt = (bool) $data['exempt'];
        $tenant = $this->run($request, $company, 'over-limit.exempt', $data, function (Tenant $tenant) use ($exempt): void {
            $this->countdown->exempt((int) $tenant->id, $exempt);
            $this->audit->handle((int) request()->user()->id, $exempt ? 'company.over-limit.kept' : 'company.over-limit.counted', (string) $tenant->public_id, (int) $tenant->id);
        });

        return $this->back($exempt ? 'Nothing of '.$tenant->name.' will be deleted.' : $tenant->name.' is counted again, from the first day.');
    }

    public function extend(Request $request, string $company): RedirectResponse
    {
        $data = $this->validated($request, ['days' => ['required', 'integer', 'between:1,'.FreeLimitRules::MAX_DAYS]]);
        $tenant = $this->run($request, $company, 'over-limit.extend', $data, function (Tenant $tenant) use ($data): void {
            $date = $this->countdown->extend((int) $tenant->id, (int) $data['days']) ?? throw new PlanConflict('No date is running for this company any more. Refresh the page.');
            $this->audit->handle((int) request()->user()->id, 'company.over-limit.extended', (string) $tenant->public_id, (int) $tenant->id, ['days' => (int) $data['days'], 'until' => $date->toDateString()]);
        });

        return $this->back($tenant->name.' has '.$data['days'].' more '.((int) $data['days'] === 1 ? 'day' : 'days').' now.');
    }

    /** @param array<string, list<string>> $rules */
    private function validated(Request $request, array $rules): array
    {
        Gate::authorize('manage', PlatformUser::class);
        if (! FreeLimitRules::available()) {
            throw ValidationException::withMessages(['limit_mode' => FreeLimitRules::NOT_READY]);
        }

        return $request->validate(['request_key' => ['required', 'uuid']] + $rules);
    }

    private function run(Request $request, string $company, string $operation, array $data, \Closure $change): Tenant
    {
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);
        $tenant = Tenant::query()->where('public_id', $company)->firstOrFail();
        $this->mutations->handle($actor, $data['request_key'], $operation, ['company' => $company] + $data, function () use ($change, $tenant): array {
            $change($tenant);

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return $tenant;
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('platform.settings.show', FreeLimitRules::SECTION)->with('status', $message);
    }
}
