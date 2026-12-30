@use('App\Domain\Boq\BoqQuotations')
@use('App\Domain\Entitlements\PlanPrice')
@php
    $friendlyScope = \App\Support\FriendlyUrl::ref($boqReference ?? null, $boq['scope'], $boq['lead']['name'] ?? null, $boq['name']);
    $scopeUrl = route('workspace.boq.show', $friendlyScope);
    $manageUrl = route('workspace.boq-templates.show', $friendlyScope);
    $money = fn ($minor) => '₹'.PlanPrice::formatIndian((int) $minor);
    $versionDate = fn ($createdAt) => \Illuminate\Support\Carbon::parse($createdAt, 'UTC')->setTimezone('Asia/Kolkata')->format('d M Y, g:i a');
    $latest = $versions->first();
    $currentSaved = $latest !== null && (int) $latest->scope_revision === $boq['revision'];
    $boqQuotations = ($quotations ?? collect());
    $currentQuotation = $boqQuotations->first(fn ($q) => (int) $q->source_revision === (int) $boq['revision'] && in_array($q->status, ['draft', 'send_queued', 'sent', 'accepted'], true));
    $activeLiveQuotation = $boqQuotations->first(fn ($q) => in_array($q->status, ['draft', 'send_queued', 'sent', 'accepted'], true));
    $activeLiveQuotationUrl = $activeLiveQuotation
        ? route('workspace.quotations.show', \App\Support\FriendlyUrl::quote($activeLiveQuotation->public_id, $activeLiveQuotation->number))
        : null;
    $isRevisingQuotation = filled($filters['revise_quote'] ?? null) || ($activeLiveQuotation !== null && $currentQuotation === null);
    // The newest quotation is the one the next version follows; one that is being emailed right now cannot be followed yet.
    $nextQuotationEdition = BoqQuotations::nextEdition($boqQuotations->first(fn ($q) => $q->status !== 'send_queued'));
    $convertQuotationLabel = $nextQuotationEdition === 1 ? 'Convert to Quotation V1' : 'Prepare Quotation V'.$nextQuotationEdition;
    // What the client holds today, if anything: a draft has not gone out, so preparing again simply replaces it.
    $liveWithClient = $activeLiveQuotation !== null && $activeLiveQuotation->sent_at !== null;
    $liveQuotationNote = $activeLiveQuotation === null ? '' : ($liveWithClient
        ? 'Quotation V'.$activeLiveQuotation->edition.' ('.$activeLiveQuotation->number.') stays with the client until V'.$nextQuotationEdition.' is approved and sent.'
        : 'Quotation V'.$activeLiveQuotation->edition.' ('.$activeLiveQuotation->number.') has not gone to the client; the new draft takes its place.');
    $currentQuotationUrl = $currentQuotation
        ? route('workspace.quotations.show', \App\Support\FriendlyUrl::quote($currentQuotation->public_id, $currentQuotation->number))
        : null;
    $boqStage = $currentQuotation
        ? 'Quotation V'.$currentQuotation->edition.' · '.ucfirst(str_replace('_', ' ', $currentQuotation->status))
        : ($boq['ready'] ? 'Ready for Quotation V'.$nextQuotationEdition : 'Draft');
    $projectUrl = $projectOverview['project']
        ? route('workspace.projects.show', \App\Support\FriendlyUrl::ref($projectOverview['project']->url_reference ?? null, $projectOverview['project']->public_id, $boq['lead']['name'] ?? null, $projectOverview['project']->name))
        : null;
    // Once the project exists the quotation is closed: nothing more is quoted from this BOQ.
    $projectCreated = $projectOverview['project'] !== null;
    $boqContext = [
        'lead' => $boq['lead']['name'],
        'lead_url' => $projectOverview['lead_url'],
        'scope' => $boq['name'],
        'project' => $projectOverview['project'],
        'project_url' => $projectUrl,
        'status' => $currentQuotation
            ? 'Quotation V'.$currentQuotation->edition.' · '.ucfirst(str_replace('_', ' ', $currentQuotation->status))
            : ($boq['ready'] ? 'Ready for Quotation V'.$nextQuotationEdition : 'Draft BOQ'),
    ];
    $totals = $boq['totals'];
    ['groups' => $groups, 'rooms' => $rooms, 'roomFor' => $roomFor] = \App\Domain\Boq\BoqItemForm::rooms($boq['groups']);
    $lines = collect($boq['lines']);
    $trades = $lines->pluck('trade')->unique()->sort();
    $selectedRoom = $filters['room'] ?? null;
    $search = trim($filters['search'] ?? '');
    $trade = $filters['trade'] ?? '';
    $headings = $filters['headings'] ?? 'rooms';
    $shown = $lines->filter(fn ($line) => ($selectedRoom === null || ($roomFor[$line['group']] ?? null) === $selectedRoom)
        && ($trade === '' || $line['trade'] === $trade)
        && ($search === '' || mb_stripos(implode(' ', [$line['name'], $line['code'], $line['specification'], $line['trade'], $line['room'], $rooms->get($roomFor[$line['group']] ?? '')['name'] ?? '']), $search) !== false));
    $sections = $shown->groupBy(fn ($line) => $headings === 'trades' ? $line['trade'] : ($roomFor[$line['group']] ?? 'unassigned'));
    $included = $lines->where('included', true);
    $shownIncluded = $shown->where('included', true);
    $canAdd = $canEdit && $groups->isNotEmpty() && ($catalogue->isNotEmpty() || $categories->isNotEmpty() || $editorLine !== null);
    $addItemDialog = $canAdd ? 'boq-item' : 'boq-room';
    $groupChildren = $groups->groupBy('parent');
    $groupLines = $shown->groupBy('group');
    $visibleGroups = [];
    // Deletion affects the entire subtree, even when filters hide some items.
    $roomItemCounts = [];
    $calculatedRooms = [];
    foreach ($lines as $line) {
        $id = $line['group'];
        while ($id) {
            $roomItemCounts[$id] = ($roomItemCounts[$id] ?? 0) + 1;
            if ($line['calculation'] !== null) {
                $calculatedRooms[$id] = true;
            }
            $id = $groups->get($id)['parent'] ?? null;
        }
    }
    $groupCounts = [];
    $groupTotals = [];
    foreach ($shown as $line) {
        $id = $line['group'];
        while ($id) {
            $visibleGroups[$id] = true;
            $groupCounts[$id] = ($groupCounts[$id] ?? 0) + 1;
            $groupTotals[$id] = ($groupTotals[$id] ?? 0) + ($line['included'] ? ($line['result']['subtotal_minor'] ?? 0) : 0);
            $id = $groups->get($id)['parent'] ?? null;
        }
    }
    foreach ($groups as $group) {
        if (($selectedRoom ? ($roomFor[$group['group']] ?? null) === $selectedRoom : true) && $search === '' && $trade === '') {
            $visibleGroups[$group['group']] = true;
        }
    }
    $boqFilters = ['room' => $selectedRoom ?? '', 'trade' => $trade, 'headings' => $headings];
@endphp
@component('layouts.panel', [
    'panel' => $panel, 'account' => $account, 'title' => 'Bill of quantities', 'breadcrumbTitle' => 'BOQ Builder',
    'description' => implode(' · ', array_filter([$boq['name'], $boq['lead']['name'], $projectOverview['city']])),
    'boqContext' => $boqContext, 'heroScreen' => 'estimate',
])
    @slot('pageStatus')<span class="boq-page-status" data-boq-scope-status>{{ $saved !== null ? 'Saved revision' : $boqStage }}</span>@endslot
    @slot('pageActions')
        <a class="button" href="{{ route('workspace.boq.lead', $boq['lead_context']['url_reference'] ?? $boq['lead']['id']) }}"><x-icon name="layers" />Lead BOQs</a>
        @if($saved === null)
            <x-button type="button" data-dialog-open="boq-tools"><x-icon name="more" />More tools<x-icon name="chevron" /></x-button>
            @if($canEdit)
                @if($templates->isNotEmpty())
                    <x-button type="button" data-dialog-open="boq-apply-template"><x-icon name="template" />Apply template</x-button>
                @endif
                <x-button type="button" data-dialog-open="boq-room"><x-icon name="home" />Manage rooms</x-button>
                <x-button type="button" data-dialog-open="{{ $addItemDialog }}"><x-icon name="add" />Add BOQ item</x-button>
                @if($currentQuotationUrl)
                    <a class="button button-primary" href="{{ $currentQuotationUrl }}" data-boq-current-quote-link><x-icon name="file" />Open Quotation V{{ $currentQuotation->edition }}</a>
                @endif
            @endif
        @endif
    @endslot
    @if($saved !== null)
        @include('workspace.boq.saved-version')
    @else
    @if($projectCreated)
        <div class="notice boq-partial-notice" data-boq-project-created>
            <span><strong>The project is created.</strong> @if($activeLiveQuotation)Quotation V{{ $activeLiveQuotation->edition }} ({{ $activeLiveQuotation->number }}) is the final one for this client. @endif Changes made to this BOQ now stay inside the studio; no new quotation is prepared from it.</span>
            @if($activeLiveQuotationUrl)<a class="button" href="{{ $activeLiveQuotationUrl }}">View Quotation V{{ $activeLiveQuotation->edition }}</a>@endif
        </div>
    @elseif($canEdit && $isRevisingQuotation && $activeLiveQuotation && $currentQuotationUrl)
        <div class="notice boq-partial-notice" data-boq-revision-notice>
            <span><strong>Revising Quotation V{{ $activeLiveQuotation->edition }} ({{ $activeLiveQuotation->number }})</strong> · Edit rooms, items, quantities or rates below, then click <strong>{{ $convertQuotationLabel }}</strong>. {{ $liveQuotationNote }}</span>
            <a class="button" href="{{ $activeLiveQuotationUrl }}">View Quotation V{{ $activeLiveQuotation->edition }}</a>
        </div>
    @endif
    @if(! $boq['ready'])
        <div class="notice boq-partial-notice" data-boq-partial>
            <span>
                @if($groups->isEmpty())
                    Totals are partial. Add your first room (e.g. Living Room, Kitchen), then add and calculate BOQ items to convert to Quotation V{{ $nextQuotationEdition }}.
                @elseif($included->isEmpty())
                    Totals are partial. Add and calculate at least one included BOQ item before creating Quotation V{{ $nextQuotationEdition }}.
                @else
                    Totals are partial. Calculate the {{ count($boq['missing_calculations'] ?? []) }} pending {{ Str::plural('item', count($boq['missing_calculations'] ?? [])) }} below to convert into Quotation V{{ $nextQuotationEdition }}.
                @endif
                @if($activeLiveQuotation)
                    {{ $liveQuotationNote }}
                @endif
            </span>
            @if($canEdit && count($boq['missing_calculations'] ?? []) > 0)
                <form method="post" action="{{ route('workspace.boq.mutate', [$boq['scope'], 'calculate-pending']) }}" data-submit-once>
                    @include('workspace.boq.template-controls')
                    <x-button primary type="submit">Calculate {{ count($boq['missing_calculations']) }} pending {{ Str::plural('item', count($boq['missing_calculations'])) }}</x-button>
                </form>
            @elseif($canEdit && $groups->isEmpty())
                <div class="row">
                    @if($templates->isNotEmpty())
                        <x-button type="button" data-dialog-open="boq-apply-template"><x-icon name="template" />Apply template</x-button>
                    @endif
                    <x-button primary type="button" data-dialog-open="boq-room"><x-icon name="add" />Add first room</x-button>
                </div>
            @elseif($canEdit && $included->isEmpty())
                <div class="row">
                    @if($templates->isNotEmpty())
                        <x-button type="button" data-dialog-open="boq-apply-template"><x-icon name="template" />Apply template</x-button>
                    @endif
                    <x-button primary type="button" data-dialog-open="{{ $addItemDialog }}"><x-icon name="add" />Add BOQ item</x-button>
                </div>
            @endif
        </div>
    @elseif($canEdit && ! $projectCreated && ! $currentQuotationUrl && $activeLiveQuotation)
        <div class="notice boq-partial-notice" data-boq-ready-notice>
            <span><strong>Quotation V{{ $activeLiveQuotation->edition }} ({{ $activeLiveQuotation->number }}) is still active</strong> · {{ $liveQuotationNote }} Click <strong>{{ $convertQuotationLabel }}</strong> in the BOQ summary card when the BOQ is ready.</span>
            <a class="button" href="{{ $activeLiveQuotationUrl }}">View Quotation V{{ $activeLiveQuotation->edition }}</a>
        </div>
    @endif

    {{-- The item drawer and the project-details drawer list their own errors; every other refused action says why here. --}}
    @if($errors->any() && ! old('boq_editor') && ! old('boq_settings'))<div class="notice" role="alert" data-boq-errors><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif

    <div class="boq-builder stack"
        @if($canEdit) data-boq-pricing-url="{{ route('workspace.boq.mutate', [$boq['scope'], 'price-line']) }}"
            data-boq-revision="{{ $boq['revision'] }}" data-boq-item-drawer="{{ route('workspace.boq.item.drawer', $boq['scope']) }}" @endif>
        <x-kpi-cards aria-label="BOQ totals" :items="[
            ['label' => 'BOQ subtotal', 'value' => $money($totals['subtotal_minor']), 'note' => 'Before discount, charges and tax', 'icon' => 'receipt', 'aggregate' => 'subtotal_minor'],
            ['label' => 'Included items', 'value' => $included->count(), 'note' => 'Client-facing line items', 'icon' => 'layers'],
            ['label' => 'Rooms', 'value' => $rooms->count(), 'note' => 'Project spaces', 'icon' => 'home'],
            ['label' => 'Target budget', 'value' => $money($totals['budget_minor']), 'note' => 'Project guidance', 'icon' => 'chart', 'aggregate' => 'budget_minor'],
        ]" />

        <div class="boq-reference-layout">
        <x-card id="boq-estimate" title="Room-wise estimate" description="Flexible line-item pricing with quantity takeoff" class="client-directory boq-estimate">
            <x-slot:titleBadge><span class="boq-estimate-chip">Category / subcategory</span></x-slot:titleBadge>
            <x-slot:actions>
                <div class="row boq-estimate-actions">
                    <span class="boq-estimate-chip">{{ $shown->count() }} {{ Str::plural('line', $shown->count()) }} shown</span>
                    @if($selectedRoom || $search !== '' || $trade !== '' || $headings === 'trades')
                        @if($selectedRoom)<span class="boq-estimate-chip">{{ $rooms->get($selectedRoom)['name'] ?? 'Selected room' }}</span>@endif
                        <a class="button" href="{{ $scopeUrl }}#boq-estimate">Clear filters</a>
                    @endif
                    <x-button type="button" data-dialog-open="boq-item-filters"><x-icon name="filter" />Filters</x-button>
                    <a class="button" href="{{ route('workspace.boq.export', $friendlyScope) }}"><x-icon name="download" />CSV</a>
                    @can(\App\Domain\Identity\Permission::ViewBoq->value)
                        <a class="button boq-catalogue-button" href="{{ route('workspace.catalogue.index', ['scope' => $friendlyScope, 'room' => $selectedRoom]) }}"><x-icon name="book" />Rate library</a>
                    @endcan
                    @if($canEdit)
                        @if($canAdd || $groups->isEmpty())
                            <x-button primary type="button" data-dialog-open="{{ $addItemDialog }}"><x-icon name="add" />Add BOQ item</x-button>
                        @else
                            @can(\App\Domain\Identity\Permission::ViewBoq->value)
                                <a class="button button-primary" href="{{ route('workspace.taxonomy.index') }}"><x-icon name="add" />Add trade category</a>
                            @endcan
                        @endif
                    @endif
                </div>
            </x-slot:actions>
            <div class="table-scroll" role="region" aria-label="BOQ items" tabindex="0">
                <table class="boq-item-table">
                    <caption class="sr-only">BOQ items. Editable prices save when you leave the row or press Enter.</caption>
                    <colgroup>
                        <col class="boq-col-check"><col class="boq-col-item"><col class="boq-col-trade"><col class="boq-col-unit">
                        <col class="boq-col-quantity"><col class="boq-col-price"><col class="boq-col-price"><col class="boq-col-markup">
                        <col class="boq-col-rate"><col class="boq-col-amount"><col class="boq-col-actions">
                    </colgroup>
                    <thead><tr><th aria-label="Included"><x-icon name="material-check" /></th><th>Item &amp; specification</th><th>Trade</th><th>Unit</th><th>Qty</th><th>Material ₹</th><th>Labour ₹</th><th>Markup %</th><th>Sale rate</th><th>Line amount</th><th>Actions</th></tr></thead><tbody>
                    @if($headings === 'rooms' && $visibleGroups !== [])
                        @foreach($groupChildren->get('', collect()) as $group)
                            @include('workspace.boq.builder-group')
                        @endforeach
                        @if($lines->isEmpty())
                            <tr>
                                <td colspan="11">
                                    <x-empty-state title="No BOQ items added yet">Your rooms are ready. Click Add BOQ item or pick rates from your Rate library.</x-empty-state>
                                    @if($canEdit)
                                        <div class="row boq-empty-actions">
                                            <x-button primary type="button" data-dialog-open="{{ $addItemDialog }}"><x-icon name="add" />Add BOQ item</x-button>
                                            @if($templates->isNotEmpty())
                                                <x-button type="button" data-dialog-open="boq-apply-template"><x-icon name="template" />Apply template</x-button>
                                            @endif
                                            @can(\App\Domain\Identity\Permission::ViewBoq->value)
                                                <a class="button" href="{{ route('workspace.catalogue.index', ['scope' => $friendlyScope, 'room' => $selectedRoom]) }}"><x-icon name="book" />Browse Rate library</a>
                                            @endcan
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endif
                    @else
                    @forelse($sections as $id => $section)
                        <tr class="boq-group-row boq-group-trade"><td colspan="11"><div><x-icon name="layers" /><strong>{{ $headings === 'trades' ? $id : ($rooms->get($id)['name'] ?? 'Unassigned items') }}</strong><span>{{ $section->count() }} items</span><b data-boq-trade-total="{{ $id }}" data-boq-money="{{ $section->where('included', true)->sum('result.subtotal_minor') }}">{{ $money($section->where('included', true)->sum('result.subtotal_minor')) }}</b></div></td></tr>
                        @foreach($section->groupBy('subcategory') as $subcategory => $items)
                            @if($subcategory)
                                <tr class="boq-group-row boq-work-row"><td colspan="11"><div><span class="boq-tree-branch" aria-hidden="true"></span><strong>{{ $subcategory }}</strong><span>{{ $items->count() }} items</span></div></td></tr>
                            @endif
                            @foreach($items as $line)@include('workspace.boq.builder-line')@endforeach
                        @endforeach
                    @empty
                        <tr>
                            <td colspan="11">
                                @if($groups->isEmpty())
                                    <x-empty-state title="No rooms or BOQ items yet">Start by adding a room (such as Living Room, Kitchen or Bedroom) to organize your BOQ items.</x-empty-state>
                                    @if($canEdit)
                                        <div class="row boq-empty-actions">
                                            <x-button primary type="button" data-dialog-open="boq-room"><x-icon name="home" />Add first room</x-button>
                                            @if($templates->isNotEmpty())
                                                <x-button type="button" data-dialog-open="boq-apply-template"><x-icon name="template" />Apply BOQ template</x-button>
                                            @endif
                                        </div>
                                    @endif
                                @elseif($lines->isEmpty())
                                    <x-empty-state title="No BOQ items added yet">Click Add BOQ item or pick items from your Rate library.</x-empty-state>
                                    @if($canEdit)
                                        <div class="row boq-empty-actions">
                                            <x-button primary type="button" data-dialog-open="{{ $addItemDialog }}"><x-icon name="add" />Add BOQ item</x-button>
                                        </div>
                                    @endif
                                @else
                                    <x-empty-state title="No matching BOQ items">Choose another room or clear the active filters.</x-empty-state>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                    @endif
                </tbody></table>
            </div>
            <div class="table-footer"><span>Line amounts use saved measurement and rates before discount and GST</span><strong data-boq-visible-total>{{ $shownIncluded->count() }} active {{ \Illuminate\Support\Str::plural('line', $shownIncluded->count()) }} · {{ $money($shownIncluded->sum('result.subtotal_minor')) }}</strong></div>
            @if($canEdit)<p class="boq-pricing-status muted" role="status" data-boq-pricing-status hidden></p>@endif
        </x-card>
        <aside class="boq-reference-summary" aria-label="BOQ commercial summary">@include('workspace.boq.builder-summary')</aside>
        </div>
        @include('workspace.boq.builder-insights')
        @include('workspace.boq.builder-history')
    </div>
    <x-filter-drawer id="boq-item-filters" title="Filter BOQ items" :action="$scopeUrl.'#boq-estimate'" :filters="$boqFilters" :groups="[
        ['name' => 'room', 'label' => 'Space / room', 'options' => ['' => 'All spaces'] + $rooms->pluck('name', 'group')->all()],
        ['name' => 'trade', 'label' => 'Work category', 'options' => ['' => 'All work categories'] + $trades->mapWithKeys(fn ($name) => [$name => $name])->all()],
        ['name' => 'headings', 'label' => 'Heading style', 'options' => ['rooms' => 'Room & work groups', 'trades' => 'Category headings']],
    ]">
        <x-input id="boq-filter-search" name="search" type="search" label="Search BOQ items" :value="$search" maxlength="150" placeholder="Item, code, room…" />
    </x-filter-drawer>
    <x-drawer id="boq-tools" title="BOQ workspace tools" description="Templates, commercial charges, scope structure and quick estimate sharing.">
        @php
            $friendlyLeadRef = \App\Support\FriendlyUrl::ref($boq['lead_context']['url_reference'] ?? null, $boq['lead']['id'], $boq['lead']['name'] ?? null);
            $boqSummaryText = implode("\n", [
                'BOQ Summary: '.$boq['name'],
                'Client / Lead: '.$boq['lead']['name'],
                'Rooms: '.$rooms->count().' · Included items: '.$included->count(),
                'Subtotal: '.$money($totals['subtotal_minor']),
                'Grand total: '.$money($totals['grand_total_minor']),
            ]);
        @endphp
        <div class="context-drawer-stack">
            @if($canEdit)
                <section class="context-drawer-card">
                    <div class="context-drawer-head">
                        <strong>Reusable BOQ templates</strong>
                        <small class="muted">Import pre-built rooms &amp; items in one click, or save this BOQ for future leads.</small>
                    </div>
                    <div class="boq-tool-list">
                        <button type="button" class="boq-tool-card" data-dialog-open="boq-apply-template" @disabled($templates->isEmpty())>
                            <span class="boq-tool-icon" aria-hidden="true"><x-icon name="template" /></span>
                            <span class="boq-tool-copy">
                                <strong>Apply template</strong>
                                <small>{{ $templates->isEmpty() ? 'No published templates yet — create one in BOQ Templates' : 'Import rooms & standard items from '.$templates->count().' '.Str::plural('template', $templates->count()) }}</small>
                            </span>
                        </button>
                        @can(\App\Domain\Identity\Permission::ViewBoq->value)
                            <button type="button" class="boq-tool-card" data-dialog-open="boq-clone" @disabled($groups->isEmpty())>
                                <span class="boq-tool-icon" aria-hidden="true"><x-icon name="copy" /></span>
                                <span class="boq-tool-copy">
                                    <strong>Save as template</strong>
                                    <small>{{ $groups->isEmpty() ? 'Add rooms & items first to save as a template' : 'Save this BOQ structure as a reusable studio template' }}</small>
                                </span>
                            </button>
                        @endcan
                    </div>
                </section>

                <section class="context-drawer-card">
                    <div class="context-drawer-head">
                        <strong>Pricing settings &amp; scope structure</strong>
                        <small class="muted">Configure target budget, validity, extra fees and subgroup hierarchy.</small>
                    </div>
                    <div class="boq-tool-list">
                        <button type="button" class="boq-tool-card" data-dialog-open="boq-settings">
                            <span class="boq-tool-icon" aria-hidden="true"><x-icon name="receipt" /></span>
                            <span class="boq-tool-copy">
                                <strong>Budget &amp; additional charges</strong>
                                <small>Set target budget, quote validity date, design fee &amp; extra work tax</small>
                            </span>
                        </button>
                        <a class="boq-tool-card" href="{{ route('workspace.quotations.index', ['lead' => $friendlyLeadRef]) }}">
                            <span class="boq-tool-icon" aria-hidden="true"><x-icon name="file" /></span>
                            <span class="boq-tool-copy">
                                <strong>Lead quotations</strong>
                                <small>View all saved quotation versions &amp; client web links for {{ $boq['lead']['name'] }}</small>
                            </span>
                        </a>
                    </div>
                </section>
            @endif

            <section class="context-drawer-card">
                <div class="context-drawer-head">
                    <strong>Quick internal summary</strong>
                    <small class="muted">Copy or send a short text total ({{ $rooms->count() }} {{ Str::plural('room', $rooms->count()) }} · {{ $included->count() }} {{ Str::plural('item', $included->count()) }} · {{ $money($totals['grand_total_minor']) }}). For formal client proposals, publish BOQ &amp; generate a Quotation web link.</small>
                </div>
                @if($included->isEmpty())
                    <p class="muted">Add and calculate BOQ items first to share a summary.</p>
                @else
                    <div class="row">
                        <x-button type="button" :data-copy-text="$boqSummaryText"><x-icon name="copy" />Copy summary</x-button>
                        <a class="button client-whatsapp" href="https://wa.me/?text={{ rawurlencode($boqSummaryText) }}" target="_blank" rel="noopener noreferrer"><x-icon name="whatsapp" />WhatsApp summary</a>
                    </div>
                @endif
            </section>
        </div>
    </x-drawer>
    @if($canEdit)@include('workspace.boq.builder-drawers')@endif
    @endif
@endcomponent
