<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Dashboard\DashboardAccess;
use App\Domain\Dashboard\DashboardPage;
use App\Domain\Dashboard\DashboardPeriod;
use App\Domain\Dashboard\DashboardTeam;
use App\Domain\Identity\Permission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The choices in the header of the dashboard. Its popups are asked for with the same ones. */
class DashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(Permission::ReadWorkspace->value);
    }

    /** @return array<string, list<ValidationRule|string|object>> */
    public function rules(): array
    {
        return [
            'view' => ['nullable', Rule::in(array_keys(DashboardAccess::VIEWS))],
            'period' => ['nullable', Rule::in(array_keys(DashboardPeriod::OPTIONS))],
            'member' => ['nullable', 'ulid'],
            'role' => ['prohibited'],
            'tenant_id' => ['prohibited'],
        ];
    }

    public function page(SiteVisitWorkflow $visits, DashboardTeam $team): DashboardPage
    {
        $access = DashboardAccess::of($this->attributes->get('membership'), (int) $this->user()->id, $visits);

        return DashboardPage::open($access, $team, $this->safe(['view', 'period', 'member']));
    }
}
