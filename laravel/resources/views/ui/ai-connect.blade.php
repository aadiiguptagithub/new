@use('App\Domain\Identity\Panel')
@php
    $isWorkspace = $panel === Panel::Workspace;
    $activeProvider = $connection['provider'] ?? 'dl_deepseek';
    $activePreset = $providers[$activeProvider] ?? reset($providers);
    $switchedOff = $switchedOff ?? false;
    $ownKey = (bool) ($connection['has_key'] ?? false);
    $isConnected = ! $switchedOff && (bool) ($connection['enabled'] ?? false) && $ownKey;
    // A studio that switched its own key off has no AI at all: the shared one only steps in where no key is saved.
    $usingShared = $isWorkspace && ! $switchedOff && ! $ownKey && (bool) ($connection['platform_shared_available'] ?? false);
    $updateRoute = $isWorkspace ? route('workspace.ai.update') : route('platform.ai.update');
    $testRoute = $isWorkspace ? route('workspace.ai.test') : route('platform.ai.test');
@endphp
@component('layouts.panel', [
    'panel' => $panel,
    'account' => $account,
    'title' => 'AI Connect',
    'description' => $isWorkspace
        ? 'Connect Google AI Studio (Gemini), ChatGPT (OpenAI), DeepSeek (dl.new), or any OpenAI-compatible API strictly scoped to this studio workspace.'
        : 'Configure the platform AI engine (Google AI Studio, ChatGPT, DeepSeek / dl.new, or custom API) with strict panel & tenant isolation.',
])
    @slot('pageActions')
        <x-button type="button" data-dialog-open="atelier-ai-drawer"><x-icon name="sparkle" />Open Aura</x-button>
        @if($connection['has_key'] ?? false)
            <form method="post" action="{{ $testRoute }}">
                @csrf
                <x-button type="submit"><x-icon name="plug" />Test connection</x-button>
            </form>
        @endif
    @endslot

    @if($switchedOff)
        <div class="notice" role="status">{{ \App\Domain\Ai\AiCompanyControl::SWITCHED_OFF }}</div>
    @endif

    @if($isWorkspace)
        <x-kpi-cards :items="[
            ['label' => 'AI status', 'value' => $isConnected ? 'Connected' : ($usingShared ? 'Shared Active' : ($switchedOff ? 'Switched off' : 'Off')), 'note' => $isConnected ? 'Encrypted workspace key active' : ($usingShared ? 'Using platform AI connection' : ($switchedOff ? 'By the app\'s support team' : ($ownKey ? 'Your key is saved but not enabled' : 'Paste an API key to activate'))), 'icon' => 'sparkle'],
            ['label' => 'Active provider', 'value' => $providers[$activeProvider]['label'] ?? 'DeepSeek', 'note' => 'Answers in this studio come from here', 'icon' => 'globe'],
            ['label' => 'Selected model', 'value' => \Illuminate\Support\Str::limit(\Illuminate\Support\Str::afterLast((string) ($connection['model'] ?? 'deepseek/deepseek-v4.1-flash-1017'), '/'), 24), 'note' => 'Change it in the form below', 'icon' => 'layers'],
            ['label' => 'Security boundary', 'value' => 'Panel Locked', 'note' => 'Zero cross-tenant, password, or off-topic leaks', 'icon' => 'shield'],
        ]" />
    @else
        <x-kpi-cards :items="[
            ['label' => 'Platform AI status', 'value' => $isConnected ? 'Connected' : 'Off', 'note' => $isConnected ? 'Encrypted key active' : 'Configure key below', 'icon' => 'sparkle'],
            ['label' => 'Active provider', 'value' => $providers[$activeProvider]['label'] ?? 'Universal adapter', 'note' => 'Answers in both panels come from here', 'icon' => 'globe'],
            ['label' => 'Selected model', 'value' => \Illuminate\Support\Str::limit(\Illuminate\Support\Str::afterLast((string) ($connection['model'] ?? 'Not set'), '/'), 24), 'note' => 'Change it in the form below', 'icon' => 'layers'],
            ['label' => 'Workspace sharing', 'value' => ($connection['share_with_workspaces'] ?? false) ? 'Enabled' : 'Private', 'note' => 'Fallback for studios without BYOK', 'icon' => 'shield'],
        ]" />
    @endif

    <div class="ai-settings-grid" data-ai-settings-root data-ai-presets="{{ json_encode($providers) }}">
        <x-card title="Connect AI Provider" description="Switch anytime between Google AI Studio (Gemini), ChatGPT (OpenAI), DeepSeek (dl.new / official), or any custom HTTPS endpoint.">
            <form method="post" action="{{ $updateRoute }}" class="stack" data-ai-connect-form>
                @csrf
                <input type="hidden" name="revision" value="{{ $connection['revision'] ?? 0 }}">

                <div class="ai-provider-cards" role="radiogroup" aria-label="Choose AI Provider">
                    @foreach($providers as $pKey => $pMeta)
                        <label class="ai-provider-card">
                            <input
                                type="radio"
                                name="provider"
                                value="{{ $pKey }}"
                                data-ai-provider-radio
                                data-base-url="{{ $pMeta['base_url'] }}"
                                data-default-model="{{ $pMeta['default_model'] }}"
                                data-key-hint="{{ $pMeta['key_hint'] }}"
                                @checked($activeProvider === $pKey)
                            >
                            <span class="ai-provider-card-body">
                                <strong>{{ $pMeta['label'] }}</strong>
                                <small>{{ $pMeta['default_model'] }}</small>
                            </span>
                        </label>
                    @endforeach
                </div>

                <div class="ai-two-fields">
                    <div class="field">
                        <label for="ai-base-url">API Base URL (HTTPS)</label>
                        <input
                            id="ai-base-url"
                            name="base_url"
                            type="url"
                            required
                            maxlength="255"
                            value="{{ old('base_url', $connection['base_url'] ?? $activePreset['base_url']) }}"
                            data-ai-base-url
                        >
                        @error('base_url')<span class="field-error">{{ $message }}</span>@enderror
                    </div>

                    <div class="field">
                        <label for="ai-model-id">Model ID</label>
                        <input
                            id="ai-model-id"
                            name="model"
                            type="text"
                            required
                            maxlength="120"
                            value="{{ old('model', $connection['model'] ?? $activePreset['default_model']) }}"
                            data-ai-model-input
                        >
                        @error('model')<span class="field-error">{{ $message }}</span>@enderror
                    </div>
                </div>

                <div class="field">
                    <label for="ai-api-key">
                        API Key
                        @if($connection['has_key'] ?? false)
                            <span class="badge">Saved ({{ $connection['masked_key'] }})</span>
                        @endif
                    </label>
                    <input
                        id="ai-api-key"
                        name="api_key"
                        type="password"
                        autocomplete="new-password"
                        maxlength="512"
                        placeholder="{{ ($connection['has_key'] ?? false) ? 'Leave blank to keep saved encrypted key ('.$connection['masked_key'].')' : 'Paste API key (e.g. '.($activePreset['key_hint'] ?? 'dl_sk_...').')' }}"
                        data-ai-key-input
                    >
                    <small class="muted">AES-256 encrypted at rest in MySQL. Never exposed in HTML, browser storage, settings exports, or logs.</small>
                    @error('api_key')<span class="field-error">{{ $message }}</span>@enderror
                </div>

                <div class="ai-toggle-list">
                    <label class="ai-toggle-row">
                        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $connection['enabled'] ?? false))>
                        <span>
                            <strong>{{ $isWorkspace ? 'Enable custom studio AI key' : 'Enable AI Assistant on this panel' }}</strong>
                            <small class="muted">{{ match (true) {
                                ! $isWorkspace => 'Turn off anytime to pause AI completions immediately without losing your saved configuration.',
                                $ownKey => 'On: the AI of this studio answers with your own key. Off: AI is off for the whole studio, and your key stays saved.',
                                $connection['platform_shared_available'] ?? false => 'On: the AI of this studio answers with the key you paste above. Off: this studio uses the shared AI of the app.',
                                default => 'On: the AI of this studio answers with the key you paste above. Off: this studio has no AI.',
                            } }}</small>
                        </span>
                    </label>

                    @if($isWorkspace)
                        <input type="hidden" name="share_client_data" value="0">
                        <label class="ai-toggle-row">
                            <input type="checkbox" name="share_client_data" value="1" @checked(old('share_client_data', $clientDataShared))>
                            <span>
                                <strong>Send client names, phone numbers and emails to the AI service</strong>
                                <small class="muted">Off (recommended): they stay in this app. The AI service reads "Client 1" or "Phone 1" instead, and you still see the real name in the answer. On: they are sent as they are.</small>
                                <small class="muted">Sent in both cases: your question, and the BOQ items, rates, totals, tasks and remarks it needs. A new name or an address that somebody types, and voice recordings, are sent as they are.</small>
                            </span>
                        </label>

                        <input type="hidden" name="look_up_records" value="0">
                        <label class="ai-toggle-row">
                            <input type="checkbox" name="look_up_records" value="1" @checked(old('look_up_records', $recordsLookedUp))>
                            <span>
                                <strong>Let the assistant look up this studio's own records</strong>
                                <small class="muted">On: for each question the app looks for the leads, clients, site visits, BOQs, quotations, projects and rates that fit, and adds what they say. New and changed records are included by themselves. Everybody gets answers only from the records they can open. Off: the assistant sees only today's numbers and the newest entries.</small>
                                <small class="muted">The search stays in this app, is kept apart for this studio, and is never used for another company.@if($recordsLookedUp && $recordsKnown > 0) It knows {{ number_format($recordsKnown) }} {{ $recordsKnown === 1 ? 'record' : 'records' }} now.@endif</small>
                            </span>
                        </label>
                    @endif

                    @if(! $isWorkspace)
                        <label class="ai-toggle-row">
                            <input type="checkbox" name="share_with_workspaces" value="1" @checked(old('share_with_workspaces', $connection['share_with_workspaces'] ?? false))>
                            <span>
                                <strong>Allow customer studio workspaces without their own key to use this connection</strong>
                                <small class="muted">Each studio still receives ONLY its own isolated tenant context — never cross-tenant data.</small>
                            </span>
                        </label>
                    @endif

                    @if($connection['has_key'] ?? false)
                        <label class="ai-toggle-row">
                            <input type="checkbox" name="clear_key" value="1">
                            <span>
                                <strong>Remove saved encrypted API key</strong>
                                <small class="muted">Permanently wipes the stored API key on save.</small>
                            </span>
                        </label>
                    @endif
                </div>

                <x-admin-password-confirm id="ai-connect-admin-password" />

                <div class="row">
                    <x-button primary type="submit"><x-icon name="check" />Save AI connection</x-button>
                    <x-button type="button" data-dialog-open="atelier-ai-drawer"><x-icon name="sparkle" />Try Aura</x-button>
                </div>
            </form>
        </x-card>

        <div class="stack">
            @if(($recentChanges ?? []) !== [])
                <x-card title="Last changes" description="Who changed the AI connection of this studio. The key itself is never recorded.">
                    <div class="ntf-feed">
                        @foreach($recentChanges as $change)
                            <div class="ntf-row">
                                <span class="ntf-row-icon" aria-hidden="true"><x-icon name="history" /></span>
                                <div class="ntf-row-body">
                                    <h3 class="ntf-row-title">{{ $change['by'] }} · {{ $change['when'] }}</h3>
                                    <p class="ntf-row-desc">{{ $change['what'] }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </x-card>
            @endif

            <x-card title="Built-in Security & Syllabus Guardrails" description="Four strict server-side protections run on every single AI question.">
                <div class="ntf-feed">
                    <div class="ntf-row">
                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="shield" /></span>
                        <div class="ntf-row-body">
                            <h3 class="ntf-row-title">1. Strict Single-Workspace Data Isolation</h3>
                            <p class="ntf-row-desc">The AI model has zero database/SQL access. PHP injects only read-only summary data matching your active workspace &amp; role permissions.</p>
                        </div>
                    </div>
                    <div class="ntf-row">
                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="ban" /></span>
                        <div class="ntf-row-body">
                            <h3 class="ntf-row-title">2. Zero IDs, Passwords, OTPs or API Secrets</h3>
                            <p class="ntf-row-desc">Passwords, OTP codes, API keys, tokens, and internal IDs are never loaded into prompts and are blocked deterministically in 0 ms.</p>
                        </div>
                    </div>
                    <div class="ntf-row">
                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="book" /></span>
                        <div class="ntf-row-body">
                            <h3 class="ntf-row-title">3. In-Syllabus Studio Topics Only</h3>
                            <p class="ntf-row-desc">Off-topic queries (movies, sports, politics, coding homework, trivia) are automatically declined — answers stay 100% focused on your Atelier BOQ panel.</p>
                        </div>
                    </div>
                    <div class="ntf-row">
                        <span class="ntf-row-icon" aria-hidden="true"><x-icon name="settings" /></span>
                        <div class="ntf-row-body">
                            <h3 class="ntf-row-title">4. 1-Switch Modular Removal</h3>
                            <p class="ntf-row-desc">Disable per workspace above or set <code>ATELIER_AI_ENABLED=false</code> in <code>.env</code> to remove all AI UI &amp; endpoints cleanly anytime.</p>
                        </div>
                    </div>
                </div>
            </x-card>

            <x-card title="Quick Provider Reference" description="Ready-to-paste Base URLs & default models.">
                <div class="stack text-sm">
                    <div class="ai-preset-tip">
                        <strong>DeepSeek via dl.new</strong>
                        <code>https://api.dl.new/v1</code> · <code>deepseek/deepseek-v4.1-flash-1017</code>
                    </div>
                    <div class="ai-preset-tip">
                        <strong>Google AI Studio (Gemini)</strong>
                        <code>https://generativelanguage.googleapis.com/v1beta</code> · <code>gemini-2.5-flash</code>
                    </div>
                    <div class="ai-preset-tip">
                        <strong>ChatGPT (OpenAI)</strong>
                        <code>https://api.openai.com/v1</code> · <code>gpt-4o-mini</code>
                    </div>
                </div>
            </x-card>
        </div>
    </div>
@endcomponent
