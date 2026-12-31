<?php

namespace App\Support;

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;

/**
 * The phone bottom navigation bar.
 *
 * Items are chosen strictly from the user's granted permissions (never role names)
 * and resolved against links the side menu already permits, so custom roles work
 * and no user ever sees a tab they cannot open.
 *
 * Note: The Calls tab stays hidden until the Calls list endpoint is built in Step 3.
 * Reports always lives under More.
 */
final class BottomNav
{
    private const MAX_LINKS = 4; // 5th slot on workspace is always "More".

    /** Platform admin keeps the existing menu-driven shortcut selection. */
    private const PLATFORM_PICKS = [
        'Dashboard' => 'Home', 'Renewals & work' => 'Renewals', 'Companies' => 'Companies', 'Subscriptions' => 'Plans',
        'Support tickets' => 'Support', 'Support Tickets' => 'Support', 'Invoices' => 'Invoices', 'Payments' => 'Payments',
        'Reports' => 'Reports', 'Refunds' => 'Refunds', 'Workspace overview' => 'Home', 'Account security' => 'Security',
    ];

    /**
     * @param  array<string, list<array<string, mixed>>>  $groups  the groups of the side menu
     * @return list<array<string, mixed>>
     */
    public static function items(Panel $panel, array $groups, ?object $membership = null): array
    {
        $links = collect($groups)->flatten(1)->keyBy('label');

        if ($panel === Panel::Platform) {
            return collect(self::PLATFORM_PICKS)
                ->filter(fn (string $short, string $label): bool => $links->has($label))
                ->map(fn (string $short, string $label): array => [
                    ...$links[$label],
                    'short' => $short,
                    'icon' => $label === 'Dashboard' ? 'home' : $links[$label]['icon'],
                    'centre' => false,
                ])
                ->take(5)
                ->values()
                ->all();
        }

        $membership ??= request()->attributes->get('membership');
        $has = static fn (Permission $permission): bool => $membership !== null
            && $permission->allowedForMembership($membership);

        $pick = static function (array $labels, string $short, string $icon = '') use ($links): ?array {
            foreach ($labels as $label) {
                if ($links->has($label)) {
                    $item = $links[$label];

                    return [
                        ...$item,
                        'short' => $short,
                        'icon' => $icon !== '' ? $icon : $item['icon'],
                        'centre' => false,
                    ];
                }
            }

            return null;
        };

        $items = [];

        // CRM & Leads (Owner / Manager / Sales / custom roles with leads.edit)
        if ($has(Permission::EditLeads)) {
            $firstLabel = $has(Permission::ViewAllLeads) ? 'Home' : 'Today';
            $firstTargets = $has(Permission::ViewAllLeads)
                ? ['Dashboard', 'Today’s Work']
                : ['Today’s Work', 'Dashboard'];

            if ($item = $pick($firstTargets, $firstLabel, $firstLabel === 'Home' ? 'home' : 'clock')) {
                $items[] = $item;
            }
            if ($item = $pick(['Leads', 'My Leads'], 'Leads')) {
                $items[] = $item;
            }
            if ($item = $pick(['Follow-ups & Tasks'], 'Follow-ups', 'calendar')) {
                $items[] = $item;
            }
            if ($item = $pick(['Calls'], 'Calls', 'phone')) {
                $items[] = $item;
            }
            // Reports intentionally lives under More.
        }
        // BOQ / Estimator / BOQ Lead (without leads.edit)
        elseif ($has(Permission::EditBoq)) {
            if ($item = $pick(['Dashboard'], 'Work', 'home')) {
                $items[] = $item;
            }
            if ($has(Permission::LeadBoq)) {
                if ($item = $pick(['BOQ Builder', 'Estimates & BOQ', 'BOQ & Measurements'], 'Assign', 'layers')) {
                    $items[] = $item;
                }
            }
            if ($item = $pick(['Estimates & BOQ', 'BOQ & Measurements', 'BOQ Builder'], 'BOQs')) {
                $items[] = $item;
            }
            if ($item = $pick(['Quotations'], 'Quotes')) {
                $items[] = $item;
            }
        }
        // Site Visits (without leads.edit or boq.edit)
        elseif ($has(Permission::EditSiteVisits) || $has(Permission::AssignSiteVisits) || $has(Permission::ReviewSiteVisits)) {
            if ($item = $pick(['Dashboard'], 'Today', 'home')) {
                $items[] = $item;
            }
            if ($item = $pick(['Site Visits', 'Active Site Visits'], 'Visits')) {
                $items[] = $item;
            }
            if ($has(Permission::ReviewSiteVisits) || $has(Permission::AssignSiteVisits)) {
                if ($item = $pick(['Active Site Reviews'], 'Reviews', 'check')) {
                    $items[] = $item;
                }
            }
        }
        // Viewer / read-only BOQ
        elseif ($has(Permission::ViewBoq)) {
            if ($item = $pick(['Dashboard'], 'Home', 'home')) {
                $items[] = $item;
            }
            if ($item = $pick(['Estimates & BOQ', 'BOQ & Measurements', 'BOQ Builder'], 'BOQs')) {
                $items[] = $item;
            }
        }
        // Minimal fallback for any other custom role
        else {
            if ($item = $pick(['Dashboard'], 'Home', 'home')) {
                $items[] = $item;
            }
        }

        // Deduplicate by href while preserving order, cap at 4 so "More" always fits as slot 5.
        $unique = [];
        $seen = [];
        foreach ($items as $item) {
            if (isset($seen[$item['href']])) {
                continue;
            }
            $seen[$item['href']] = true;
            $unique[] = $item;
            if (count($unique) >= self::MAX_LINKS) {
                break;
            }
        }

        return $unique;
    }
}
