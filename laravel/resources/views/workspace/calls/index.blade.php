@use('App\Support\DisplayTime')
@use('App\Support\FriendlyUrl')
@php
    $chips = [
        'all' => 'All',
        'missed' => 'Missed',
        'incoming' => 'Incoming',
        'outgoing' => 'Outgoing',
        'manual' => 'Manual',
    ];
    $chipUrl = static fn (string $key): string => route('workspace.calls.index', array_filter([
        'filter' => $key === 'all' ? null : $key,
        'date' => $selectedDate,
    ], fn ($v) => $v !== null && $v !== ''));
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Calls', 'description' => 'Manual call outcomes and synced Android device calls, newest first.'])
    <div class="stack" data-calls-page>
        <div class="calls-list-chips" role="navigation" aria-label="Filter calls">
            @foreach($chips as $key => $label)
                <a
                    href="{{ $chipUrl($key) }}"
                    class="m-chip {{ $filter === $key ? 'is-active' : '' }}"
                    @if($filter === $key) aria-current="true" @endif
                >
                    <span>{{ $label }}</span>
                    @if($key === 'missed')
                        <span class="ld-count-chip {{ $missedCount > 0 ? 'is-overdue' : '' }}" data-missed-count>{{ $missedCount }}</span>
                    @endif
                </a>
            @endforeach
        </div>

        <form method="get" action="{{ route('workspace.calls.index') }}" class="row" style="gap: 8px; align-items: center; flex-wrap: wrap;">
            @if($filter !== 'all')
                <input type="hidden" name="filter" value="{{ $filter }}">
            @endif
            <label class="field" style="flex: 1 1 160px; margin: 0;">
                <span class="sr-only">Filter by date (IST)</span>
                <input type="date" name="date" value="{{ $selectedDate ?? '' }}" aria-label="Filter by date">
            </label>
            <x-button type="submit">Apply date</x-button>
            @if($selectedDate)
                <a class="button" href="{{ route('workspace.calls.index', $filter === 'all' ? [] : ['filter' => $filter]) }}">Clear</a>
            @endif
        </form>

        @if($calls->isEmpty())
            <div class="card">
                <div class="card-body">
                    <div class="ld-empty-box" data-calls-empty>
                        No calls found{{ $filter !== 'all' ? ' for “'.$chips[$filter].'”' : '' }}{{ $selectedDate ? ' on '.$selectedDate : '' }}.
                    </div>
                </div>
            </div>
        @else
            <div class="stack" style="gap: 8px;" data-calls-list>
                @foreach($calls as $row)
                    @php
                        $isManual = $row->source_kind === 'manual';
                        $details = $isManual ? (json_decode((string) ($row->details ?? '{}'), true) ?: []) : [];
                        $disposition = $isManual ? ($details['disposition'] ?? $details['connection'] ?? 'Call logged') : ucfirst((string) $row->direction);
                        $durationSec = (int) ($row->duration_sec ?? 0);
                        $durationLabel = $durationSec >= 60
                            ? sprintf('%dm %ds', intdiv($durationSec, 60), $durationSec % 60)
                            : $durationSec.'s';
                        $leadRef = $row->lead_public_id
                            ? ($row->lead_url_reference ?: FriendlyUrl::id($row->lead_public_id, $row->lead_name ?: 'lead'))
                            : null;
                        $isAmbiguous = ! $isManual && $row->lead_public_id === null;
                        $tone = $isManual
                            ? 'info'
                            : (in_array($row->direction, ['incoming', 'outgoing'], true) ? 'success' : ($row->direction === 'missed' ? 'danger' : 'warning'));
                    @endphp
                    <article class="calls-list-card" data-call-source="{{ $row->source_kind }}" data-call-direction="{{ $row->direction ?? 'manual' }}">
                        <div class="calls-list-card-head">
                            <div style="min-width: 0;">
                                @if($leadRef)
                                    <a href="{{ route('workspace.leads.conversations', $leadRef) }}" style="font-weight: 600; color: var(--ink); text-decoration: none;">
                                        {{ $row->lead_name }}
                                    </a>
                                @elseif($isAmbiguous)
                                    <strong>Ambiguous call (multiple leads)</strong>
                                @else
                                    <strong>{{ $row->phone ?: 'Unknown number' }}</strong>
                                @endif
                            </div>
                            <div class="calls-list-badges">
                                <x-badge :tone="$isManual ? 'info' : 'warning'">{{ $isManual ? 'Manual' : 'Synced' }}</x-badge>
                                <x-badge :tone="$tone">{{ $disposition }}</x-badge>
                            </div>
                        </div>

                        <div class="calls-list-meta">
                            <time>{{ DisplayTime::format($row->event_at, 'd M, g:i a') }} IST</time>
                            @if(! $isManual)
                                · {{ $durationLabel }}
                            @endif
                            @if($row->phone)
                                · {{ $row->phone }}
                            @endif
                            @if($row->actor_name)
                                · {{ $row->actor_name }}
                            @endif
                            @php
                                $simLabel = $isManual || $row->sim_slot === null
                                    ? null
                                    : match ((int) $row->sim_slot) {
                                        0 => 'SIM 1',
                                        1 => 'SIM 2',
                                        default => null,
                                    };
                            @endphp
                            @if($simLabel !== null)
                                · <span style="white-space: nowrap;">{{ $simLabel }}</span>
                            @endif
                        </div>

                        @if($isManual && ! empty($row->body))
                            <p class="calls-list-remark">{{ $row->body }}</p>
                        @endif
                    </article>
                @endforeach
            </div>

            <div>
                {{ $calls->links() }}
            </div>
        @endif
    </div>
@endcomponent
