<?php

namespace App\Support;

use App\Domain\Ai\AiConnectionStore;
use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\Subscription;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Http\Controllers\Platform\PlatformSettingsController;
use Illuminate\Support\Facades\Gate;

class UiCatalogue
{
    public function screens(Panel $panel): array
    {
        return config('ui.'.$panel->value, []);
    }

    /** Legacy screen URLs resolve to normal routes, which retain their own authorization. */
    public function destination(Panel $panel, string $role, string $screen): array
    {
        if ($panel === Panel::Platform) {
            return match ($screen) {
                'dashboard' => ['platform.home', []],
                'work' => ['platform.renewals.index', []],
                'companies', 'company-detail', 'company-documents', 'access' => ['platform.companies.index', []],
                'subscriptions' => ['platform.subscriptions.index', []],
                'invoices', 'invoice-detail' => ['platform.saas-invoices.index', []],
                'payments', 'refunds', 'reports' => ['platform.saas-'.$screen.'.index', []],
                'tickets', 'ticket-detail' => ['platform.tickets.index', []],
                'staff', 'announcements' => ['platform.'.$screen.'.index', []],
                'logs' => ['platform.audit.index', []],
                'email-editor' => ['platform.settings.show', ['section' => 'email-templates']],
                default => ['platform.settings.show', ['section' => $screen]],
            };
        }

        return match ($screen) {
            'dashboard' => ['workspace.home', []],
            'today-work' => ['workspace.work.friendly', []],
            'leads', 'lead-detail', 'call-outcome' => ['workspace.leads.index', []],
            'site-visits' => ['workspace.site-visits.index', []],
            'clients', 'client-detail' => ['workspace.clients.index', []],
            'projects', 'project-detail' => ['workspace.projects.index', []],
            'documents' => ['workspace.documents.index', []],
            'boq' => ['workspace.ui.show', ['screen' => 'boq']],
            'measurements', 'revisions' => ['workspace.boq.index', []],
            'work-groups', 'templates', 'template-editor' => ['workspace.boq-templates.index', []],
            'quotations', 'quotation-preview' => ['workspace.quotations.index', []],
            'catalogue', 'taxonomy' => ['workspace.'.$screen.'.index', []],
            'forms', 'form-builder' => ['workspace.lead-forms.index', []],
            'questionnaires', 'questionnaire-builder' => ['workspace.questionnaires.index', []],
            'widget-studio' => ['workspace.widget-studio.index', []],
            'project-settings' => ['workspace.settings.edit', []],
            'lead-statuses' => ['workspace.lead-statuses.index', []],
            'branding' => ['workspace.appearance.edit', []],
            'marketing' => ['workspace.integrations.show', ['section' => 'widgets']],
            'email-settings' => ['workspace.integrations.show', ['section' => 'smtp-email']],
            'captcha-settings' => ['workspace.integrations.show', ['section' => 'captcha-security']],
            'insights' => ['workspace.cost-reports.index', []],
            'help' => ['workspace.help.index', []],
            'tickets', 'ticket-detail' => ['workspace.tickets.index', []],
            default => abort(404),
        };
    }

    public function allowed(Panel $panel, string $role, array $screen): bool
    {
        if ($panel === Panel::Workspace) {
            if ($screen['id'] === 'site-visits') {
                return $this->hasWorkspaceOrRolePermission($panel, $role, Permission::EditSiteVisits)
                    || $this->hasWorkspaceOrRolePermission($panel, $role, Permission::AssignSiteVisits)
                    || $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ReviewSiteVisits)
                    || app(SiteVisitWorkflow::class)->canReview(request()->attributes->get('membership'));
            }
            if (in_array($screen['id'], ['clients', 'client-detail', 'projects', 'project-detail'], true)) {
                // A salesperson opens it too: it lists only the clients and projects of their own leads.
                return $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ViewAllLeads)
                    || $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ViewBoq)
                    || $this->hasWorkspaceOrRolePermission($panel, $role, Permission::EditLeads);
            }
            $permission = match (true) {
                $screen['id'] === 'taxonomy', $screen['id'] === 'insights', $screen['group'] === 'Costing & quotations', $screen['id'] === 'documents' => Permission::EditBoq,
                in_array($screen['group'], ['Settings', 'Studio Settings', 'Forms & Widgets'], true) => Permission::ManageCompany,
                $screen['group'] === 'Workspace', in_array($screen['id'], ['today-work', 'leads', 'lead-detail', 'call-outcome'], true) => Permission::EditLeads,
                in_array($screen['id'], ['tickets', 'ticket-detail'], true) => Permission::ManageCompany,
                in_array($screen['group'], ['Overview', 'Sales', 'Help', 'Support & Updates'], true) => Permission::ReadWorkspace,
                default => null,
            };

            if ($permission === null) {
                return false;
            }
            $activeMembership = request()->attributes->get('membership');
            if ($activeMembership !== null && isset($activeMembership->role)) {
                return $permission->allowedForMembership($activeMembership);
            }

            return $permission->allowed($panel, $role);
        }

        return match ($role) {
            'owner' => true,
            'finance' => $screen['group'] === 'Finance' || in_array($screen['id'], ['dashboard', 'subscriptions'], true),
            'operations' => in_array($screen['id'], ['dashboard', 'work', 'companies', 'company-detail', 'subscriptions'], true),
            'support' => in_array($screen['id'], ['tickets', 'ticket-detail'], true),
            default => false,
        };
    }

    public function groups(Panel $panel, string $role): array
    {
        $groups = [];
        $canManagePlatform = null;
        $canManageFinance = null;
        foreach ($this->screens($panel) as $screen) {
            if (! $screen['primary'] || ! $this->allowed($panel, $role, $screen)) {
                continue;
            }

            $id = $screen['id'];
            if ($panel === Panel::Workspace && $id === 'project-settings') {
                if ($this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageCompany)) {
                    $groups[$screen['group']][] = $this->link('Company profile', 'building', 'workspace.profile.show', 'workspace.profile.*');
                }
                $groups[$screen['group']][] = $this->link('Workspace Defaults', 'settings', 'workspace.settings.edit', 'workspace.settings.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'documents') {
                $groups[$screen['group']][] = $this->link('Documents', 'file', 'workspace.documents.index', 'workspace.documents.*');

                continue;
            }
            if ($panel === Panel::Workspace && in_array($id, ['clients', 'projects'], true)) {
                $groups[$screen['group']][] = $this->link(ucfirst($id), $this->screenIcon($id), 'workspace.'.$id.'.index', 'workspace.'.$id.'.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'branding') {
                $groups[$screen['group']][] = $this->link('Theme & Appearance', 'palette', 'workspace.appearance.edit', 'workspace.appearance.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'quotations') {
                $groups[$screen['group']][] = $this->link($screen['title'], 'file', 'workspace.quotations.index', 'workspace.quotations.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'today-work') {
                $groups[$screen['group']][] = $this->link($screen['title'], $this->screenIcon($id), 'workspace.work.friendly', 'workspace.work.*');
                $groups[$screen['group']][] = $this->link('Follow-ups & Tasks', 'calendar', 'workspace.follow-ups.index', 'workspace.follow-ups.*') + ['studioCategory' => true];
                $groups[$screen['group']][] = $this->link('Activity Log', 'history', 'workspace.activity.index', 'workspace.activity.*') + ['studioCategory' => true];
                $groups[$screen['group']][] = $this->link('Reports & Analytics', 'chart', 'workspace.analytics.index', 'workspace.analytics.*') + ['studioCategory' => true];

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'boq') {
                $groups[$screen['group']][] = [
                    'label' => $screen['title'], 'icon' => $this->screenIcon($id),
                    'href' => route('workspace.boq.builder'),
                    'current' => request()->routeIs('workspace.boq.show', 'workspace.boq.trades', 'workspace.boq.version', 'workspace.boq.item.*', 'workspace.boq.calculations.*', 'workspace.boq.lead'),
                    'preview' => false,
                ];

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'estimate') {
                $groups[$screen['group']][] = $this->link($screen['title'], $this->screenIcon($id), 'workspace.boq.index', 'workspace.boq.*');

                continue;
            }
            if ($panel === Panel::Workspace && in_array($id, ['templates', 'work-groups', 'scope-picker'], true)) {
                $groups[$screen['group']][] = $this->link($screen['title'], $this->screenIcon($id), 'workspace.boq-templates.index', 'workspace.boq-templates.*');

                continue;
            }
            if ($id === 'tickets') {
                $permission = $panel === Panel::Platform ? Permission::ManageSupport : Permission::ManageCompany;
                if ($this->hasWorkspaceOrRolePermission($panel, $role, $permission)) {
                    $groups[$screen['group']][] = $panel === Panel::Workspace
                        ? $this->link('Support Tickets', 'headset', 'workspace.tickets.support', 'workspace.tickets.*')
                        : $this->link($screen['title'], 'headset', 'platform.tickets.index', 'platform.tickets.*');
                }

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'dashboard' && $this->hasWorkspaceOrRolePermission($panel, $role, Permission::EditLeads)) {
                $groups[$screen['group']][] = $this->link('Dashboard', $this->screenIcon($id), 'workspace.home');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'leads') {
                $isArchivedLeads = request()->routeIs('workspace.archive.*')
                    || (request()->routeIs('workspace.leads.index') && request()->query('view') === 'archived');
                $groups[$screen['group']][] = [
                    'label' => $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ViewAllLeads) ? 'Leads' : 'My Leads',
                    'icon' => $this->screenIcon($id),
                    'href' => route('workspace.leads.index'),
                    'current' => request()->routeIs('workspace.leads.*') && ! $isArchivedLeads,
                    'preview' => false,
                ];
                $groups[$screen['group']][] = $this->link('Worked Leads', 'history', 'workspace.worked-leads.index', 'workspace.worked-leads.*');
                if ($this->hasWorkspaceOrRolePermission($panel, $role, Permission::EditLeads)) {
                    $groups[$screen['group']][] = $this->link('Calls', 'phone', 'workspace.calls.index', 'workspace.calls.*');
                }

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'site-visits') {
                $groups[$screen['group']][] = $this->link('Site Visits', $this->screenIcon($id), 'workspace.site-visits.index', 'workspace.site-visits.index');
                $groups[$screen['group']][] = $this->link('Active Site Visits', 'clock', 'workspace.site-visits.active', 'workspace.site-visits.active');
                $groups[$screen['group']][] = $this->link('Completed Site Visits', 'check', 'workspace.site-visits.completed', 'workspace.site-visits.completed');
                if (app(SiteVisitWorkflow::class)->canReview(request()->attributes->get('membership'))) {
                    $groups[$screen['group']][] = $this->link('Active Site Reviews', 'check', 'workspace.site-visits.reviews', 'workspace.site-visits.reviews');
                }
                if ($this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageCompany)) {
                    $groups[$screen['group']][] = $this->link('Site Visit Settings', 'settings', 'workspace.site-visits.settings', 'workspace.site-visits.settings*');
                }

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'forms') {
                $groups[$screen['group']][] = [
                    'label' => 'Lead Forms',
                    'icon' => $this->screenIcon($id),
                    'href' => route('workspace.lead-forms.index'),
                    'current' => request()->routeIs('workspace.lead-forms.*') && request()->query('kind') !== 'questionnaire',
                    'preview' => false,
                ];

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'widget-studio') {
                $groups[$screen['group']][] = $this->link('Popup Form Designs', 'palette', 'workspace.widget-studio.index', 'workspace.widget-studio.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'help') {
                $groups[$screen['group']][] = $this->link('Knowledge Base', 'book', 'workspace.help.support', 'workspace.help.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'questionnaires') {
                $groups[$screen['group']][] = [
                    'label' => $screen['title'],
                    'icon' => $this->screenIcon($id),
                    'href' => route('workspace.questionnaires.index'),
                    'current' => request()->routeIs('workspace.questionnaires.*') || (request()->routeIs('workspace.lead-forms.*') && request()->query('kind') === 'questionnaire'),
                    'preview' => false,
                ];

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'taxonomy') {
                $groups[$screen['group']][] = $this->link('Categories & subcategories', $this->screenIcon($id), 'workspace.taxonomy.index', 'workspace.taxonomy.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'catalogue') {
                $groups[$screen['group']][] = $this->link('Rate Catalogue', $this->screenIcon($id), 'workspace.catalogue.index', 'workspace.catalogue.*');

                continue;
            }
            if ($panel === Panel::Workspace && $id === 'insights') {
                $groups[$screen['group']][] = $this->link('Cost reports', $this->screenIcon($id), 'workspace.cost-reports.index', 'workspace.cost-reports.*');

                continue;
            }
            if ($panel === Panel::Platform && in_array($id, ['invoices', 'payments', 'reports'], true)) {
                if ($canManageFinance ??= Gate::allows(Permission::ManageFinance->value)) {
                    $groups['Finance'][] = $this->link($screen['title'], $this->screenIcon($id), 'platform.saas-'.$id.'.index', 'platform.saas-'.$id.'.*');
                    if ($id === 'payments') {
                        $groups['Finance'][] = $this->link('Refunds', 'history', 'platform.saas-refunds.index', 'platform.saas-refunds.*');
                    }
                }

                continue;
            }
            if ($panel === Panel::Platform && in_array($id, ['dashboard', 'work'], true)) {
                $groups['Overview'][] = $id === 'dashboard'
                    ? $this->link('Dashboard', 'grid', 'platform.home', ['platform.home', 'platform.dashboard'])
                    : $this->link($screen['title'], 'calendar', 'platform.renewals.index', 'platform.renewals.*');

                continue;
            }
            if ($panel === Panel::Platform && isset(PlatformSettingsController::TITLES[$id])) {
                if ($canManagePlatform ??= Gate::allows('manage', PlatformUser::class)) {
                    $groups['Platform settings'][] = [
                        'label' => PlatformSettingsController::TITLES[$id], 'icon' => $this->screenIcon($id),
                        'href' => route('platform.settings.show', $id),
                        'current' => request()->routeIs('platform.settings.show') && request()->route('section') === $id,
                        'preview' => false,
                    ];
                }

                continue;
            }
            if ($panel === Panel::Platform && in_array($id, ['staff', 'announcements', 'logs'], true)) {
                if ($canManagePlatform ??= Gate::allows('manage', PlatformUser::class)) {
                    $destination = match ($id) {
                        'logs' => 'audit',
                        default => $id,
                    };
                    $groups['Operations'][] = $this->link($screen['title'], $this->screenIcon($id), 'platform.'.$destination.'.index', 'platform.'.$destination.'.*');
                }

                continue;
            }
            if ($panel === Panel::Platform && $id === 'companies') {
                if (Gate::allows('viewAny', Tenant::class)) {
                    $groups['Customers'][] = $this->link($screen['title'], 'building', 'platform.companies.index', 'platform.companies.*');
                }

                continue;
            }
            if ($panel === Panel::Platform && $id === 'subscriptions') {
                if (Gate::allows('viewAny', Subscription::class)) {
                    $groups['Customers'][] = $this->link($screen['title'], 'subscription', 'platform.subscriptions.index', 'platform.subscriptions.*');
                }

                continue;
            }

            [$route, $parameters] = $this->destination($panel, $role, $id);
            $groups[$screen['group']][] = [
                'label' => match ($id) {
                    'dashboard' => 'Dashboard',
                    'leads' => 'Leads',
                    default => $screen['title'],
                },
                'icon' => $this->screenIcon($id),
                'href' => route($route, $parameters),
                'current' => request()->routeIs($route) && collect($parameters)->every(fn ($value, $key) => (request()->route($key) ?? request()->query($key)) === $value),
                'preview' => false,
            ];
        }

        if ($panel === Panel::Platform && $role !== '' && Gate::allows('viewAny', Plan::class)) {
            $group = isset($groups['Customers']) ? 'Customers' : 'Platform management';
            $groups[$group][] = $this->link('Plans & pricing', 'package', 'platform.plans.index', 'platform.plans.*');
        }
        if ($panel === Panel::Platform && $role !== '' && ($canManageFinance ??= Gate::allows(Permission::ManageFinance->value))) {
            $groups['Finance'][] = $this->link('Manual payments', 'receipt', 'platform.manual-payments.index', 'platform.manual-payments.*');
        }
        if ($panel === Panel::Platform && $role !== '' && ($canManagePlatform ??= Gate::allows('manage', PlatformUser::class))) {
            $groups[isset($groups['Customers']) ? 'Customers' : 'Operations'][] = $this->link('Website leads', 'globe', 'platform.website-leads.index', 'platform.website-leads.*');
            $groups[isset($groups['Customers']) ? 'Customers' : 'Operations'][] = $this->link('Website software', 'package', 'platform.software.index', 'platform.software.*');
            $groups['Operations'][] = $this->link('Email outbox', 'mail', 'platform.email-outbox.index', 'platform.email-outbox.*');
            $groups['Platform settings'] ??= [];
            array_unshift($groups['Platform settings'], [
                'label' => 'Theme & Appearance',
                'icon' => 'palette',
                'href' => route('platform.settings.show', 'theme'),
                'current' => request()->routeIs('platform.settings.show') && request()->route('section') === 'theme',
                'preview' => false,
            ]);
        }
        if ($panel === Panel::Platform && $role !== '' && AiConnectionStore::featureEnabled() && ($canManagePlatform ??= Gate::allows('manage', PlatformUser::class))) {
            $groups['Platform settings'][] = $this->link('AI connect', 'sparkle', 'platform.ai.show', 'platform.ai.*');
        }

        if ($panel === Panel::Workspace && $this->hasWorkspaceOrRolePermission($panel, $role, Permission::EditLeads)) {
            $canSeeArchive = $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ViewAllLeads)
                || $this->hasWorkspaceOrRolePermission($panel, $role, Permission::DeleteLeads);
            if ($canSeeArchive) {
                $isArchivedLeads = request()->routeIs('workspace.archive.*')
                    || (request()->routeIs('workspace.leads.index') && request()->query('view') === 'archived');
                $groups['Sales'][] = [
                    'label' => 'Archive',
                    'icon' => 'archive',
                    'href' => route('workspace.archive.index'),
                    'current' => $isArchivedLeads,
                    'preview' => false,
                ];
            }
            $canManageDist = $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageTeam)
                || $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageCompany);
            $groups['Sales'][] = [
                'label' => $canManageDist ? 'Auto Distribution' : 'My Completions',
                'icon' => $canManageDist ? 'filter' : 'clock',
                'href' => route('workspace.distribution.index'),
                'current' => request()->routeIs('workspace.distribution.*'),
                'preview' => false,
            ];
        }
        if ($panel === Panel::Workspace && $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageCompany)) {
            $groups['Integrations'][] = [
                'label' => 'Integrations',
                'icon' => 'plug',
                'href' => route('workspace.integrations.index'),
                'current' => request()->routeIs('workspace.integrations.index', 'workspace.integrations.setup-lab', 'workspace.integrations.provider'),
                'preview' => false,
            ];
        }
        if ($panel === Panel::Workspace && WhatsAppModule::enabled()) {
            $canManageWhatsApp = $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageCompany);
            if ($canManageWhatsApp) {
                $groups['WhatsApp'][] = $this->link('Connections', 'link', 'workspace.whatsapp.connections');
            }
            // The BOQ team and site visitors find the chats with their own clients there: see ChatAccess.
            $chats = [Permission::EditLeads, Permission::EditBoq, Permission::EditSiteVisits, Permission::AssignSiteVisits];
            if (array_any($chats, fn (Permission $permission): bool => $this->hasWorkspaceOrRolePermission($panel, $role, $permission))) {
                $groups['WhatsApp'][] = $this->link('Chats', 'message', 'workspace.whatsapp.chats');
            }
            if ($canManageWhatsApp) {
                $groups['WhatsApp'][] = $this->link('Campaigns', 'megaphone', 'workspace.whatsapp.campaigns', 'workspace.whatsapp.campaigns*');
                $groups['WhatsApp'][] = $this->link('Templates', 'template', 'workspace.whatsapp.templates', 'workspace.whatsapp.templates*');
            }
        }
        if ($panel === Panel::Workspace && $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageTeam)) {
            $groups['Studio Settings'][] = $this->link('Team & Roles', 'group', 'workspace.team.index', 'workspace.team.*');
        }
        if ($panel === Panel::Workspace && AiConnectionStore::featureEnabled() && $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ManageCompany)) {
            $groups['Studio Settings'][] = $this->link('AI Connect', 'sparkle', 'workspace.ai.show', 'workspace.ai.*');
        }
        if ($panel === Panel::Workspace && $this->hasWorkspaceOrRolePermission($panel, $role, Permission::ReadWorkspace)) {
            $groups['Studio Settings'][] = $this->link('Mobile Devices', 'phone', 'workspace.mobile-devices.index', 'workspace.mobile-devices.*');
            $groups['Support & Updates'][] = $this->link('Announcements', 'megaphone', 'workspace.announcements.support', 'workspace.announcements*');
        }

        if ($panel === Panel::Platform) {
            if ($role !== '' && ! isset($groups['Overview'])) {
                $groups['Account'][] = $this->link('Workspace overview', 'home', 'platform.home');
            }
            $groups['Account'][] = $this->link('Account security', 'shield', 'platform.security');
        } else {
            if ($role === 'owner') {
                $groups['Account & Billing'][] = [
                    'label' => 'Plan & Billing',
                    'icon' => 'card',
                    'href' => route('workspace.account.billing'),
                    'current' => request()->routeIs('workspace.billing.*', 'workspace.account.billing'),
                    'preview' => false,
                ];
            }
        }

        return $groups;
    }

    private function hasWorkspaceOrRolePermission(Panel $panel, string $role, Permission $permission): bool
    {
        if ($panel === Panel::Workspace) {
            $activeMembership = request()->attributes->get('membership');
            if ($activeMembership !== null && isset($activeMembership->role)) {
                return $permission->allowedForMembership($activeMembership);
            }
        }

        return $permission->allowed($panel, $role);
    }

    /**
     * @param  string|list<string>|null  $active
     */
    private function link(string $label, string $icon, string $route, string|array|null $active = null): array
    {
        $patterns = is_array($active) ? $active : [$active ?? $route];

        return [
            'label' => $label,
            'icon' => $icon,
            'href' => route($route),
            'current' => request()->routeIs(...$patterns),
            'preview' => false,
        ];
    }

    private function screenIcon(string $id): string
    {
        return match ($id) {
            'dashboard' => 'grid',
            'today-work' => 'clock',
            'work' => 'calendar',
            'site-visits' => 'pin',
            'leads', 'staff' => 'group',
            'clients' => 'user',
            'companies' => 'building',
            'projects' => 'folder',
            'boq', 'taxonomy' => 'layers',
            'catalogue', 'help' => 'book',
            'forms' => 'form',
            'questionnaires' => 'clipboard',
            'widget-studio', 'branding' => 'palette',
            'website' => 'link',
            'project-settings', 'general' => 'settings',
            'lead-statuses' => 'list',
            'templates' => 'template',
            'marketing' => 'link',
            'insights', 'reports' => 'chart',
            'email-settings', 'smtp' => 'mail',
            'captcha-settings', 'captcha' => 'shield',
            'tickets' => 'headset',
            'invoices', 'tax' => 'receipt',
            'payments', 'gateway' => 'card',
            'announcements' => 'megaphone',
            'logs' => 'history',
            'backup' => 'cloud',
            'cron' => 'clock',
            default => 'file',
        };
    }
}
