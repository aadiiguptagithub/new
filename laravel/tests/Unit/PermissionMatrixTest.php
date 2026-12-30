<?php

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;

test('F05 permission grants match the independent least-privilege contract', function () {
    $contracts = [
        'platform' => ['owner' => ['company.manage', 'team.manage', 'finance.manage', 'support.manage'], 'support' => ['support.manage'], 'finance' => ['finance.manage'], 'operations' => ['company.manage'], 'unknown' => []],
        // Sales stays on its own leads; only owner and manager see, export or delete the whole team's leads. Viewer reads BOQs but edits nothing.
        // The BOQ desk (boq.lead) is run by the Owner, a Manager and the BOQ Lead; an Estimator builds BOQs without running it.
        // Site visits: a Site Visitor does the visits given to them, a Site Visitor Lead also assigns and reviews, the Owner can do all of it.
        'workspace' => [
            'owner' => ['company.manage', 'team.manage', 'boq.edit', 'boq.view', 'boq.lead', 'quotation.finalize', 'leads.edit', 'leads.view_all', 'leads.export', 'leads.delete', 'site_visits.edit', 'site_visits.assign', 'site_visits.review', 'workspace.read'],
            'manager' => ['boq.edit', 'boq.view', 'boq.lead', 'quotation.finalize', 'leads.edit', 'leads.view_all', 'leads.export', 'leads.delete', 'workspace.read'],
            'boq_lead' => ['boq.edit', 'boq.view', 'boq.lead', 'workspace.read'],
            'estimator' => ['boq.edit', 'boq.view', 'workspace.read'],
            'sales' => ['leads.edit', 'workspace.read'],
            'site_visitor' => ['site_visits.edit', 'workspace.read'],
            'site_visitor_lead' => ['site_visits.edit', 'site_visits.assign', 'site_visits.review', 'workspace.read'],
            'viewer' => ['boq.view', 'workspace.read'],
            'unknown' => [],
        ],
    ];
    foreach ($contracts as $panel => $roles) {
        foreach ($roles as $role => $allowed) {
            foreach (Permission::cases() as $permission) {
                expect($permission->allowed(Panel::from($panel), $role))->toBe(in_array($permission->value, $allowed, true));
            }
        }
    }
});
