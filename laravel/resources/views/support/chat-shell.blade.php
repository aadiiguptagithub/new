@php
    $isWorkspace = $panel === App\Domain\Identity\Panel::Workspace;
    $activeThread = $thread ?? null;
    $filters = $filters ?? [];
    $activeState = $filters['state'] ?? null;
    $searchQuery = trim((string) ($filters['q'] ?? ''));
    $latestPreviews = $latestPreviews ?? [];
    $unreadByTicket = $unreadByTicket ?? [];
    $stateCounts = $stateCounts ?? [
        'all' => method_exists($rows, 'total') ? $rows->total() : count($rows),
        'open' => 0,
        'closed' => 0,
    ];

    $indexRoute = $isWorkspace ? 'workspace.tickets.support' : 'platform.tickets.index';
    $storeRoute = $isWorkspace ? 'workspace.tickets.chat.store' : 'platform.tickets.store';
    $ticketCompanies = $ticketCompanies ?? collect();
    $isLegacyRoute = request()->routeIs('*.legacy.*');
    $isChatRoute = request()->routeIs('*.chat.*') || request()->routeIs('workspace.tickets.support');

    $actionPrefix = match (true) {
        $isLegacyRoute => $panel->value.'.tickets.legacy.',
        request()->routeIs('*.friendly.*') => $panel->value.'.tickets.friendly.',
        $isChatRoute => $panel->value.'.tickets.chat.',
        default => $panel->value.'.tickets.',
    };

    $threadLinkFor = function (object $item) use ($isWorkspace, $isLegacyRoute): string {
        if ($isLegacyRoute) {
            return route(($isWorkspace ? 'workspace' : 'platform').'.tickets.legacy.show', $item->public_id);
        }
        if ($isWorkspace) {
            return route('workspace.tickets.chat.show', \App\Support\FriendlyUrl::ref($item->url_reference ?? null, $item->public_id, $item->subject));
        }

        return route('platform.tickets.show', \App\Support\FriendlyUrl::ref($item->url_reference ?? null, $item->public_id, $item->company ?? null, $item->subject));
    };

    $activeParam = null;
    if ($activeThread !== null) {
        $activeParam = $isLegacyRoute
            ? $activeThread->public_id
            : \App\Support\FriendlyUrl::ref($activeThread->url_reference ?? null, $activeThread->public_id, $activeThread->subject);
    }

    $initialsFor = static function (string $label): string {
        $parts = preg_split('/\s+/', trim($label)) ?: [];
        $first = isset($parts[0][0]) ? mb_strtoupper(mb_substr($parts[0], 0, 1)) : 'S';
        $second = isset($parts[1][0]) ? mb_strtoupper(mb_substr($parts[1], 0, 1)) : '';

        return $first.$second;
    };

    $formatShortIst = static function (?string $utcTime): string {
        if ($utcTime === null || $utcTime === '') {
            return '';
        }
        try {
            $dt = \Illuminate\Support\Carbon::parse($utcTime, 'UTC')->timezone('Asia/Kolkata');

            return $dt->isToday() ? $dt->format('h:i a') : $dt->format('d M');
        } catch (\Throwable) {
            return (string) $utcTime;
        }
    };

    $formatBubbleIst = static function (?string $utcTime): string {
        if ($utcTime === null || $utcTime === '') {
            return '';
        }
        try {
            return \Illuminate\Support\Carbon::parse($utcTime, 'UTC')->timezone('Asia/Kolkata')->format('d M, h:i a');
        } catch (\Throwable) {
            return (string) $utcTime;
        }
    };
@endphp

<x-drawer id="new-support-ticket" :title="$isWorkspace ? 'New support ticket' : 'New customer support ticket'" :initial-open="($errors->any() && old('form') === 'support-ticket') || request()->boolean('new')" icon-close>
    <form id="create-support-ticket" method="post" action="{{ route($isWorkspace && $isLegacyRoute ? 'workspace.tickets.legacy.store' : $storeRoute) }}" class="stack" enctype="multipart/form-data" data-submit-once>
        <x-plan-mutation-fields form="support-ticket" />
        @if(! $isWorkspace)
            <div class="field">
                <label for="support-company-select">Company workspace *</label>
                <input type="search" aria-label="Search company workspace" placeholder="Search active company…" data-company-picker-input data-picker-url="{{ route('platform.api.companies.picker', ['scope' => 'all']) }}" data-picker-target="support-company-select" autocomplete="off">
                <select id="support-company-select" name="company" required>
                    <option value="">Choose company</option>
                    @foreach($ticketCompanies as $co)
                        <option value="{{ $co->public_id }}" @selected(old('company') === $co->public_id)>{{ $co->name }}</option>
                    @endforeach
                </select>
            </div>
            <label class="field">Priority
                <select name="priority">
                    @foreach(['normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent', 'low' => 'Low'] as $pVal => $pLabel)
                        <option value="{{ $pVal }}" @selected(old('priority', 'normal') === $pVal)>{{ $pLabel }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <x-input name="subject" label="Subject" maxlength="160" placeholder="e.g. Need help with Studio Pro upgrade or Quotation PDF" required />
        <label class="field">Message<textarea name="body" rows="5" maxlength="6000" placeholder="{{ $isWorkspace ? 'Write your message for Platform Support…' : 'Write your outreach or support message to the studio…' }}" required>{{ old('body') }}</textarea></label>
        @if($isWorkspace)
            <div class="field">
                <label for="support-ticket-file">Screenshot or PDF (optional)</label>
                <input id="support-ticket-file" type="file" name="attachment" accept="image/png,image/jpeg,image/webp,application/pdf">
                <small class="muted">JPG, PNG, WebP or PDF, up to 5 MB.</small>
                @error('attachment')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
    </form>
    <x-slot:footer>
        <x-button type="button" data-dialog-close>Cancel</x-button>
        <x-button form="create-support-ticket" primary>Create ticket</x-button>
    </x-slot:footer>
</x-drawer>

<section class="sc-shell" aria-label="Support chat messenger">
    <aside class="sc-sidebar" aria-label="Support conversations">
        <header class="sc-sidebar-head">
            <div class="sc-sidebar-title-row">
                <h2 class="sc-sidebar-title">
                    <span class="sc-live-dot" aria-hidden="true"></span>
                    <span>{{ $isWorkspace ? 'Support Chats' : 'Customer Support Desk' }}</span>
                </h2>
                <x-button type="button" primary data-dialog-open="new-support-ticket"><x-icon name="add" />New ticket</x-button>
            </div>

            <form method="get" action="{{ route($indexRoute) }}" class="sc-search-form">
                @if($activeState !== null)
                    <input type="hidden" name="state" value="{{ $activeState }}">
                @endif
                <div class="sc-search-box">
                    <input
                        type="search"
                        name="q"
                        value="{{ $searchQuery }}"
                        class="sc-search-input"
                        placeholder="{{ $isWorkspace ? 'Search conversations…' : 'Search studio or subject…' }}"
                        aria-label="Search support chats"
                    >
                </div>
                <x-button type="submit">Search</x-button>
            </form>

            <nav class="sc-filter-tabs" aria-label="Filter conversations by status">
                <a class="sc-filter-pill {{ $activeState === null ? 'is-active' : '' }}" href="{{ route($indexRoute, array_filter(['q' => $searchQuery !== '' ? $searchQuery : null])) }}">
                    <span>All</span>
                    <span class="sc-filter-count">{{ $stateCounts['all'] ?? 0 }}</span>
                </a>
                <a class="sc-filter-pill {{ $activeState === 'open' ? 'is-active' : '' }}" href="{{ route($indexRoute, array_filter(['state' => 'open', 'q' => $searchQuery !== '' ? $searchQuery : null])) }}">
                    <span>Open</span>
                    <span class="sc-filter-count">{{ $stateCounts['open'] ?? 0 }}</span>
                </a>
                <a class="sc-filter-pill {{ $activeState === 'closed' ? 'is-active' : '' }}" href="{{ route($indexRoute, array_filter(['state' => 'closed', 'q' => $searchQuery !== '' ? $searchQuery : null])) }}">
                    <span>Closed</span>
                    <span class="sc-filter-count">{{ $stateCounts['closed'] ?? 0 }}</span>
                </a>
                @if($activeState !== null || $searchQuery !== '')
                    <a class="sc-filter-pill" href="{{ route($indexRoute) }}">Reset</a>
                @endif
            </nav>
        </header>

        <ul class="sc-thread-list">
            @forelse($rows as $item)
                @php
                    $isCurrent = $activeThread !== null && $activeThread->public_id === $item->public_id;
                    $preview = $latestPreviews[(int) ($item->id ?? 0)] ?? null;
                    $itemUnread = (int) ($unreadByTicket[(int) ($item->id ?? 0)] ?? 0);
                    $avatarSeed = $isWorkspace ? (string) $item->subject : (string) ($item->company ?? $item->subject);
                    $priority = (string) ($item->priority ?? 'normal');
                    $snippetPrefix = '';
                    if ($preview !== null) {
                        $fromMine = $isWorkspace ? ! $preview['from_support'] : $preview['from_support'];
                        $snippetPrefix = $fromMine ? 'You: ' : ($isWorkspace ? 'Support: ' : 'Client: ');
                    }
                @endphp
                <li class="sc-thread-row">
                    <a
                        href="{{ $threadLinkFor($item) }}"
                        class="sc-thread-link {{ $isCurrent ? 'is-active' : '' }}"
                        data-thread-public-id="{{ $item->public_id }}"
                    >
                        <span class="sc-avatar {{ $item->state === 'closed' ? 'is-closed' : '' }}" aria-hidden="true">
                            {{ $initialsFor($avatarSeed) }}
                            @if($item->state === 'open')
                                <span class="sc-avatar-dot"></span>
                            @endif
                        </span>
                        <span class="sc-thread-body">
                            <span class="sc-thread-top">
                                <span class="sc-thread-subject">{{ $item->subject }}</span>
                                <time class="sc-thread-time" datetime="{{ $item->updated_at }}">{{ $formatShortIst((string) $item->updated_at) }}</time>
                            </span>
                            <span class="sc-thread-meta">
                                @if(! $isWorkspace && ! empty($item->company))
                                    <span class="sc-company-chip">{{ $item->company }}</span>
                                @endif
                                @if(in_array($priority, ['urgent', 'high'], true))
                                    <span class="sc-priority-chip sc-priority-{{ $priority }}">{{ $priority }}</span>
                                @endif
                                @if($item->state === 'closed')
                                    <x-badge tone="neutral">Closed</x-badge>
                                @endif
                            </span>
                            <span class="sc-thread-bottom">
                                <span class="sc-thread-snippet">
                                    @if($preview !== null)
                                        @if($fromMine)<span class="sc-ticks" aria-hidden="true"><x-icon name="ticks" /></span>@endif{{ $snippetPrefix.\Illuminate\Support\Str::limit($preview['body'], 56) }}
                                    @else
                                        {{ $item->company ?? 'Tap to open chat' }}
                                    @endif
                                </span>
                                @if($itemUnread > 0)
                                    <span class="sc-unread-pill" data-thread-unread>{{ $itemUnread }}</span>
                                @endif
                            </span>
                        </span>
                    </a>
                </li>
            @empty
                <li class="sc-thread-row">
                    <x-empty-state title="No matching conversations">
                        {{ $isWorkspace ? 'Start a new support chat whenever you need assistance from Platform Support.' : 'Customer studio chats will appear here automatically.' }}
                    </x-empty-state>
                </li>
            @endforelse
        </ul>

        @if(method_exists($rows, 'hasPages') && $rows->hasPages())
            <footer class="sc-sidebar-foot">
                {{ $rows->links('components.directory-pagination') }}
            </footer>
        @endif
    </aside>

    @if($activeThread !== null)
        @php
            $chronological = $messages->getCollection()->reverse()->values();
            $maxMessageId = (int) ($messages->max('id') ?? 0);
            $threadPriority = (string) ($activeThread->priority ?? 'normal');
        @endphp
        <div
            class="sc-stage"
            data-support-updates="{{ route($actionPrefix.'updates', $activeParam) }}"
            data-support-read="{{ route($actionPrefix.'read', $activeParam) }}"
            data-support-csrf="{{ csrf_token() }}"
            data-support-panel="{{ $panel->value }}"
            data-support-last="{{ $maxMessageId }}"
            data-support-state="{{ $activeThread->state }}"
            data-support-thread-id="{{ $activeThread->public_id }}"
        >
            <header class="sc-chat-header">
                <div class="sc-chat-identity">
                    <span class="sc-avatar {{ $activeThread->state === 'closed' ? 'is-closed' : '' }}" aria-hidden="true">
                        {{ $initialsFor($isWorkspace ? 'Platform Support' : ((string) $activeThread->company)) }}
                        @if($activeThread->state === 'open')
                            <span class="sc-avatar-dot"></span>
                        @endif
                    </span>
                    <div class="sc-chat-heading-wrap">
                        <h2 class="sc-chat-heading">{{ $activeThread->subject }}</h2>
                        <div class="sc-chat-subline">
                            <span>{{ $isWorkspace ? 'Atelier SaaS Support · '.$activeThread->company : $activeThread->company }}</span>
                            <span>·</span>
                            <x-badge :tone="$activeThread->state === 'open' ? 'success' : 'neutral'" data-support-state-badge>{{ ucfirst($activeThread->state) }}</x-badge>
                            <span class="sc-priority-chip sc-priority-{{ $threadPriority }}">{{ ucfirst($threadPriority) }}</span>
                            <span>·</span>
                            <span data-support-unread>{{ $unread }} unread</span>
                        </div>
                    </div>
                </div>

                <div class="sc-chat-actions">
                    <a class="button" href="{{ route($actionPrefix.'show', $activeParam) }}" data-support-refresh hidden>New replies available · Refresh conversation</a>
                    @if($messages->isNotEmpty())
                        <form method="post" action="{{ route($actionPrefix.'read', $activeParam) }}" data-support-read-form>
                            @csrf
                            <input type="hidden" name="message" value="{{ $maxMessageId }}" data-support-read-input>
                            <x-button type="submit">Mark conversation read</x-button>
                        </form>
                    @endif
                    {{-- A studio cannot reopen a closed ticket (only Platform Support can), so it is not offered a button that can only be refused. --}}
                    @if(! $isWorkspace || $activeThread->state === 'open')
                        <form method="post" action="{{ route($actionPrefix.'status', $activeParam) }}" data-submit-once>
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="state" value="{{ $activeThread->state === 'open' ? 'closed' : 'open' }}">
                            <input type="hidden" name="revision" value="{{ $activeThread->revision }}" data-support-revision-input>
                            <x-button type="submit">{{ $activeThread->state === 'open' ? 'Close ticket' : 'Reopen ticket' }}</x-button>
                        </form>
                    @endif
                </div>
            </header>

            @if(! $isWorkspace)
                <div class="sc-admin-bar" aria-label="SaaS support assignment and priority">
                    <form class="sc-admin-form" method="post" action="{{ route('platform.tickets.metadata', $activeParam) }}" data-submit-once>
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="revision" value="{{ $activeThread->revision }}" data-support-revision-input>
                        <label class="sc-admin-field">
                            <span>Assigned support staff</span>
                            <select name="assignee" class="sc-admin-select">
                                <option value="">Unassigned</option>
                                @foreach($assignees as $staff)
                                    <option value="{{ $staff->public_id }}" @selected($activeThread->assigned_to === $staff->id)>{{ $staff->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="sc-admin-field">
                            <span>Priority</span>
                            <select name="priority" class="sc-admin-select">
                                @foreach(['low', 'normal', 'high', 'urgent'] as $priority)
                                    <option value="{{ $priority }}" @selected($activeThread->priority === $priority)>{{ ucfirst($priority) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <x-button type="submit" primary>Save assignment</x-button>
                    </form>
                </div>
            @endif

            @if(($payment ?? null) !== null)
                @php
                    $paymentLabel = $payment->plan_name.' ('.\App\Domain\Entitlements\BillingCycle::label((string) ($payment->cycle ?? 'monthly')).')';
                    $paymentAmount = '₹'.\App\Domain\Entitlements\PlanPrice::formatIndian((int) $payment->amount_minor);
                @endphp
                <section class="sc-payment is-{{ $payment->state }}" aria-label="Bank transfer payment" data-support-payment="{{ $payment->state }}">
                    <div class="sc-payment-copy">
                        <strong>{{ match($payment->state) { 'approved' => 'Payment verified', 'rejected' => 'Payment not verified', default => $isWorkspace ? 'Payment being verified' : 'Payment waiting for your check' } }} · {{ $paymentAmount }}</strong>
                        <span>{{ $paymentLabel }} · Transaction ID {{ $payment->transaction_reference ?? '—' }}</span>
                        @if($payment->state === 'pending')
                            <span>{{ $isWorkspace ? 'We verify it by '.$payment->verify_by.' and reply here.' : 'Check your bank account, then approve. The customer was promised an answer by '.$payment->verify_by.'.' }}</span>
                            @if($payment->plan_change !== null)<span>{{ $payment->plan_change }}</span>@endif
                        @elseif($payment->reviewed_at !== null)
                            <span>Checked on {{ \App\Support\DisplayTime::format($payment->reviewed_at, 'd M, g:i a') }}@if($payment->review_note) · {{ $payment->review_note }}@endif</span>
                        @endif
                    </div>
                    @if($payment->state === 'pending' && ($canReviewPayment ?? false))
                        <div class="sc-payment-actions">
                            @foreach(['approve' => 'Approve payment', 'reject' => 'Reject'] as $decision => $decisionLabel)
                                <button
                                    type="button"
                                    @class(['button', 'button-primary' => $decision === 'approve', 'plan-delete-btn' => $decision === 'reject'])
                                    data-dialog-open="manual-payment-review-drawer"
                                    data-mp-action="{{ route('platform.manual-payments.review', $payment->public_id) }}"
                                    data-mp-decision="{{ $decision }}"
                                    data-mp-change="{{ $decision === 'approve' ? $payment->plan_change : '' }}"
                                    data-mp-return="chat"
                                    data-mp-company="{{ $activeThread->company }}"
                                    data-mp-ref="{{ \App\Support\ReadableId::payment($payment->public_id) }}"
                                    data-mp-amount="{{ $paymentLabel }} · {{ $paymentAmount }}"
                                    data-mp-txn="{{ $payment->transaction_reference }}"
                                >{{ $decisionLabel }}</button>
                            @endforeach
                        </div>
                    @elseif($isWorkspace && $payment->state === 'rejected')
                        <a class="button" href="{{ route('workspace.billing.index') }}">Send payment details again</a>
                    @endif
                </section>
            @endif

            @php
                $actionableNotifications = ($notifications ?? collect())->filter(fn ($n) => in_array($n->state, ['failed', 'uncertain'], true));
            @endphp
            @if($actionableNotifications->isNotEmpty())
                <div class="sc-outbox-bar" role="status">
                    <strong>Email notification delivery alert</strong>
                    <ul class="sc-outbox-list">
                        @foreach($actionableNotifications as $notification)
                            <li class="sc-outbox-item">
                                <span>{{ ucfirst($notification->state) }} · {{ $notification->attempts }} attempts</span>
                                @if($notification->state === 'failed')
                                    <form method="post" action="{{ route($actionPrefix.'notification-retry', [$activeParam, $notification->public_id]) }}">
                                        @csrf
                                        <x-button type="submit">Retry notification</x-button>
                                    </form>
                                @elseif($notification->state === 'uncertain')
                                    <span>SMTP handoff is uncertain. Contact your mail provider before resending; automatic retry is blocked.</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="sc-messages" data-support-scroll>
                <div class="sc-security-note">
                    Workspace-isolated support chat · Messages are XSS-protected &amp; synced live with {{ $isWorkspace ? 'Platform Support' : $activeThread->company }}
                </div>

                @if($messages->hasPages())
                    <div>{{ $messages->links('components.directory-pagination') }}</div>
                @endif

                <ul class="sc-msg-list" data-support-msg-list>
                    @foreach($chronological as $message)
                        @php
                            $fromSupport = $message->platform_user_id !== null;
                            $isMine = $isWorkspace ? ! $fromSupport : $fromSupport;
                            $actorName = $fromSupport
                                ? ($message->support_name ?: 'Platform support')
                                : ($message->customer_name ?: ($activeThread->company ?? 'Customer workspace'));
                            $senderLabel = $isMine
                                ? 'You · '.$actorName
                                : ($fromSupport ? 'Platform Support · '.$actorName : ($activeThread->company.' · '.$actorName));
                        @endphp
                        <li class="sc-msg {{ $isMine ? 'is-mine' : 'is-theirs' }}" data-message-id="{{ $message->id }}">
                            <div class="sc-bubble">
                                <span class="sc-sender">{{ $senderLabel }}</span>
                                @if($message->attachment_name !== null)
                                    @php
                                        $fileUrl = route($actionPrefix.'file', [$activeParam, $message->id]);
                                    @endphp
                                    @if(str_starts_with((string) $message->attachment_mime, 'image/'))
                                        <a class="sc-file" href="{{ $fileUrl }}" target="_blank" rel="noopener" aria-label="Open {{ $message->attachment_name }}"><img src="{{ $fileUrl }}" alt="{{ $message->attachment_name }}" loading="lazy"></a>
                                    @else
                                        <a class="sc-file is-doc" href="{{ $fileUrl }}" download><span>{{ $message->attachment_name }}</span><small>{{ number_format(max(1, (int) ceil($message->attachment_bytes / 1024))) }} KB</small></a>
                                    @endif
                                @endif
                                @if((string) $message->body !== '')<p class="sc-text">{{ $message->body }}</p>@endif
                                <div class="sc-meta">
                                    <time datetime="{{ $message->created_at }}">{{ $formatBubbleIst((string) $message->created_at) }}</time>
                                    @if($isMine)
                                        <span class="sc-ticks" aria-hidden="true"><x-icon name="ticks" /></span>
                                    @endif
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>

            <footer class="sc-composer">
                @if($activeThread->state === 'open')
                    <form method="post" action="{{ route($actionPrefix.'reply', $activeParam) }}" class="sc-composer-form" enctype="multipart/form-data" data-support-reply-form>
                        <x-plan-mutation-fields form="support-reply" />
                        <p class="sc-composer-error" role="alert" data-support-error @if(! $errors->hasAny(['attachment', 'body'])) hidden @endif>{{ $errors->first('attachment') ?: $errors->first('body') }}</p>
                        <div class="sc-attach-chip" data-support-file-chip hidden>
                            <span data-support-file-name></span>
                            <button type="button" data-support-file-clear>Remove</button>
                        </div>
                        <label class="sc-attach" title="Attach a screenshot or PDF">
                            <x-icon name="attach" />
                            <span class="sc-sr-only">Attach a screenshot or PDF</span>
                            <input class="sc-sr-only" type="file" name="attachment" accept="image/png,image/jpeg,image/webp,application/pdf" data-support-file>
                        </label>
                        <label for="sc-reply-input" class="sc-sr-only">Reply</label>
                        <textarea
                            id="sc-reply-input"
                            name="body"
                            rows="1"
                            maxlength="6000"
                            class="sc-composer-input"
                            placeholder="Type a message… (Press Enter to send, Shift+Enter for new line)"
                        >{{ old('body') }}</textarea>
                        <x-button type="submit" primary>Send reply</x-button>
                    </form>
                @else
                    <div class="sc-closed-bar">
                        @if($isWorkspace)
                            <span>This ticket is closed, so it cannot take new messages. Need more help? Open a new support ticket.</span>
                            <x-button type="button" primary data-dialog-open="new-support-ticket"><x-icon name="add" />Open a new ticket</x-button>
                        @else
                            <span>This chat thread is closed. Reopen the conversation to send a new message.</span>
                            <form method="post" action="{{ route($actionPrefix.'status', $activeParam) }}" data-submit-once>
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="state" value="open">
                                <input type="hidden" name="revision" value="{{ $activeThread->revision }}" data-support-revision-input>
                                <x-button type="submit" primary>Reopen ticket</x-button>
                            </form>
                        @endif
                    </div>
                @endif
            </footer>
        </div>
        @if(($payment ?? null) !== null && $payment->state === 'pending' && ($canReviewPayment ?? false))
            @include('platform.manual-payments.review-drawer')
        @endif
    @else
        <div class="sc-stage">
            <div class="sc-welcome">
                <span class="sc-welcome-icon" aria-hidden="true"><x-icon name="message" /></span>
                <h3 class="sc-welcome-title">{{ $isWorkspace ? 'Atelier Live Support Chat' : 'SaaS Customer Support Messenger' }}</h3>
                <p class="sc-welcome-copy">
                    @if($isWorkspace)
                        Select any conversation on the left to read replies in real time, or start a new chat directly with Platform Support.
                    @else
                        Select any studio conversation from the left inbox to reply in real time, assign support staff, update priority, or resolve tickets.
                    @endif
                </p>
                <div class="sc-welcome-actions">
                    @if($isWorkspace)
                        <x-button type="button" primary data-dialog-open="new-support-ticket"><x-icon name="add" />Start new chat</x-button>
                        <a class="button" href="{{ route('workspace.help.support') }}"><x-icon name="book" />Knowledge Base</a>
                    @elseif($rows->isNotEmpty())
                        @php($firstThread = collect($rows->items())->first())
                        @if($firstThread)
                            <a class="button button-primary" href="{{ $threadLinkFor($firstThread) }}">Open latest conversation</a>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    @endif
</section>
