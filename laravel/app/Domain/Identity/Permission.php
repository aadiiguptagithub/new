<?php

namespace App\Domain\Identity;

enum Permission: string
{
    case ManageCompany = 'company.manage';
    case ManageTeam = 'team.manage';
    case EditBoq = 'boq.edit';
    case ViewBoq = 'boq.view';
    case LeadBoq = 'boq.lead';
    case FinalizeQuotation = 'quotation.finalize';
    case EditLeads = 'leads.edit';
    case EditSiteVisits = 'site_visits.edit';
    case AssignSiteVisits = 'site_visits.assign';
    case ReviewSiteVisits = 'site_visits.review';
    case ViewAllLeads = 'leads.view_all';
    case ExportLeads = 'leads.export';
    case DeleteLeads = 'leads.delete';
    case ReadWorkspace = 'workspace.read';
    case ManageFinance = 'finance.manage';
    case ManageSupport = 'support.manage';

    /** @return array<string, array{label: string, description: string}> */
    public static function workspaceCatalog(): array
    {
        return [
            self::EditSiteVisits->value => [
                'label' => 'Execute assigned site visits',
                'description' => 'Confirm, reschedule, start/reach/submit with GPS, and fill Site Visit questionnaires, remarks & files for assigned visits only. No Leads or BOQ access.',
            ],
            self::AssignSiteVisits->value => [
                'label' => 'Assign & manage site visits',
                'description' => 'View all workspace site visits (including unassigned visits scheduled from Leads) and assign them strictly to Site Visitor members.',
            ],
            self::ReviewSiteVisits->value => [
                'label' => 'Review submitted site visits',
                'description' => 'Approve or request follow-up on submitted site visit reports, GPS logs, photos, and visitor questionnaires.',
            ],
            self::ReadWorkspace->value => [
                'label' => 'View workspace',
                'description' => 'Access dashboard, help center, and announcements.',
            ],
            self::EditLeads->value => [
                'label' => 'CRM & Leads (sales only)',
                'description' => 'Work on assigned leads: call outcomes, Sales questionnaires, follow-ups, and schedule unassigned site visits. No BOQ or Site Visit table access.',
            ],
            self::ViewAllLeads->value => [
                'label' => 'View all team leads & archive',
                'description' => 'See leads, clients, and projects across all co-workers, plus archived leads.',
            ],
            self::ExportLeads->value => [
                'label' => 'Export leads CSV',
                'description' => 'Download lead directories as CSV spreadsheets.',
            ],
            self::DeleteLeads->value => [
                'label' => 'Archive & delete leads',
                'description' => 'Archive, restore, or delete leads that have no BOQ/quotation.',
            ],
            self::ViewBoq->value => [
                'label' => 'View BOQ, rates & documents',
                'description' => 'Read-only access to BOQs, quotations, rate catalogue, categories, and client documents.',
            ],
            self::EditBoq->value => [
                'label' => 'BOQ, rates & quotations (edit)',
                'description' => 'Build BOQs for the leads given to this member, manage the rate library, categories and templates, and prepare quotations for approval.',
            ],
            self::LeadBoq->value => [
                'label' => 'Assign BOQ Makers & approve quotations',
                'description' => 'See every BOQ request, give it to a BOQ Maker, and approve a quotation before it goes to the client.',
            ],
            self::FinalizeQuotation->value => [
                'label' => 'Approve quotes & convert',
                'description' => 'Mark quotations final/rejected and convert leads into clients & projects.',
            ],
            self::ManageTeam->value => [
                'label' => 'Team & roles',
                'description' => 'Add co-workers, assign roles, and configure custom permissions & auto-distribution rules.',
            ],
            self::ManageCompany->value => [
                'label' => 'Company settings',
                'description' => 'Manage company profile, lead statuses, forms, branding, site visit settings, and integrations.',
            ],
        ];
    }

    /** @return list<string> */
    public static function workspaceRolePermissions(string $role): array
    {
        return match ($role) {
            'owner' => ['company.manage', 'team.manage', 'boq.edit', 'boq.view', 'boq.lead', 'quotation.finalize', 'leads.edit', 'leads.view_all', 'leads.export', 'leads.delete', 'site_visits.edit', 'site_visits.assign', 'site_visits.review', 'workspace.read'],
            'manager' => ['boq.edit', 'boq.view', 'boq.lead', 'quotation.finalize', 'leads.edit', 'leads.view_all', 'leads.export', 'leads.delete', 'workspace.read'],
            'estimator' => ['boq.edit', 'boq.view', 'workspace.read'],
            'boq_lead' => ['boq.edit', 'boq.view', 'boq.lead', 'workspace.read'],
            'sales' => ['leads.edit', 'workspace.read'],
            'site_visitor' => ['site_visits.edit', 'workspace.read'],
            'site_visitor_lead' => ['site_visits.edit', 'site_visits.assign', 'site_visits.review', 'workspace.read'],
            'viewer' => ['boq.view', 'workspace.read'],
            default => [],
        };
    }

    public function allowed(Panel $panel, string $role): bool
    {
        if ($panel === Panel::Platform) {
            $matrix = [
                'owner' => ['finance.manage', 'support.manage', 'company.manage', 'team.manage'],
                'support' => ['support.manage'],
                'finance' => ['finance.manage'],
                'operations' => ['company.manage'],
            ];

            return in_array($this->value, $matrix[$role] ?? [], true);
        }

        return in_array($this->value, self::workspaceRolePermissions($role), true);
    }

    public function allowedForMembership(object $membership): bool
    {
        $role = (string) ($membership->role ?? '');
        if ($role === 'owner') {
            return $this->allowed(Panel::Workspace, 'owner');
        }

        $rawCustom = $membership->custom_role_permissions ?? null;
        if (is_string($rawCustom) && $rawCustom !== '') {
            $decoded = json_decode($rawCustom, true);
            if (is_array($decoded)) {
                return $this->matchesCustomList($decoded);
            }
        } elseif (is_array($rawCustom)) {
            return $this->matchesCustomList($rawCustom);
        }

        return $this->allowed(Panel::Workspace, $role);
    }

    /** @param array<int|string, mixed> $granted */
    private function matchesCustomList(array $granted): bool
    {
        if ($this === self::ReadWorkspace || in_array($this->value, $granted, true)) {
            return true;
        }
        if ($this === self::ViewBoq && (in_array(self::EditBoq->value, $granted, true) || in_array(self::LeadBoq->value, $granted, true))) {
            return true;
        }
        if (
            in_array($this, [self::ViewAllLeads, self::ExportLeads, self::DeleteLeads], true)
            && (in_array(self::ManageCompany->value, $granted, true) || in_array(self::ManageTeam->value, $granted, true))
        ) {
            return true;
        }

        return false;
    }
}
