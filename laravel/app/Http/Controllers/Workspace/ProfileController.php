<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public const BUSINESS_TYPES = [
        'Interior Design Studio' => 'Interior Design Studio',
        'Turnkey Interior Contractor' => 'Turnkey Interior Contractor',
        'Architecture & Interiors' => 'Architecture & Interiors',
        'Modular Kitchen & Furniture' => 'Modular Kitchen & Furniture',
        'Commercial Fit-out' => 'Commercial Fit-out',
    ];

    /** The business types SaaS Admin can give a company (components/company-fields.blade.php). */
    private const PLATFORM_BUSINESS_TYPES = [
        'interior-design' => 'Interior design studio',
        'architect' => 'Architect',
        'contractor' => 'Contractor',
        'construction' => 'Construction company',
        'other' => 'Other',
    ];

    public function show(Request $request, TenantContext $context): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenant = Tenant::query()->findOrFail($context->id());

        $fields = [
            $tenant->name,
            $tenant->contact_name,
            $tenant->phone,
            $tenant->city,
            $tenant->business_type,
            $tenant->business_address,
            $tenant->gstin,
            $tenant->registration_reference,
            $tenant->onboarding_notes,
        ];
        $filled = count(array_filter($fields, fn ($v) => is_string($v) && trim($v) !== ''));
        $completeness = (int) round(($filled / count($fields)) * 100);

        $query = $request->validate([
            'plan' => ['nullable', 'ulid'],
            'welcome' => ['nullable', 'boolean'],
        ]);
        $pendingPlan = ! empty($query['plan'])
            ? PlanVersion::query()->where('public_id', $query['plan'])->first()
            : null;

        return view('workspace.profile', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'tenant' => $tenant,
            'businessTypes' => $this->businessTypesFor((string) $tenant->business_type),
            'completeness' => $completeness,
            'welcome' => (bool) ($query['welcome'] ?? false),
            'pendingPlan' => $pendingPlan,
        ]);
    }

    /**
     * The choices of the Business type field. A type this page does not list itself (one picked in SaaS Admin)
     * stays in the list and selected: otherwise the field looks empty and the next save erases the type.
     *
     * @return array<string, string>
     */
    private function businessTypesFor(string $stored): array
    {
        $stored = trim($stored);

        return $stored === '' || isset(self::BUSINESS_TYPES[$stored])
            ? self::BUSINESS_TYPES
            : [$stored => self::PLATFORM_BUSINESS_TYPES[$stored] ?? $stored] + self::BUSINESS_TYPES;
    }

    public function update(Request $request, TenantContext $context): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();

        $data = $request->validate([
            'revision' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:120'],
            'contact_name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'regex:/\A\+?[0-9 ()-]{7,24}\z/'],
            'city' => ['nullable', 'string', 'max:80'],
            'business_type' => ['nullable', 'string', 'max:80'],
            'business_address' => ['nullable', 'string', 'max:320'],
            'gstin' => ['nullable', 'string', 'max:32'],
            'registration_reference' => ['nullable', 'string', 'max:80'],
            'onboarding_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $incomingRevision = isset($data['revision']) ? (int) $data['revision'] : null;
        unset($data['revision']);

        DB::transaction(function () use ($request, $tenantId, $data, $incomingRevision): void {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenantId);
            Gate::forUser($request->user())->authorize(Permission::ManageCompany->value);
            if ($incomingRevision !== null && (int) $tenant->revision !== $incomingRevision) {
                throw new PlanConflict('Company profile changed. Reload before saving.');
            }
            $tenant->forceFill($data + ['revision' => ((int) $tenant->revision) + 1])->save();

            $membership = $request->attributes->get('membership');
            if (($membership->role ?? null) === 'owner') {
                $request->user()->forceFill(['name' => trim($data['contact_name'])])->save();
            }
        }, 3);

        return redirect()
            ->route('workspace.profile.show')
            ->with('status', 'Company profile saved.');
    }
}
