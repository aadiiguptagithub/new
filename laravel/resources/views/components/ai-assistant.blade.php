@props(['panel', 'mode' => 'trigger', 'activeWorkspace' => null, 'account' => null])
@php
    $isEnabled = \App\Domain\Ai\AiConnectionStore::featureEnabled();
    $isWorkspace = $panel === \App\Domain\Identity\Panel::Workspace;
    $hasContext = $isWorkspace ? ($activeWorkspace !== null && isset($activeWorkspace->tenant_id)) : ($account !== null);
@endphp
@if($isEnabled && $hasContext)
    @php
        $tenantId = $isWorkspace ? (int) ($activeWorkspace->tenant_id ?? 0) : null;
        $statusBadge = app(\App\Domain\Ai\AiConnectionStore::class)->statusBadge($panel, $tenantId);
    @endphp
    @if($mode === 'trigger')
        <button
            type="button"
            class="button topbar-ai-btn"
            data-dialog-open="atelier-ai-drawer"
            aria-label="Open Panel AI Assistant"
            title="Aura Studio Assistant ({{ $statusBadge['label'] }})"
        >
            <x-icon name="sparkle" />
            <span>Aura</span>
            @if($statusBadge['connected'])
                <span class="topbar-ai-dot" aria-hidden="true"></span>
            @endif
        </button>
    @elseif($mode === 'drawer')
        {{-- The floating way into the same drawer: a face whose eyes blink and follow the pointer (aura-bot.js). --}}
        <button type="button" class="aura-bot" data-aura-bot data-dialog-open="atelier-ai-drawer" aria-label="Ask Aura" title="Ask Aura">
            <span class="aura-bot-eye"></span><span class="aura-bot-eye"></span>
        </button>
        @php
            $askUrl = $isWorkspace ? route('workspace.ai.ask') : route('platform.ai.ask');
            $applyUrl = $isWorkspace ? route('workspace.ai.apply') : '';
            $canConfigure = $isWorkspace
                ? in_array($activeWorkspace->role ?? '', ['owner', 'admin'], true)
                : (($account->role ?? '') === 'owner');
            $settingsUrl = $isWorkspace ? route('workspace.ai.show') : route('platform.ai.show');
            $scopeTitle = $isWorkspace ? ($activeWorkspace->name ?? 'Studio Workspace') : 'SaaS Super Admin';
            $roleTitle = $isWorkspace ? ucfirst((string) ($activeWorkspace->role ?? 'Member')) : ucfirst((string) ($account->role ?? 'Staff'));
            $starterCards = $isWorkspace
                ? [
                    [
                        'icon' => 'layers',
                        'title' => 'Build Rate Catalogue',
                        'sub' => 'Generate ready-to-save rates with 1-click add',
                        'prompt' => 'Create 5 Rate Catalogue items for modular kitchen & wardrobes',
                    ],
                    [
                        'icon' => 'group',
                        'title' => 'Leads & Follow-ups',
                        'sub' => 'Review enquiries & pending callbacks',
                        'prompt' => 'Summarize my current studio leads & pending tasks',
                    ],
                    [
                        'icon' => 'clipboard',
                        'title' => 'BOQs & Quotations',
                        'sub' => 'Check active BOQ totals & quote status',
                        'prompt' => 'Review my active BOQs & saved quotations',
                    ],
                    [
                        'icon' => 'message',
                        'title' => 'WhatsApp Proposal Draft',
                        'sub' => 'Polite client follow-up for latest quote',
                        'prompt' => 'Draft a polite WhatsApp message for my latest quotation',
                    ],
                ]
                : [
                    [
                        'icon' => 'building',
                        'title' => 'Active Studios & Trials',
                        'sub' => 'Overview of customer workspaces',
                        'prompt' => 'Summarize active studios & subscriptions',
                    ],
                    [
                        'icon' => 'chart',
                        'title' => 'Revenue & Support Desk',
                        'sub' => 'Check billing & open ticket workload',
                        'prompt' => 'Show SaaS revenue & open support desk workload',
                    ],
                ];
        @endphp
        <dialog
            id="atelier-ai-drawer"
            class="drawer ai-copilot-drawer"
            aria-labelledby="atelier-ai-drawer-title"
            closedby="any"
        >
            <div
                class="ai-copilot-shell"
                data-ai-copilot
                data-ai-ask-url="{{ $askUrl }}"
                data-ai-apply-url="{{ $applyUrl }}"
                data-ai-csrf="{{ csrf_token() }}"
            >
                <header class="ai-copilot-head">
                    <div class="ai-head-identity">
                        <div class="ai-orb" aria-hidden="true">
                            <x-icon name="sparkle" />
                        </div>
                        <div class="ai-head-copy">
                            <div class="ai-head-title-row">
                                <h2 id="atelier-ai-drawer-title">Aura</h2>
                                <span class="ai-live-pill {{ $statusBadge['connected'] ? 'is-live' : 'is-offline' }}">
                                    <span class="ai-live-dot" aria-hidden="true"></span>
                                    <span data-ai-active-model>{{ $statusBadge['label'] }}</span>
                                </span>
                            </div>
                            <p class="ai-head-sub">
                                <x-icon name="shield" />
                                <span>{{ $scopeTitle }} · {{ $roleTitle }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="ai-head-actions">
                        <button type="button" class="ai-head-btn" data-ai-reset title="Start a fresh chat" aria-label="New chat">
                            <x-icon name="history" />
                            <span>New</span>
                        </button>
                        @if($canConfigure)
                            <a class="ai-head-btn" href="{{ $settingsUrl }}" data-dialog-close title="AI Connect API Settings" aria-label="AI Connect settings">
                                <x-icon name="settings" />
                            </a>
                        @endif
                        <button type="button" class="ai-head-btn ai-head-close" data-dialog-close title="Close" aria-label="Close Panel AI Assistant">
                            <x-icon name="close" />
                        </button>
                    </div>
                </header>

                <div class="ai-chat-feed" data-ai-chat-feed aria-live="polite">
                    <section class="ai-starter" data-ai-starter>
                        <div class="ai-starter-hero">
                            <div class="ai-starter-badge">
                                <x-icon name="sparkle" />
                                <span>{{ $isWorkspace ? 'Aura · Studio Co-Pilot' : 'Aura · Platform Co-Pilot' }}</span>
                            </div>
                            <h3>How can I help with <span>{{ $scopeTitle }}</span> today?</h3>
                            <p>{{ $isWorkspace ? 'Ask about your BOQs, quotations, leads, or generate Rate Catalogue items & categories in 1 click. Strictly isolated to your workspace.' : 'Ask about active customer studios, SaaS subscriptions, billing revenue, or support desk workload. Strictly gated by your platform role.' }}</p>
                        </div>

                        <div class="ai-starter-grid" aria-label="{{ $isWorkspace ? 'Quick studio actions' : 'Quick platform actions' }}">
                            @foreach($starterCards as $card)
                                <button type="button" class="ai-starter-card" data-ai-quick-prompt="{{ $card['prompt'] }}">
                                    <span class="ai-starter-icon" aria-hidden="true">
                                        <x-icon :name="$card['icon']" />
                                    </span>
                                    <span class="ai-starter-text">
                                        <strong>{{ $card['title'] }}</strong>
                                        <small>{{ $card['sub'] }}</small>
                                    </span>
                                    <x-icon name="forward" />
                                </button>
                            @endforeach
                        </div>
                    </section>

                    <div class="ai-messages-list" data-ai-messages></div>
                </div>

                <footer class="ai-composer-dock">
                    <form class="ai-composer-form" data-ai-chat-form>
                        <div class="ai-composer-box">
                            <textarea
                                name="prompt"
                                rows="1"
                                maxlength="1200"
                                required
                                placeholder="{{ $isWorkspace ? 'Ask anything about your studio, or say \'rate catalogue bana do\'…' : 'Ask about active studios, subscriptions, revenue, or open tickets…' }}"
                                aria-label="Ask Panel AI Assistant"
                                data-ai-chat-input
                            ></textarea>
                            <div class="ai-composer-foot">
                                <span class="ai-composer-foot-note"><x-icon name="shield" /> Isolated to {{ $scopeTitle }} · Zero cross-client or credential access</span>
                                <kbd>Enter</kbd>
                                <button type="submit" class="ai-send-btn" data-ai-chat-submit aria-label="Send message" title="Send (Enter)">
                                    <x-icon name="send" />
                                </button>
                            </div>
                        </div>
                    </form>
                </footer>
            </div>
        </dialog>
    @endif
@endif
