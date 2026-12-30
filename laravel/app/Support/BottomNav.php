<?php

namespace App\Support;

use App\Domain\Identity\Panel;

/**
 * The five shortcuts at the bottom of a phone screen. They are taken from the links the side menu already
 * shows this person, so a role never gets a shortcut to a page it may not open.
 */
final class BottomNav
{
    private const LIMIT = 5;

    /** Most used first: menu label => the short name that fits under an icon. */
    private const PICKS = [
        'workspace' => [
            'Dashboard' => 'Home', 'Today’s Work' => 'Today', 'Leads' => 'Leads', 'My Leads' => 'Leads', 'Site Visits' => 'Visits',
            'BOQ Builder' => 'BOQ', 'Quotations' => 'Quotes', 'Clients' => 'Clients', 'Projects' => 'Projects',
            'Follow-ups & Tasks' => 'Follow-ups', 'Rate Catalogue' => 'Rates', 'BOQ Templates' => 'Templates',
            'Support Tickets' => 'Support', 'Announcements' => 'Updates', 'Knowledge Base' => 'Help',
        ],
        'platform' => [
            'Dashboard' => 'Home', 'Renewals & work' => 'Renewals', 'Companies' => 'Companies', 'Subscriptions' => 'Plans',
            'Support tickets' => 'Support', 'Support Tickets' => 'Support', 'Invoices' => 'Invoices', 'Payments' => 'Payments',
            'Reports' => 'Reports', 'Refunds' => 'Refunds', 'Workspace overview' => 'Home', 'Account security' => 'Security',
        ],
    ];

    /** The raised button in the middle: the first of these the person can open. */
    private const CENTRE = [
        'workspace' => ['Leads', 'My Leads', 'BOQ Builder', 'Site Visits'],
        'platform' => ['Companies', 'Invoices', 'Support tickets', 'Support Tickets'],
    ];

    /**
     * @param  array<string, list<array<string, mixed>>>  $groups  the groups of the side menu
     * @return list<array<string, mixed>>
     */
    public static function items(Panel $panel, array $groups): array
    {
        $links = collect($groups)->flatten(1)->keyBy('label');
        $items = collect(self::PICKS[$panel->value])
            ->filter(fn (string $short, string $label): bool => $links->has($label))
            ->map(fn (string $short, string $label): array => [
                ...$links[$label],
                'short' => $short,
                'icon' => $label === 'Dashboard' ? 'home' : $links[$label]['icon'],
                'centre' => false,
            ])
            ->take(self::LIMIT);

        $centre = collect(self::CENTRE[$panel->value])->first(fn (string $label): bool => $items->has($label));
        if ($centre === null) {
            return $items->values()->all();
        }

        $around = $items->except($centre)->values();
        $around->splice(intdiv($around->count(), 2), 0, [[...$items[$centre], 'centre' => true]]);

        return $around->all();
    }
}
