@php
    $canChat = $canChat ?? false;
    $openChats = $openChats ?? 0;
    $unreadReplies = $unreadReplies ?? 0;
    $guides = $guides ?? [];
    $faqs = $faqs ?? [];
@endphp
@component('layouts.panel', ['panel' => $panel, 'account' => $account, 'title' => 'Knowledge Base', 'description' => 'Guides and answers for the screens and features you use.', 'heroScreen' => 'help'])
    @slot('pageActions')
        @if($canChat)
            <a class="button" href="{{ route('workspace.tickets.support') }}"><x-icon name="message" />Support Chat @if($unreadReplies > 0)({{ $unreadReplies }} new)@endif</a>
            <a class="button button-primary" href="{{ route('workspace.tickets.support', ['new' => 1]) }}"><x-icon name="add" />Start new chat</a>
        @endif
    @endslot

    <div class="stack">
        @if(! empty($platformGeneral['status_notice'] ?? ''))
            <div class="ps-status-banner" role="status">
                <x-icon name="megaphone" />
                <span><strong>Platform status:</strong> {{ $platformGeneral['status_notice'] }}</span>
            </div>
        @endif

        <section class="hc-hero" aria-label="Live support desk">
            <div class="hc-hero-copy">
                <span class="hc-hero-badge"><span class="sc-live-dot" aria-hidden="true"></span> Direct SaaS Support Chat</span>
                <h2 class="hc-hero-title">{{ $canChat ? 'Need help with a BOQ, Quotation PDF, Website Popup, or Plan Upgrade?' : 'Need help with your work?' }}</h2>
                <p class="hc-hero-sub">
                    @if($canChat)
                        Chat directly with Platform Support in our WhatsApp-style support messenger — every message is workspace-isolated, saved in your thread history, and synced live.
                        @if($openChats > 0 || $unreadReplies > 0)
                            <strong>({{ $openChats }} open {{ $openChats === 1 ? 'chat' : 'chats' }}{{ $unreadReplies > 0 ? ' · '.$unreadReplies.' unread' : '' }})</strong>
                        @endif
                    @else
                        Browse the guides below for the screens you use. Workspace owners and company managers can start a live chat with Platform Support anytime.
                    @endif
                    @if(! empty($platformGeneral['support_email'] ?? '') || ! empty($platformGeneral['support_phone'] ?? ''))
                        <br><span>Direct desk: {{ implode(' · ', array_filter([$platformGeneral['support_email'] ?? '', $platformGeneral['support_phone'] ?? ''])) }}</span>
                    @endif
                </p>
            </div>
            <div class="hc-hero-actions">
                @if($canChat)
                    <a class="button button-primary" href="{{ route('workspace.tickets.support') }}"><x-icon name="headset" />Open Support Chat</a>
                    <a class="button" href="{{ route('workspace.tickets.support', ['new' => 1]) }}"><x-icon name="add" />New chat message</a>
                @endif
                <a class="button" href="{{ route('workspace.announcements.support') }}"><x-icon name="megaphone" />Announcements</a>
            </div>
        </section>

        @if($guides === [])
            <x-card title="Guides" description="Guides appear here for the screens your role can open.">
                <p class="muted">Your role does not have any workspace screens yet. Ask your studio admin to give you access.</p>
            </x-card>
        @else
            <x-card title="Guides for your work" description="Only the screens your role can open and the features in your studio’s plan are listed here.">
                <div class="hc-grid">
                    @foreach($guides as $index => $guide)
                        <article class="hc-step-card kb-guide">
                            <div class="hc-step-head">
                                <span class="hc-step-num">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                                <div>
                                    <h3 class="hc-step-title">{{ $guide['title'] }}</h3>
                                    <p class="kb-guide-intro">{{ $guide['intro'] }}</p>
                                </div>
                            </div>
                            <ul class="kb-topics">
                                @foreach($guide['topics'] as $topic)
                                    <li class="kb-topic">
                                        <a class="kb-topic-link" href="{{ $topic['href'] }}">{{ $topic['title'] }}<x-icon name="forward" /></a>
                                        <p class="kb-topic-text">{{ $topic['text'] }}</p>
                                    </li>
                                @endforeach
                            </ul>
                        </article>
                    @endforeach
                </div>
            </x-card>
        @endif

        @if($faqs !== [])
            <x-card title="Frequently asked questions" description="Quick answers for the features you use.">
                <div class="hc-faq-list">
                    @foreach($faqs as $faq)
                        <details class="hc-faq-item" @if($loop->first) open @endif>
                            <summary>{{ $faq['question'] }}</summary>
                            <p>{{ $faq['answer'] }}</p>
                        </details>
                    @endforeach
                </div>
            </x-card>
        @endif
    </div>
@endcomponent
