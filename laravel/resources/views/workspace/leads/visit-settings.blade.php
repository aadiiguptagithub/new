@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Site Visit Settings', 'description' => 'Configure strict role boundaries, assignment policy, and visit review access.'])
    <div class="sv-settings">
        <div class="stack sv-settings-stack">
            <x-card title="Role & Assignment Policy (Enforced)" description="Strict workspace rules so random roles cannot be assigned or access unauthorized sections.">
                <x-slot:actions><span class="sv-settings-badge"><x-icon name="shield" />Strict isolation ON</span></x-slot:actions>
                <div class="stack sv-settings-stack-tight">
                    <div class="sv-settings-note">
                        <x-icon name="calendar" />
                        <p><strong>CRM &amp; Leads (Sales):</strong> Can schedule site visits as <em>Unassigned</em> only. Cannot assign visitors, cannot view Site Visit table, and cannot access BOQ &amp; Quotations.</p>
                    </div>
                    <div class="sv-settings-note">
                        <x-icon name="user" />
                        <p><strong>Assignment (Site Visits Table only):</strong> Only <strong>Site Visitor Lead</strong> and <strong>Owner/Admin</strong> can assign visits — to a <strong>Site Visitor</strong>, or to the Owner/Admin. A lead has one open visit at a time. Sales, Estimator, Manager, and Viewer can never be assigned.</p>
                    </div>
                    <div class="sv-settings-note">
                        <x-icon name="location" />
                        <p><strong>On site:</strong> Start (GPS #1), Reached Site (GPS #2) and Final Submit (GPS #3) are done only by the assigned <strong>Site Visitor</strong>, or by the <strong>Owner/Admin</strong>. The visit must be confirmed with the client before Start. The <strong>Site Visitor Lead</strong> assigns, confirms, reschedules, cancels and reviews, but does not go on site.</p>
                    </div>
                </div>
            </x-card>

            <form method="post" action="{{ route('workspace.site-visits.settings.update') }}" class="sv-settings-form" data-submit-once>
                @csrf @method('PATCH')
                <input type="hidden" name="revision" value="{{ $revision }}">
                <x-card title="Visit Review Access" description="Site Visitor Lead and Owner/Admin can always approve or request follow-up on submitted visits. Custom roles with Review Site Visits permission can be added here.">
                    <x-slot:actions><span class="sv-settings-badge"><x-icon name="check" />Site Visitor Lead &amp; Owner locked</span></x-slot:actions>
                    @if($errors->any())<p class="field-error" role="alert">{{ $errors->first() }}</p>@endif
                    <fieldset class="sv-settings-roles">
                        <legend class="sr-only">Roles allowed to review submitted visits</legend>
                        @foreach($roles as $key => $label)
                            @php($alwaysOn = in_array($key, ['site_visitor_lead', 'owner'], true))
                            @if($alwaysOn)<input type="hidden" name="reviewer_roles[]" value="{{ $key }}">@endif
                            <label class="sv-settings-role">
                                <input type="checkbox" @if(! $alwaysOn) name="reviewer_roles[]" @endif value="{{ $key }}" @checked($alwaysOn || in_array($key, old('reviewer_roles', $settings['reviewer_roles']), true)) @disabled($alwaysOn)>
                                <span>
                                    <strong>{{ $label }}</strong>
                                    <small>{{ $key === 'site_visitor_lead' ? 'Primary Site Visit reviewer (always enabled)' : ($key === 'owner' ? 'Owner/Admin can review any visit (always enabled)' : 'Custom role with Site Visit Review permission') }}</small>
                                </span>
                                @if($alwaysOn)<span class="sv-settings-required">Always on</span>@endif
                            </label>
                        @endforeach
                    </fieldset>
                    <div class="sv-settings-note"><x-icon name="shield" /><p><strong>Sales, Estimator, Manager, Site Visitor, and Viewer</strong> are excluded from review access automatically. Nobody approves their own visit while another reviewer is there. Manage custom role permissions in <a href="{{ route('workspace.team.index') }}">Team &amp; Roles</a>.</p></div>
                    <div class="sv-settings-footer"><span>Applies to all submitted site visits in this workspace.</span><x-button primary>Save settings</x-button></div>
                </x-card>
            </form>
        </div>

        <aside class="sv-settings-help" aria-label="Visit workflow">
            <h2>How Site Visits work</h2>
            <ol>
                <li><span>1</span><div><strong>Schedule in CRM / Leads</strong><p>Sales schedules a visit (date, time &amp; address). It enters Site Visits as <em>Unassigned</em>.</p></div></li>
                <li><span>2</span><div><strong>Assign in Site Visits</strong><p>Site Visitor Lead (or Owner/Admin) assigns the visit to an active <strong>Site Visitor</strong>. Owner/Admin can also take a visit themselves.</p></div></li>
                <li><span>3</span><div><strong>Confirm → Start → Reached → Submit</strong><p>Pre-visit confirmation, then mandatory 3-point GPS capture on Start, Reached Site, and Final Submit.</p></div></li>
                <li><span>4</span><div><strong>Review</strong><p>Site Visitor Lead (or Owner/Admin) verifies GPS coordinates on Google Maps, photos, and questionnaires, then approves or requests follow-up.</p></div></li>
            </ol>
        </aside>
    </div>
@endcomponent
