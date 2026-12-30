{{-- What is connected, what is not, what happens without it and how to connect it. See MetaChecklist. --}}
@php
    $states = ['ok' => ['Connected', 'check'], 'todo' => ['To do', 'forward'], 'warn' => ['Problem', 'warning'], 'off' => ['Optional', 'add']];
    $firstOpen = collect($checklist['needed'])->search(fn (array $row): bool => $row['state'] !== 'ok' && $row['state'] !== 'off');
@endphp
<x-card title="What is connected" description="Open a line to see what happens without it and how to connect it." data-meta-checklist>
    <div class="intg-health-banner {{ $checklist['ready'] ? 'is-ok' : 'is-warn' }}" role="status">
        <span class="intg-status-dot {{ $checklist['ready'] ? 'is-connected' : 'is-attention' }}" aria-hidden="true"></span>
        <strong>{{ $checklist['headline'] }}</strong>
    </div>
    <div class="intg-setup-groups">
        @foreach(['needed' => 'Needed', 'extra' => $checklist['extra_title']] as $group => $groupTitle)
            <section>
                <h3 class="intg-label-sm">{{ $groupTitle }}</h3>
                @foreach($checklist[$group] as $index => $row)
                    @if($row['without'] === '')
                        <div class="intg-setup-row intg-setup-line is-{{ $row['state'] }}">
                            <span class="intg-step-badge"><x-icon :name="$row['state'] === 'ok' ? 'check' : 'close'" /></span>
                            <span class="intg-setup-what"><strong>{{ $row['name'] }}</strong><small>{{ $row['now'] }}</small></span>
                            <span class="intg-setup-state">{{ $row['state'] === 'ok' ? 'On' : 'Off' }}</span>
                        </div>
                        @continue
                    @endif
                    <details class="intg-setup-row is-{{ $row['state'] }}" @if($group === 'needed' && $index === $firstOpen) open @endif>
                        <summary class="intg-setup-line">
                            <span class="intg-step-badge"><x-icon :name="$states[$row['state']][1]" /></span>
                            <span class="intg-setup-what"><strong>{{ $row['name'] }}</strong><small>{{ $row['now'] }}</small></span>
                            <span class="intg-setup-state">{{ $states[$row['state']][0] }}</span>
                        </summary>
                        <div class="intg-setup-more">
                            <p><strong>Without it:</strong> {{ $row['without'] }}</p>
                            @if($row['how'] !== [])
                                <ol>
                                    @foreach($row['how'] as $step)
                                        <li>{{ $step }}</li>
                                    @endforeach
                                </ol>
                            @endif
                            @if($row['link'])
                                <a class="button" href="{{ $row['link']['url'] }}" @if(! str_starts_with($row['link']['url'], url('/'))) target="_blank" rel="noopener noreferrer" @endif>{{ $row['link']['label'] }}</a>
                            @endif
                        </div>
                    </details>
                @endforeach
            </section>
        @endforeach
    </div>
</x-card>
