@props(['groups'])
@php
    $isWorkspacePanel = \App\Http\PanelResolver::area(request()) === 'workspace';
    $topLinks = [];
    $categoryMeta = [];
    $quickLinks = [];

    if ($isWorkspacePanel) {
        // Index all workspace items by lowercase label so we can regroup cleanly
        // without changing any routes, active checks, or permission gates.
        $byLabel = [];
        $usedKeys = [];
        foreach ($groups as $rawGroup => $rawItems) {
            foreach ($rawItems as $rawItem) {
                // Support links stay in Quick Links; the Knowledge Base sits under Settings.
                if ($rawGroup === 'Support & Updates' && ($rawItem['label'] ?? '') !== 'Knowledge Base') {
                    $quickLinks[] = $rawItem;

                    continue;
                }
                $k = mb_strtolower(trim((string) ($rawItem['label'] ?? '')));
                $byLabel[$k][] = $rawItem;
            }
        }

        $pick = function (array $labels) use (&$byLabel, &$usedKeys): array {
            $out = [];
            foreach ($labels as $label) {
                $k = mb_strtolower(trim($label));
                if (! empty($byLabel[$k])) {
                    foreach ($byLabel[$k] as $item) {
                        $out[] = $item;
                    }
                    $usedKeys[$k] = true;
                }
            }

            return $out;
        };

        $topLinks = array_map(function (array $item): array {
            if (strcasecmp($item['label'], 'Dashboard') === 0) {
                $item['icon'] = 'home';
            }

            return $item;
        }, $pick(['Dashboard', "Today’s Work", "Today's Work", 'Todays work']));

        $categoryMeta = [
            'crm' => [
                'label' => 'CRM & Leads',
                'icon' => 'group',
                'items' => $pick(['Leads', 'My Leads', 'Worked Leads', 'Follow-ups & Tasks', 'Archive']),
            ],
            'whatsapp' => [
                'label' => 'WhatsApp',
                'icon' => 'whatsapp',
                'items' => $pick(['Connections', 'Chats', 'Campaigns', 'Templates']),
            ],
            'site-visits' => [
                'label' => 'Site Visit',
                'icon' => 'pin',
                'items' => $pick(['Site Visits', 'Active Site Visits', 'Completed Site Visits', 'Active Site Reviews', 'Site Visit Settings']),
            ],
            'clients' => [
                'label' => 'Clients & Projects',
                'icon' => 'folder',
                'items' => $pick(['Clients', 'Projects']),
            ],
            'boq' => [
                'label' => 'Costing & BOQ',
                'icon' => 'layers',
                'items' => $pick(['BOQ Builder', 'BOQ Templates', 'Quotations', 'Rate Catalogue', 'Categories & subcategories']),
            ],
            'reports' => [
                'label' => 'Reports & Insights',
                'icon' => 'chart',
                'items' => $pick(['Reports & Analytics', 'Cost reports', 'Activity Log']),
            ],
            'capture' => [
                'label' => 'Lead Capture & Channels',
                'icon' => 'form',
                'items' => $pick(['Lead Forms', 'Call Questionnaires', 'Popup Form Designs']),
            ],
            'settings' => [
                'label' => 'Settings',
                'icon' => 'settings',
                'items' => $pick(['Company profile', 'Workspace Defaults', 'Lead Statuses', 'Theme & Appearance', 'Team & Roles', 'Auto Distribution', 'My Completions', 'Integrations', 'AI Connect', 'Plan & Billing', 'Knowledge Base']),
            ],
        ];

        // Safety fallback: keep any unmapped future items visible under "More"
        $leftovers = [];
        foreach ($byLabel as $k => $items) {
            if (! isset($usedKeys[$k])) {
                foreach ($items as $item) {
                    $leftovers[] = $item;
                }
            }
        }
        if ($leftovers !== []) {
            $categoryMeta['more'] = ['label' => 'More', 'icon' => 'more', 'items' => $leftovers];
        }

        $categoriesHeading = 'Workspace Modules';
    } else {
        foreach (($groups['Overview'] ?? []) as $ovItem) {
            $ovItem['icon'] = $ovItem['label'] === 'Dashboard' ? 'home' : $ovItem['icon'];
            $topLinks[] = $ovItem;
        }

        $categoryMeta = [
            'Customers' => ['label' => 'Customers & Plans', 'icon' => 'building', 'items' => $groups['Customers'] ?? []],
            'Finance' => ['label' => 'Billing & Finance', 'icon' => 'card', 'items' => $groups['Finance'] ?? []],
            'Operations' => ['label' => 'Operations & Logs', 'icon' => 'activity', 'items' => $groups['Operations'] ?? []],
            'Platform settings' => ['label' => 'Platform Settings', 'icon' => 'settings', 'items' => $groups['Platform settings'] ?? []],
        ];

        $handledPlatformGroups = ['Overview', 'Customers', 'Finance', 'Operations', 'Platform settings', 'Support', 'Account'];
        foreach ($groups as $rawGroup => $rawItems) {
            if (! in_array($rawGroup, $handledPlatformGroups, true)) {
                $categoryMeta[$rawGroup] = ['label' => $rawGroup, 'icon' => 'folder', 'items' => $rawItems];
            }
        }

        $quickLinks = array_merge($groups['Support'] ?? [], $groups['Account'] ?? []);
        $categoriesHeading = 'Platform Categories';
    }

    $anyCategoryActive = false;
    foreach ($categoryMeta as $cat) {
        if (in_array(true, array_column($cat['items'], 'current'), true)) {
            $anyCategoryActive = true;
            break;
        }
    }
    $topIsActive = in_array(true, array_column($topLinks, 'current'), true);
    $quickIsActive = in_array(true, array_column($quickLinks, 'current'), true);
    $firstNonEmptyOpened = false;
    $hasCategories = false;
    foreach ($categoryMeta as $cat) {
        if ($cat['items'] !== []) {
            $hasCategories = true;
            break;
        }
    }
@endphp

<nav aria-label="Main navigation" class="navigation navigation-modern" data-accordion-nav>
    @if($topLinks !== [])
        <div class="nav-top-links">
            @foreach($topLinks as $item)
                <x-navigation-link :item="$item" />
            @endforeach
        </div>
    @endif

    @if($hasCategories)
        <p class="nav-heading">{{ $categoriesHeading }}</p>

        <div class="nav-categories">
            @foreach($categoryMeta as $cat)
                @if($cat['items'] !== [])
                    @php
                        $isCatActive = in_array(true, array_column($cat['items'], 'current'), true);
                        $shouldOpen = $isCatActive || (! $anyCategoryActive && ! $quickIsActive && $topIsActive && ! $firstNonEmptyOpened);
                        if ($shouldOpen) {
                            $firstNonEmptyOpened = true;
                        }
                    @endphp
                    <details class="nav-category" @if($shouldOpen) open @endif>
                        <summary class="nav-category-toggle">
                            <x-icon :name="$cat['icon']" />
                            <span>{{ $cat['label'] }}</span>
                            <x-icon name="chevron" class="nav-category-chevron" />
                        </summary>
                        <div class="nav-tree">
                            @foreach($cat['items'] as $item)
                                <x-navigation-link :item="$item" />
                            @endforeach
                        </div>
                    </details>
                @endif
            @endforeach
        </div>
    @endif

    @if($quickLinks !== [])
        <hr class="nav-divider" aria-hidden="true">
        <p class="nav-heading nav-heading-quick">Quick Links</p>
        <div class="nav-quick-links">
            @foreach($quickLinks as $item)
                <x-navigation-link :item="$item" />
            @endforeach
        </div>
    @endif
</nav>
