@use('App\Domain\Entitlements\PlanPrice')
@use('App\Domain\Identity\Panel')
@use('App\Support\DisplayTime')
@use('App\Support\ReadableId')
@php
    $isWorkspace = $panel === Panel::Workspace;
    $tasksList = $dueTasks ?? collect();
    $opensList = $quoteOpens ?? collect();
    $pendingPayments = $pendingPayments ?? collect();
    $pendingRefunds = $pendingRefunds ?? collect();
    $renewalsDue = $renewalsDue ?? collect();
    $topbarItems = $topbarNotifications ?? [];
    $sig = \App\Support\PanelNotifications::signature($topbarItems);
    $resolvedTenantId = $isWorkspace ? (request()->attributes->get('membership')->tenant_id ?? session('tenant_id')) : null;
    $isAllRead = \App\Support\PanelNotifications::isRead($topbarItems, session(\App\Support\PanelNotifications::seenKey($panel, $resolvedTenantId)));
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'Notifications & Activity',
    'description' => $isWorkspace
        ? 'Live announcements, due tasks & site visits, client quotation opens, and active support conversations.'
        : 'Open customer support conversations, pending finance verifications, and 7-day renewals.',
])
    @slot('pageActions')
        @if($sig !== '' && ! $isAllRead)
            <form method="post" action="{{ route($panel->value.'.notifications.read') }}">
                @csrf
                <input type="hidden" name="signature" value="{{ $sig }}">
                <x-button><x-icon name="check" />Mark all as read</x-button>
            </form>
        @elseif(! empty($notificationsReadAt))
            <x-badge tone="success">Read {{ DisplayTime::format($notificationsReadAt, 'd M, g:i a', true) }}</x-badge>
        @endif
        @if($isWorkspace)
            <a class="button" href="{{ route('workspace.announcements.support') }}"><x-icon name="megaphone" />All announcements</a>
            @if($canSupport)
                <a class="button" href="{{ route('workspace.tickets.support') }}"><x-icon name="message" />Support inbox</a>
            @endif
            @if($canLeads ?? false)
                <a class="button button-primary" href="{{ route('workspace.work.friendly') }}"><x-icon name="clock" />Today's Work</a>
            @endif
        @elseif($canSupport)
            <a class="button button-primary" href="{{ route('platform.tickets.index') }}"><x-icon name="message" />Support inbox</a>
        @endif
    @endslot

    @if($isWorkspace)
        <x-kpi-cards :items="[
            ['label' => 'Tasks & visits due', 'value' => ($canLeads ?? false) ? $tasksList->count() : '—', 'note' => ($canLeads ?? false) ? 'Due today or overdue' : 'CRM access required', 'icon' => 'calendar'],
            ['label' => 'Client quote opens', 'value' => ($canBoq ?? false) ? $opensList->count() : '—', 'note' => ($canBoq ?? false) ? 'Viewed quotation web links' : 'Costing access required', 'icon' => 'eye'],
            ['label' => 'Announcements', 'value' => $notices->count(), 'note' => 'Active workspace notices', 'icon' => 'megaphone'],
            ['label' => 'Support chats', 'value' => $canSupport ? $tickets->count() : '—', 'note' => $canSupport ? 'Open conversations' : 'Owner / admin inbox', 'icon' => 'message'],
        ]" />

        <div class="ntf-grid">
            <div class="stack">
                {{-- WhatsApp chats and numbers, and ad leads without contact details (App\Support\ChannelAlerts). --}}
                @if(! empty($channelAlerts))
                    <x-card title="WhatsApp & lead sources" description="Chats, numbers and leads that wait for somebody.">
                        <div class="ntf-feed" data-channel-alerts>
                            @foreach($channelAlerts as $alert)
                                <article class="ntf-row">
                                    <span class="ntf-row-icon" aria-hidden="true"><x-icon :name="$alert['icon']" /></span>
                                    <div class="ntf-row-body">
                                        <div class="ntf-row-top">
                                            <span class="ntf-tag {{ $alert['alert'] ? 'is-urgent' : '' }}">{{ $alert['tag'] }}</span>
                                            <small class="ntf-time">{{ $alert['time'] }}</small>
                                        </div>
                                        <h3 class="ntf-row-title">{{ $alert['title'] }}</h3>
                                        <p class="ntf-row-desc">{{ $alert['meta'] }}</p>
                                    </div>
                                    <div class="ntf-row-action">
                                        <a class="button" href="{{ $alert['href'] }}">Open</a>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    </x-card>
                @endif
                {{-- Lead, site visit and BOQ request steps that concern this member (App\Support\WorkflowAlerts). --}}
                <x-card title="Leads, site visits & BOQ requests" description="What changed on your leads and visits in the last 7 days.">
                    <div class="ntf-feed" data-workflow-alerts>
                        @forelse($workflowAlerts ?? [] as $alert)
                            <article class="ntf-row">
                                <span class="ntf-row-icon" aria-hidden="true"><x-icon :name="$alert['icon']" /></span>
                                <div class="ntf-row-body">
                                    <div class="ntf-row-top">
                                        <span class="ntf-tag {{ $alert['alert'] ? 'is-urgent' : '' }}">{{ $alert['tag'] }}</span>
                                        <small class="ntf-time">{{ $alert['time'] }}</small>
                                    </div>
                                    <h3 class="ntf-row-title">{{ $alert['title'] }}</h3>
                                    <p class="ntf-row-desc">{{ $alert['meta'] }}</p>
                                </div>
                                <div class="ntf-row-action">
                                    <a class="button" href="{{ $alert['href'] }}">Open</a>
                                </div>
                            </article>
                        @empty
                            <div class="ntf-empty-card">
                                <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="check" /></span>
                                <div>
                                    <strong>Nothing new</strong>
                                    <p class="muted ntf-empty-copy">New leads, site visit steps and BOQ requests that concern you show here.</p>
                                </div>
                            </div>
                        @endforelse
                    </div>
                </x-card>
                @if($canLeads ?? false)
                    <x-card title="Tasks & site visits due" description="Follow-up calls, meetings, and site visits scheduled for today or overdue.">
                        <x-slot:actions>
                            <a class="button" href="{{ route('workspace.work.friendly') }}">Today's Work <x-icon name="forward" /></a>
                        </x-slot:actions>
                        <div class="ntf-feed">
                            @forelse($tasksList as $task)
                                <article class="ntf-row">
                                    <span class="ntf-row-icon" aria-hidden="true">
                                        <x-icon :name="$task->kind === 'site_visit' ? 'pin' : 'calendar'" />
                                    </span>
                                    <div class="ntf-row-body">
                                        <div class="ntf-row-top">
                                            <span class="ntf-tag {{ $task->is_overdue ? 'is-urgent' : '' }}">
                                                {{ $task->kind === 'site_visit' ? 'Site visit' : 'Follow-up' }}{{ $task->is_overdue ? ' · Due' : '' }}
                                            </span>
                                            <small class="ntf-time">{{ $task->starts_label }}</small>
                                        </div>
                                        <h3 class="ntf-row-title">{{ $task->title ?: ($task->kind === 'site_visit' ? 'Site measurement visit' : 'Client follow-up') }}</h3>
                                        <p class="ntf-row-desc">{{ $task->lead_name }}</p>
                                    </div>
                                    <div class="ntf-row-action">
                                        <a class="button" href="{{ $task->lead_url }}">Open</a>
                                    </div>
                                </article>
                            @empty
                                <div class="ntf-empty-card">
                                    <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="check" /></span>
                                    <div>
                                        <strong>No pending tasks due today</strong>
                                        <p class="muted ntf-empty-copy">Your scheduled calls, follow-ups, and site visits are clear for today.</p>
                                    </div>
                                </div>
                            @endforelse
                        </div>
                    </x-card>
                @endif

                @if($canLeads ?? false)
                    <x-card title="Client questionnaires received" description="Answers clients sent from the questionnaire link in the last 30 days.">
                        <div class="ntf-feed">
                            @forelse($clientAnswers ?? collect() as $answer)
                                <article class="ntf-row">
                                    <span class="ntf-row-icon" aria-hidden="true"><x-icon name="form" /></span>
                                    <div class="ntf-row-body">
                                        <div class="ntf-row-top">
                                            <span class="ntf-tag">Questionnaire</span>
                                            <small class="ntf-time">{{ $answer->received_label }}</small>
                                        </div>
                                        <h3 class="ntf-row-title">{{ $answer->lead_name }}</h3>
                                        <p class="ntf-row-desc">The client filled the questionnaire.</p>
                                    </div>
                                    <div class="ntf-row-action">
                                        <a class="button" href="{{ $answer->lead_url }}">Read answers</a>
                                    </div>
                                </article>
                            @empty
                                <div class="ntf-empty-card">
                                    <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="form" /></span>
                                    <div>
                                        <strong>No answers yet</strong>
                                        <p class="muted ntf-empty-copy">Send a questionnaire link from a call and the client's answers show here.</p>
                                    </div>
                                </div>
                            @endforelse
                        </div>
                    </x-card>
                @endif

                @if($canBoq ?? false)
                    <x-card title="Client quotation web-link views" description="Real-time tracking whenever a client opens their shared A4 quotation link.">
                        <x-slot:actions>
                            {{-- Sales hear of the opens of their own leads, but have no Quotations page. --}}
                            @can(App\Domain\Identity\Permission::ViewBoq->value)
                                <a class="button" href="{{ route('workspace.quotations.index') }}">Quotations <x-icon name="forward" /></a>
                            @endcan
                        </x-slot:actions>
                        <div class="ntf-feed">
                            @forelse($opensList as $openRow)
                                <article class="ntf-row">
                                    <span class="ntf-row-icon" aria-hidden="true"><x-icon name="eye" /></span>
                                    <div class="ntf-row-body">
                                        <div class="ntf-row-top">
                                            <span class="ntf-tag">{{ (int) $openRow->open_count }} {{ (int) $openRow->open_count === 1 ? 'open' : 'opens' }}</span>
                                            <small class="ntf-time">{{ $openRow->opened_label }}</small>
                                        </div>
                                        <h3 class="ntf-row-title">{{ $openRow->number }} · V{{ $openRow->edition }}</h3>
                                        <p class="ntf-row-desc">
                                            {{ $openRow->lead_name ?: 'Client proposal' }}
                                            · ₹{{ PlanPrice::formatIndian((int) ($openRow->grand_total_minor ?? 0)) }}
                                        </p>
                                    </div>
                                    <div class="ntf-row-action">
                                        <a class="button" href="{{ $openRow->quote_url }}">View</a>
                                    </div>
                                </article>
                            @empty
                                <div class="ntf-empty-card">
                                    <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="link" /></span>
                                    <div>
                                        <strong>No quotation link opens yet</strong>
                                        <p class="muted ntf-empty-copy">Share a quotation web link with a client to see live view counts and timestamps here.</p>
                                    </div>
                                </div>
                            @endforelse
                        </div>
                    </x-card>
                @endif
            </div>

            <div class="stack">
                <x-card title="Announcements" description="Important studio updates, maintenance notices, and feature releases.">
                    <x-slot:actions>
                        <a class="button" href="{{ route('workspace.announcements.support') }}">All announcements</a>
                    </x-slot:actions>
                    <div class="ntf-feed">
                        @forelse($notices as $notice)
                            <article class="ntf-row ntf-row-notice">
                                <span class="ntf-row-icon" aria-hidden="true"><x-icon name="megaphone" /></span>
                                <div class="ntf-row-body">
                                    <div class="ntf-row-top">
                                        <span class="ntf-tag">Studio Notice</span>
                                        <small class="ntf-time">{{ $notice->published_label ?: $notice->published_at }}</small>
                                    </div>
                                    <h3 class="ntf-row-title">{{ $notice->title }}</h3>
                                    <p class="ntf-row-desc">{{ $notice->message }}</p>
                                </div>
                            </article>
                        @empty
                            <div class="ntf-empty-card">
                                <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="megaphone" /></span>
                                <div>
                                    <strong>No current announcements</strong>
                                    <p class="muted ntf-empty-copy">Published platform and workspace notices will appear here automatically.</p>
                                </div>
                            </div>
                        @endforelse
                    </div>
                </x-card>

                @if($canSupport)
                    <x-card title="Open support conversations" description="Active live chat threads with the Atelier support team.">
                        <x-slot:actions>
                            <a class="button" href="{{ route('workspace.tickets.support') }}">Support inbox</a>
                        </x-slot:actions>
                        <div class="ntf-feed">
                            @forelse($tickets as $ticket)
                                <article class="ntf-row">
                                    <span class="ntf-row-icon" aria-hidden="true"><x-icon name="message" /></span>
                                    <div class="ntf-row-body">
                                        <div class="ntf-row-top">
                                            <span class="ntf-tag">Open chat</span>
                                            <small class="ntf-time">{{ $ticket->updated_label ?: $ticket->updated_at }}</small>
                                        </div>
                                        <h3 class="ntf-row-title">{{ $ticket->subject }}</h3>
                                        <p class="ntf-row-desc">Ticket reference · {{ ReadableId::make('TKT', (string) $ticket->public_id) }}</p>
                                    </div>
                                    <div class="ntf-row-action">
                                        <a class="button" href="{{ $ticket->chat_url }}">Open chat</a>
                                    </div>
                                </article>
                            @empty
                                <div class="ntf-empty-card">
                                    <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="headset" /></span>
                                    <div>
                                        <strong>No open conversations</strong>
                                        <p class="muted ntf-empty-copy">Need assistance with BOQ templates, billing, or team setup? Start a live support chat anytime.</p>
                                    </div>
                                </div>
                            @endforelse
                        </div>
                    </x-card>
                @endif
            </div>
        </div>
    @else
        {{-- SaaS Super Admin Notifications --}}
        @if($canSupport || ($canFinance ?? false) || ($canRenewals ?? false))
            <x-kpi-cards :items="[
                ['label' => 'Open support chats', 'value' => $canSupport ? $tickets->count() : '—', 'note' => 'Active customer threads', 'icon' => 'message'],
                ['label' => 'Pending manual payments', 'value' => ($canFinance ?? false) ? $pendingPayments->count() : '—', 'note' => 'Awaiting finance verification', 'icon' => 'receipt'],
                ['label' => 'Pending refunds', 'value' => ($canFinance ?? false) ? $pendingRefunds->count() : '—', 'note' => 'Awaiting refund review', 'icon' => 'card'],
                ['label' => 'Renewals due (7 days)', 'value' => ($canRenewals ?? false) ? $renewalsDue->count() : '—', 'note' => 'Expiring trials & renewals', 'icon' => 'calendar'],
            ]" />

            <div class="ntf-grid">
                <div class="stack">
                    @if($canSupport)
                        <x-card title="Open support conversations" description="Active customer support threads awaiting response or resolution.">
                            <x-slot:actions>
                                <a class="button" href="{{ route('platform.tickets.index') }}">Support inbox <x-icon name="forward" /></a>
                            </x-slot:actions>
                            <div class="ntf-feed">
                                @forelse($tickets as $ticket)
                                    <article class="ntf-row">
                                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="message" /></span>
                                        <div class="ntf-row-body">
                                            <div class="ntf-row-top">
                                                <span class="ntf-tag">Open ticket</span>
                                                <small class="ntf-time">{{ $ticket->updated_label ?: $ticket->updated_at }}</small>
                                            </div>
                                            <h3 class="ntf-row-title">{{ $ticket->subject }}</h3>
                                            <p class="ntf-row-desc">Reference · {{ ReadableId::make('TKT', (string) $ticket->public_id) }}</p>
                                        </div>
                                        <div class="ntf-row-action">
                                            <a class="button" href="{{ $ticket->chat_url }}">Open chat</a>
                                        </div>
                                    </article>
                                @empty
                                    <div class="ntf-empty-card">
                                        <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="check" /></span>
                                        <div>
                                            <strong>No open conversations</strong>
                                            <p class="muted ntf-empty-copy">All customer support tickets are resolved.</p>
                                        </div>
                                    </div>
                                @endforelse
                            </div>
                        </x-card>
                    @endif

                    @if($canRenewals ?? false)
                        <x-card title="Renewals & trials due in 7 days" description="Active workspaces approaching period expiry within 7 days.">
                            <x-slot:actions>
                                <a class="button" href="{{ route('platform.renewals.index') }}">Renewals queue <x-icon name="forward" /></a>
                            </x-slot:actions>
                            <div class="ntf-feed">
                                @forelse($renewalsDue as $ren)
                                    <article class="ntf-row">
                                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="calendar" /></span>
                                        <div class="ntf-row-body">
                                            <div class="ntf-row-top">
                                                <span class="ntf-tag">{{ $ren->kind === 'trial-end' ? 'Trial ending' : 'Renewal due' }}</span>
                                                <small class="ntf-time">{{ DisplayTime::format($ren->due_at, 'd M Y', true) }}</small>
                                            </div>
                                            <h3 class="ntf-row-title">{{ $ren->company_name }}</h3>
                                            <p class="ntf-row-desc">{{ $ren->plan_name }}</p>
                                        </div>
                                    </article>
                                @empty
                                    <div class="ntf-empty-card">
                                        <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="check" /></span>
                                        <div>
                                            <strong>No renewals due in the next 7 days</strong>
                                            <p class="muted ntf-empty-copy">Upcoming trial endings and renewals will appear here.</p>
                                        </div>
                                    </div>
                                @endforelse
                            </div>
                        </x-card>
                    @endif
                </div>

                <div class="stack">
                    @if($canFinance ?? false)
                        <x-card title="Pending manual payments" description="Recorded subscription funds awaiting finance verification.">
                            <x-slot:actions>
                                <a class="button" href="{{ route('platform.manual-payments.index') }}">Manual payments <x-icon name="forward" /></a>
                            </x-slot:actions>
                            <div class="ntf-feed">
                                @forelse($pendingPayments as $mp)
                                    <article class="ntf-row">
                                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="receipt" /></span>
                                        <div class="ntf-row-body">
                                            <div class="ntf-row-top">
                                                <span class="ntf-tag">{{ ucfirst(str_replace('_', ' ', (string) $mp->method)) }}</span>
                                                <small class="ntf-time">{{ DisplayTime::format($mp->created_at, 'd M, g:i a', true) }}</small>
                                            </div>
                                            <h3 class="ntf-row-title">{{ $mp->company_name }}</h3>
                                            <p class="ntf-row-desc">₹{{ PlanPrice::formatIndian((int) $mp->amount_minor) }}</p>
                                        </div>
                                    </article>
                                @empty
                                    <div class="ntf-empty-card">
                                        <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="check" /></span>
                                        <div>
                                            <strong>No pending manual payments</strong>
                                            <p class="muted ntf-empty-copy">All recorded manual payments have been reviewed.</p>
                                        </div>
                                    </div>
                                @endforelse
                            </div>
                        </x-card>

                        <x-card title="Pending refund reviews" description="Customer refund requests awaiting approval or rejection.">
                            <x-slot:actions>
                                <a class="button" href="{{ route('platform.saas-refunds.index') }}">Refund review <x-icon name="forward" /></a>
                            </x-slot:actions>
                            <div class="ntf-feed">
                                @forelse($pendingRefunds as $rf)
                                    <article class="ntf-row">
                                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="card" /></span>
                                        <div class="ntf-row-body">
                                            <div class="ntf-row-top">
                                                <span class="ntf-tag">{{ $rf->invoice_number }}</span>
                                                <small class="ntf-time">{{ DisplayTime::format($rf->created_at, 'd M, g:i a', true) }}</small>
                                            </div>
                                            <h3 class="ntf-row-title">{{ $rf->company_name }}</h3>
                                            <p class="ntf-row-desc">₹{{ PlanPrice::formatIndian((int) $rf->amount_minor) }}</p>
                                        </div>
                                    </article>
                                @empty
                                    <div class="ntf-empty-card">
                                        <span class="ntf-empty-badge" aria-hidden="true"><x-icon name="check" /></span>
                                        <div>
                                            <strong>No pending refunds</strong>
                                            <p class="muted ntf-empty-copy">All submitted customer refunds have been reviewed.</p>
                                        </div>
                                    </div>
                                @endforelse
                            </div>
                        </x-card>
                    @endif
                </div>
            </div>
        @else
            <x-empty-state title="No notifications for this role" />
        @endif
    @endif
@endcomponent
