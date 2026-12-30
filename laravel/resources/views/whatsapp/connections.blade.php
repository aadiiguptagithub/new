@use('App\Support\DisplayTime')
@php
    $order = ['attention' => 0, 'connecting' => 1];
    $channels = collect($channels)->sortBy(fn ($channel) => $order[$channel['status']] ?? 2)->values();
    $count = $channels->countBy('status');
    $apiNumbers = $channels->where('type', 'official')->count();
    $limitOf = fn (array $channel): string => match (true) { $channel['daily_limit'] === null => 'Not known', $channel['unlimited'] => 'No limit', default => number_format($channel['daily_limit']) };
    $leadModes = ['ask' => 'Review new chats first', 'auto' => 'Every new chat is a lead', 'default' => 'Workspace default ('.($defaultLeadMode === 'auto' ? 'lead' : 'review').')'];
    // A kind that cannot be added right now opens a dialog with the reason instead.
    $blocked = [
        'official' => match (true) {
            ! $allowance['official']['included'] => ['Business API is not in your plan', 'Your plan does not include the WhatsApp Business API. A larger plan adds official numbers with templates and campaigns.', true],
            $allowance['official']['full'] => ['Number limit reached', 'Your plan allows '.$allowance['official']['limit'].' Business API '.Str::plural('number', $allowance['official']['limit']).', and all of them are in use. Disconnect one, or choose a larger plan.', true],
            default => null,
        },
        'qr' => match (true) {
            ! $allowance['qr']['included'] => ['QR numbers are not in your plan', 'Your plan does not include personal WhatsApp numbers. A larger plan lets you link phones with a QR code.', true],
            ! $bridge => ['QR linking is not ready', 'Not set up on this server yet. Ask the person who runs it to start the link service.', false],
            $allowance['qr']['full'] => ['Number limit reached', 'Your plan allows '.$allowance['qr']['limit'].' QR '.Str::plural('number', $allowance['qr']['limit']).', and all of them are in use. Disconnect one, or choose a larger plan.', true],
            default => null,
        },
    ];
    $openApi = $blocked['official'] ? 'wa-blocked-official' : 'wa-connect';
    $openQr = $blocked['qr'] ? 'wa-blocked-qr' : 'wa-link';
@endphp
<x-wa.page :panel="$panel" :account="$account" :in-plan="$inPlan" script="connect" title="Connections" help="Link as many numbers as your plan allows. Each one has its own chats, staff and settings.">
    <x-slot:actions>
        @if($apiNumbers && $allowance['official']['included'])<x-wa.button variant="ghost" icon="refresh" data-wa-action="POST templates/sync" data-wa-busy="Syncing…" data-wa-done="Templates are up to date">Sync templates</x-wa.button>@endif
        <x-wa.button :variant="$bridge ? 'outline' : 'primary'" icon="shield" :data-dialog-open="$openApi">Add API number</x-wa.button>
        <x-wa.button :variant="$bridge ? 'primary' : 'outline'" icon="qr" :data-dialog-open="$openQr">Link by QR code</x-wa.button>
    </x-slot>
    <x-slot:extras>@include('whatsapp.connect-dialogs')<x-wa.confirm /></x-slot>

    <section class="wa-table wa-num-table" aria-labelledby="wa-numbers-title">
        <div class="wa-table-frame">
            <header class="wa-list-head">
                <h2 id="wa-numbers-title">Numbers<span class="wa-count">{{ $channels->count() }}</span></h2>
                @if($channels->isNotEmpty())
                    <ul class="wa-list-facts" aria-label="Summary">
                        <li data-tone="success">{{ $count['connected'] ?? 0 }} connected</li>
                        @if($count['attention'] ?? 0)<li data-tone="danger">{{ $count['attention'] }} {{ $count['attention'] === 1 ? 'needs' : 'need' }} attention</li>@endif
                        <li>{{ number_format($today['received']) }} received and {{ number_format($today['sent']) }} sent today</li>
                    </ul>
                @endif
            </header>
            @if($channels->isEmpty())
                <x-wa.empty-state icon="phone" title="Connect your first number" :text="$bridge ? 'Link a phone with a QR code in a minute, or add an official WhatsApp Business API number for templates and campaigns.' : 'Add your official WhatsApp Business API number. Chats then show here and on the page of every lead.'">
                    <div class="wa-inline"><x-wa.button :variant="$bridge ? 'outline' : 'primary'" icon="shield" :data-dialog-open="$openApi">Add API number</x-wa.button><x-wa.button :variant="$bridge ? 'primary' : 'outline'" icon="qr" :data-dialog-open="$openQr">Link by QR code</x-wa.button></div>
                </x-wa.empty-state>
            @else
                <div class="wa-table-scroll" role="region" aria-label="Numbers table" tabindex="0">
                    <table role="table">
                        <thead role="rowgroup"><tr role="row">@foreach(['Number' => '', 'Type' => 'wa-num-type', 'Status' => '', 'New chats' => '', 'Staff' => 'wa-num-staff'] as $column => $class)<th role="columnheader" scope="col" class="{{ $class }}">{{ $column }}</th>@endforeach<th role="columnheader" scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                        <tbody role="rowgroup">
                            @foreach($channels as $channel)
                                @php($id = $channel['public_id'])
                                @php($linked = $channel['type'] === 'qr')
                                @php($allowed = $linked ? $allowance['qr']['included'] && $bridge : $allowance['official']['included'])
                                @php($manage = 'wa-manage-'.$loop->index)
                                <tr role="row" data-wa-number data-status="{{ $channel['status'] }}" @if($loop->last) data-last @endif>
                                    <x-wa.cell head label="Number">
                                        <span class="wa-num"><span class="wa-num-icon" data-type="{{ $channel['type'] }}"><x-icon :name="$linked ? 'qr' : 'shield'" /></span>
                                            <span><span class="wa-num-name"><button type="button" class="wa-row-link" data-dialog-open="{{ $manage }}">{{ $channel['name'] }}</button>@if($channel['is_default'])<span class="wa-tag">Default</span>@endif</span><small>{{ $channel['phone'] ?? ($linked ? 'Not scanned yet' : 'Number not known yet') }}<span class="wa-num-kind">, {{ $linked ? 'QR linked' : 'Business API' }}</span></small></span>
                                        </span>
                                    </x-wa.cell>
                                    <x-wa.cell label="Type" class="wa-num-type">{{ $linked ? 'QR linked' : 'Business API' }}<small class="wa-num-sub">{{ $channel['verified_name'] ?? ($linked ? 'Personal or Business app' : 'Official number') }}</small></x-wa.cell>
                                    <x-wa.cell label="Status">
                                        <x-wa.status-pill :status="$channel['status']" />
                                        <small class="wa-num-note" @if($channel['last_error']) data-tone="danger" title="{{ $channel['last_error'] }}" @endif>{{ match (true) {
                                            (bool) $channel['last_error'] => $channel['last_error'],
                                            $channel['status'] === 'paused' => 'Messages arrive, sending is stopped',
                                            $channel['status'] === 'connecting' => $linked ? 'Waiting for the scan' : 'Setup is not finished',
                                            $linked => 'Chats only, no templates',
                                            default => ($channel['quality'] ? $channel['quality'].' quality, ' : '').number_format($channel['sent_today']).($channel['daily_limit'] === null || $channel['unlimited'] ? '' : ' of '.number_format($channel['daily_limit'])).' sent today',
                                        } }}</small>
                                    </x-wa.cell>
                                    <x-wa.cell label="New chats"><select class="wa-select wa-select-sm" aria-label="New chats on {{ $channel['name'] }}" autocomplete="off" data-wa-quick-lead="{{ $id }}">@foreach($leadModes as $value => $label)<option value="{{ $value }}" @selected($channel['lead_mode'] === $value)>{{ $label }}</option>@endforeach</select></x-wa.cell>
                                    <x-wa.cell label="Staff" class="wa-num-staff"><button type="button" class="wa-avatars wa-staff-button" data-dialog-open="{{ $manage }}" data-wa-open-tab="1" aria-label="Staff access of {{ $channel['name'] }}: {{ implode(', ', array_column($channel['staff'], 'name')) ?: 'nobody yet' }}">@forelse(array_slice($channel['staff'], 0, 3) as $person)<x-wa.avatar :name="$person['name']" size="xs" />@empty<span class="wa-staff-none">Add staff</span>@endforelse @if(count($channel['staff']) > 3)<span class="wa-avatar" data-size="xs" data-more aria-hidden="true">+{{ count($channel['staff']) - 3 }}</span>@endif</button></x-wa.cell>
                                    <x-wa.cell label="Actions" class="wa-cell-actions">
                                        @if($channel['status'] === 'paused')<x-wa.button size="sm" icon="play" data-wa-action="POST connections/{{ $id }}/resume" data-wa-done="{{ $channel['name'] }} resumed">Resume</x-wa.button>
                                        @elseif($allowed && in_array($channel['status'], ['attention', 'connecting'], true))
                                            @if($linked)<x-wa.button size="sm" :icon="$channel['status'] === 'attention' ? 'refresh' : 'qr'" data-dialog-open="wa-link" data-wa-link="{{ $id }}">{{ $channel['status'] === 'attention' ? 'Reconnect' : 'Show QR' }}</x-wa.button>
                                            @else<x-wa.button size="sm" :icon="$channel['status'] === 'attention' ? 'refresh' : 'forward'" data-dialog-open="wa-connect" data-wa-channel="{{ $id }}" data-wa-step="{{ $channel['status'] === 'attention' ? 0 : 1 }}">{{ $channel['status'] === 'attention' ? 'Reconnect' : 'Finish setup' }}</x-wa.button>@endif
                                        @endif
                                        <x-wa.row-menu :id="'wa-number-menu-'.$loop->index" :label="'Actions for '.$channel['name']">
                                            <button type="button" data-dialog-open="{{ $manage }}"><x-icon name="settings" />Settings and staff</button>
                                            @if($allowed && ! $linked)
                                                <button type="button" data-dialog-open="wa-connect" data-wa-channel="{{ $id }}" data-wa-step="2"><x-icon name="refresh" />Test connection</button>
                                                <button type="button" data-dialog-open="wa-connect" data-wa-channel="{{ $id }}" data-wa-step="1"><x-icon name="link" />Webhook details</button>
                                                <button type="button" data-dialog-open="wa-connect" data-wa-channel="{{ $id }}" data-wa-step="0"><x-icon name="edit" />Replace credentials</button>
                                            @endif
                                            @unless($linked)<a href="{{ route('workspace.whatsapp.templates') }}"><x-icon name="template" />Templates</a>@endunless
                                            <hr>
                                            <button type="button" data-wa-action="POST connections/{{ $id }}/default" data-wa-done="{{ $channel['name'] }} is the default number" @disabled($channel['is_default'])><x-icon name="bookmark" />Set as default</button>
                                            @if($channel['status'] === 'connected')<button type="button" data-wa-action="POST connections/{{ $id }}/pause" data-wa-done="{{ $channel['name'] }} paused"><x-icon name="pause" />Pause number</button>@endif
                                            <hr>
                                            <button type="button" class="wa-menu-danger" data-dialog-open="wa-confirm" data-wa-ask-title="Disconnect {{ $channel['name'] }}?" data-wa-ask-text="{{ $linked ? 'New messages to '.($channel['phone'] ?? 'this number').' stop arriving here and the link is removed from the phone. Past chats stay.' : 'New messages to '.($channel['phone'] ?? 'this number').' stop arriving here and its access token is deleted. Running campaigns are paused. Past chats stay.' }}" data-wa-ask-no="Keep connected" data-wa-ask-yes="Disconnect" data-wa-ask-action="POST connections/{{ $id }}/disconnect" data-wa-ask-done="{{ $channel['name'] }} disconnected"><x-icon name="ban" />Disconnect</button>
                                        </x-wa.row-menu>
                                    </x-wa.cell>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    <div class="wa-pair">
        <section class="wa-card wa-tile" aria-labelledby="wa-leads-title">
            <header><h2 id="wa-leads-title">New people who message you</h2><p>What happens when someone writes for the first time.</p></header>
            <x-wa.switch id="wa-default-leads" label="Add them to leads automatically" hint="Off: a teammate reviews each new chat and decides." autocomplete="off" data-wa-default-leads :checked="$defaultLeadMode === 'auto'" />
            @php($following = $channels->where('lead_mode', 'default')->count())
            <p class="wa-hint">{{ match (true) {
                $channels->isEmpty() => 'New numbers follow this switch until you choose something else for them.',
                $following === 0 => 'Every number has its own choice right now. Pick “Workspace default” in the table to follow this switch.',
                $following === $channels->count() => 'All numbers follow this switch.',
                default => $following.' of '.$channels->count().' numbers '.($following === 1 ? 'follows' : 'follow').' this switch. The others have their own choice in the table.',
            } }}</p>
        </section>
        <section class="wa-card wa-tile" aria-labelledby="wa-plan-title">
            <header><h2 id="wa-plan-title">Your plan</h2><a href="{{ route('workspace.account.billing') }}">{{ $blocked['official'] || $blocked['qr'] ? 'See larger plans' : 'Plan & Billing' }}</a></header>
            <ul class="wa-meters">
                @foreach(['official' => ['shield', 'Business API numbers', 'Chats, templates and campaigns'], 'qr' => ['qr', 'QR linked phones', 'One-to-one chats']] as $kind => [$icon, $label, $what])
                    @php($plan = $allowance[$kind])
                    <li @if($plan['included'] && $plan['full']) data-full @endif>
                        <x-icon :name="$icon" />
                        <div>
                            <p><strong>{{ $label }}</strong>@if($plan['included'])<span>{{ number_format($plan['used']) }} of {{ number_format($plan['limit']) }}</span>@else<span class="wa-tag">Not in your plan</span>@endif</p>
                            @if($plan['included'])<progress max="{{ $plan['limit'] }}" value="{{ min($plan['used'], $plan['limit']) }}" aria-label="{{ $label }} used"></progress>@endif
                            <small>{{ $plan['included'] && $plan['full'] ? 'All numbers of your plan are in use' : $what }}</small>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>

    @foreach($channels as $channel)
        @php($key = 'wa-manage-'.$loop->index)
        @php($members = array_column($channel['staff'], 'public_id'))
        @php($linked = $channel['type'] === 'qr')
        <x-wa.sheet :id="$key" :title="$channel['name']" :description="$channel['phone']" class="wa-sheet-slim">
            <div data-wa-tabs>
                <div class="wa-segments" role="tablist" aria-label="Number settings">
                    @foreach(['Overview', 'Staff access', 'Settings'] as $tab)<button type="button" role="tab" id="{{ $key }}-tab-{{ $loop->index }}" aria-controls="{{ $key }}-panel-{{ $loop->index }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" @if(! $loop->first) tabindex="-1" @endif>{{ $tab }}</button>@endforeach
                </div>
                <div role="tabpanel" id="{{ $key }}-panel-0" aria-labelledby="{{ $key }}-tab-0" class="wa-stack">
                    @if($channel['last_error'])<div class="wa-warning"><x-icon name="warning" /><p>{{ $channel['last_error'] }}</p></div>@endif
                    <dl class="wa-rows">
                        <div><dt>Status</dt><dd><x-wa.status-pill :status="$channel['status']" /></dd></div>
                        <div><dt>Connection</dt><dd>{{ $linked ? 'Linked with a QR code' : 'WhatsApp Business API' }}</dd></div>
                        <div><dt>Name shown to contacts</dt><dd>{{ $channel['verified_name'] ?? 'Not known' }}</dd></div>
                        <div><dt>Last activity</dt><dd>{{ $channel['last_activity_at'] ? DisplayTime::format($channel['last_activity_at'], 'd M Y, g:i a') : 'No messages yet' }}</dd></div>
                        @unless($linked)
                            <div><dt>Quality</dt><dd>{{ $channel['quality'] ?? 'Not rated yet' }}</dd></div>
                            <div><dt>Daily campaign limit</dt><dd>{{ $limitOf($channel) }}</dd></div>
                            <div><dt>Phone number ID</dt><dd>{{ $channel['phone_number_id'] }}</dd></div>
                            <div><dt>Business account ID</dt><dd>{{ $channel['waba_id'] }}</dd></div>
                        @endunless
                    </dl>
                </div>
                <div role="tabpanel" id="{{ $key }}-panel-1" aria-labelledby="{{ $key }}-tab-1" class="wa-stack" hidden>
                    <p class="wa-hint">Only the people switched on can read and reply to chats on this number. Chats of people you switch off become unassigned.</p>
                    <div class="wa-switches">@foreach($staff as $person)<x-wa.switch :id="$key.'-staff-'.$loop->index" :label="$person['name']" :value="$person['public_id']" data-wa-staff :checked="in_array($person['public_id'], $members, true)" />@endforeach</div>
                </div>
                <div role="tabpanel" id="{{ $key }}-panel-2" aria-labelledby="{{ $key }}-tab-2" class="wa-stack" hidden>
                    <x-wa.field :id="$key.'-name'" label="Connection name" name="name" maxlength="60" :value="$channel['name']" hint="Your team sees this name in chats and campaigns." />
                    <x-wa.field :id="$key.'-assignee'" label="Give new chats to" as="select" class="wa-select" name="default_assignee"><option value="">Nobody, leave unassigned</option>@foreach($staff as $person)<option value="{{ $person['public_id'] }}" @selected($person['public_id'] === $channel['default_assignee'])>{{ $person['name'] }}</option>@endforeach</x-wa.field>
                    <x-wa.field :id="$key.'-leads'" label="New chats" as="select" class="wa-select" name="lead_mode" hint="Review: staff decide in the chat whether a contact is a lead.">@foreach($leadModes as $value => $label)<option value="{{ $value }}" @selected($channel['lead_mode'] === $value)>{{ $label }}</option>@endforeach</x-wa.field>
                </div>
            </div>
            <x-slot:footer><x-wa.button data-dialog-close>Cancel</x-wa.button><x-wa.button variant="primary" data-wa-save-number="{{ $channel['public_id'] }}">Save changes</x-wa.button></x-slot>
        </x-wa.sheet>
    @endforeach
</x-wa.page>
