@props([
    'context' => 'general',
    'placeholder' => 'Describe your idea in short — Aura will fill the fields below…',
    'label' => 'Aura Smart Fill',
])
@if(\App\Domain\Ai\AiConnectionStore::featureEnabled() && \App\Http\PanelResolver::area(request()) === 'workspace')
    <div
        class="ai-autofill-bar"
        data-ai-autofill
        data-ai-autofill-url="{{ route('workspace.ai.autofill') }}"
        data-ai-autofill-context="{{ $context }}"
        data-ai-csrf="{{ csrf_token() }}"
    >
        <div class="ai-autofill-head">
            <span class="ai-autofill-badge">
                <x-icon name="sparkle" />
                <strong>{{ $label }}</strong>
            </span>
            <span class="ai-autofill-hint" data-ai-autofill-status>Write a quick idea &amp; auto-fill fields</span>
        </div>
        <div class="ai-autofill-controls">
            <input
                type="text"
                class="ai-autofill-input"
                maxlength="800"
                autocomplete="off"
                placeholder="{{ $placeholder }}"
                aria-label="{{ $label }}"
                data-ai-autofill-input
            >
            <button type="button" class="ai-autofill-btn" data-ai-autofill-submit>
                <x-icon name="sparkle" />
                <span data-ai-autofill-btn-text>Auto-fill</span>
            </button>
        </div>
    </div>
@endif
