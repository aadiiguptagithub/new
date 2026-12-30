@php
    $choices = \App\Domain\Crm\LeadDirectoryFilters::OPTIONS;
    $outcomes = \App\Http\Controllers\Workspace\LeadActivityController::V61_OUTCOMES;
    $labels = array_keys($outcomes['Connected'] + $outcomes['Not connected']);
    $choices['disposition'] = ['Latest outcome', array_combine($labels, $labels)];
    $primary = [];
    foreach ($groups as $group) {
        if (empty($group['remote'])) {
            $primary[] = $group['name'];
            $choices[$group['name']] = [$group['label'], $group['options']];
        }
    }
    $sections = [
        'Source, status & owner' => ['group', $primary],
        'Lead & pipeline' => ['layers', ['contact', 'submissions', 'assignment', 'stage']],
        'Calls & activity' => ['phone', ['calls', 'call_status', 'disposition', 'work_state', 'remark_state']],
        'Schedule & conversion' => ['chart', ['follow_up', 'visit_state', 'boq_state', 'quotation', 'converted']],
        'Date ranges (IST)' => ['calendar', []],
    ];
@endphp
<label class="lf-search">
    <x-icon name="search" />
    <input name="search" aria-label="Search leads" maxlength="120" type="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search by name, email or phone" />
</label>
@foreach($sections as $heading => [$icon, $keys])
    <details class="lead-filter-block" @if($loop->first) open @endif>
        <summary>
            <span class="lf-icon"><x-icon :name="$icon" /></span>
            <span>{{ $heading }}</span>
            <span class="lf-count" hidden></span>
            <x-icon name="chevron" class="lf-chevron" />
        </summary>
        <div class="lf-content">
            @if($keys)
                <div class="lead-filter-grid">
                    @foreach($keys as $key)
                        @php [$caption, $values] = $choices[$key]; @endphp
                        <label class="field">{{ $caption }}
                            <select name="{{ $key }}">
                                @if(!array_key_exists('', $values))<option value="">All</option>@endif
                                @foreach($values as $value => $label)
                                    <option value="{{ $value }}" @selected(($filters[$key] ?? '') === (string) $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                    @if(in_array('remark_state', $keys))
                        <x-input name="remark" id="lead-filter-remark" label="Remark contains" type="search" maxlength="150" :value="$filters['remark'] ?? ''" placeholder="Latest remark" />
                    @endif
                </div>
                @if($loop->first)
                    <x-input id="lead-website-page" name="website_page" label="Website page" type="search" :value="$filters['website_page'] ?? ''" maxlength="300" placeholder="Enter a page URL" />
                    @foreach($groups as $group)
                        @if($group['remote'] ?? false)
                            @include('components.filter-chip-group', ['id' => 'lead-filters'])
                        @endif
                    @endforeach
                @endif
            @else
                @foreach(\App\Domain\Crm\LeadDirectoryFilters::DATES as $key => $label)
                    <fieldset data-lead-range>
                        <legend>{{ $label }}</legend>
                        <div class="lead-filter-grid">
                            <label class="field">From<input type="date" name="{{ $key }}_from" value="{{ $filters[$key.'_from'] ?? '' }}"></label>
                            <label class="field">To<input type="date" name="{{ $key }}_to" value="{{ $filters[$key.'_to'] ?? '' }}"></label>
                        </div>
                    </fieldset>
                @endforeach
            @endif
        </div>
    </details>
@endforeach
