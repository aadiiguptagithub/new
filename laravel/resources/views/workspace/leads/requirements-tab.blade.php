{{-- Lead page · Requirements: send a questionnaire, see which ones went out, read the answers, and the notes of the enquiry.
     Needs $questionnaireChoices (LeadForms::choices), $shares (LeadForms::sent) and $responses. --}}
@use('App\Support\DisplayTime')
@use('App\Support\FormAnswer')
@php
    $questionTypes = ['text' => 'Short text', 'location' => 'Address + Google Map', 'textarea' => 'Long text', 'number' => 'Number', 'date' => 'Date', 'select' => 'Dropdown'];
    $questionnaireGroups = [
        'ready' => ['Ready-made', 'Come with the app, ready to send'],
        'own' => ['Made by your studio', 'Written by your team, here or during a call'],
    ];
    $allChoices = [...$questionnaireChoices['ready'], ...$questionnaireChoices['own']];
    $chosen = collect($allChoices)->firstWhere('value', old('form')) ?? $allChoices[0];
    $previewOf = static fn (array $choice): array => array_map(static fn (array $field): array => [
        'label' => $field['label'],
        'hint' => ($questionTypes[$field['type']] ?? 'Answer').(! empty($field['required']) ? ' · must be answered' : ''),
    ], $choice['fields']);
    $shareStates = ['waiting' => ['Waiting for answer', 'warning'], 'answered' => ['Answered', 'success'], 'expired' => ['Expired', 'danger'], 'revoked' => ['Revoked', 'neutral']];
    $requirementLines = FormAnswer::lines($lead->requirements);
@endphp
<section class="card lead-detail-card ld-pro-card">
    <div class="lead-detail-card-heading">
        <div class="ld-card-title-wrap">
            <h2><x-icon name="form" />Client questionnaire <x-info-tip text="Generate a private, expiring form link to collect room-wise preferences and design briefs directly from the client." /></h2>
            <p class="ld-card-sub">Choose a questionnaire, check its questions, and share a private link with the client.</p>
        </div>
        @can(App\Domain\Identity\Permission::ManageCompany->value)<a class="button" href="{{ route('workspace.questionnaires.index') }}">Manage templates</a>@endcan
    </div>
    @if(session('questionnaire_url'))
        @php
            $qUrl = session('questionnaire_url');
            $waDigits = preg_replace('/\D+/', '', (string) (($intake['whatsapp'] ?? null) ?: $lead->phone));
            if (strlen($waDigits) === 10) {
                $waDigits = '91'.$waDigits;
            }
            $waText = 'Hello '.$lead->name.', please share your interior project requirements using this form link: '.$qUrl;
        @endphp
        <div class="card stack v61-share-banner">
            <strong>Client questionnaire link ready</strong>
            <p class="muted">Send this private link to {{ $lead->name }} now: for safety it is shown only this once. Their answers appear under Client responses below.</p>
            <x-input id="lead-questionnaire-url" name="questionnaire_link" label="Client questionnaire URL" :value="$qUrl" readonly />
            <div class="row">
                <x-button primary type="button" :data-copy-text="$qUrl">Copy link</x-button>
                @if($waDigits !== '')
                    <a class="button client-whatsapp" href="https://wa.me/{{ $waDigits }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener noreferrer"><x-icon name="whatsapp" />Send on WhatsApp</a>
                @endif
                <a class="button" href="{{ $qUrl }}" target="_blank" rel="noopener noreferrer">Open form</a>
            </div>
        </div>
    @endif
    <form method="post" action="{{ route('workspace.leads.questionnaires.store', $lead->public_id) }}" class="lead-questionnaire-layout" data-lead-questionnaire data-submit-once>
        @csrf
        <div class="lead-questionnaire-choices" id="lead-questionnaire-template" role="radiogroup" aria-label="Questionnaire template" tabindex="-1">
            @foreach($questionnaireGroups as $group => [$groupName, $groupHint])
                <fieldset class="lead-questionnaire-group" data-questionnaire-group="{{ $group }}">
                    <legend><strong>{{ $groupName }}</strong> <span class="ld-count-chip">{{ count($questionnaireChoices[$group]) }}</span> <small>{{ $groupHint }}</small></legend>
                    @forelse($questionnaireChoices[$group] as $choice)
                        <label class="lead-questionnaire-choice">
                            <input type="radio" name="form" value="{{ $choice['value'] }}" data-title="{{ $choice['title'] }}" data-questions="{{ json_encode($previewOf($choice), JSON_THROW_ON_ERROR) }}" required @checked($choice['value'] === $chosen['value'])>
                            <span class="lead-questionnaire-name">{{ $choice['title'] }}</span>
                            <small>{{ count($choice['fields']) }} {{ Str::plural('question', count($choice['fields'])) }} · {{ $choice['sent'] === 0 ? 'not sent yet' : 'sent '.$choice['sent'].' '.Str::plural('time', $choice['sent']) }}</small>
                            <small class="lead-questionnaire-peek">{{ implode(' · ', array_column($choice['fields'], 'label')) }}</small>
                        </label>
                    @empty
                        <p class="lead-questionnaire-none">Your studio has not written one yet. The ready-made ones above work for most clients.</p>
                    @endforelse
                </fieldset>
            @endforeach
        </div>
        <section class="lead-questionnaire-preview" aria-label="Questionnaire preview">
            <h3 data-lead-questionnaire-title>{{ $chosen['title'] }}</h3>
            <ol data-lead-questionnaire-questions>
                @foreach($previewOf($chosen) as $question)
                    <li><strong>{{ $question['label'] }}</strong><small>{{ $question['hint'] }}</small></li>
                @endforeach
            </ol>
            @error('form')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <div class="lead-questionnaire-send">
                <small class="muted">The client gets a private link. It works for 7 days and can be answered once.</small>
                <x-button primary><x-icon name="link" />Generate share link</x-button>
            </div>
        </section>
    </form>
</section>
<div class="lead-detail-columns is-even">
    <div class="lead-detail-column">
        <section class="card lead-detail-card ld-pro-card" id="lead-questionnaires-sent" data-questionnaires-sent>
            <div class="lead-detail-card-heading">
                <div class="ld-card-title-wrap">
                    <h2><x-icon name="send" />Sent to the client <x-info-tip text="The link itself is not stored, only a check of it, so it cannot be copied again later. Lost it? Make a new link." /></h2>
                    <p class="ld-card-sub">Every questionnaire link made for this lead and what became of it.</p>
                </div>
                <span class="ld-count-chip">{{ $shares->count() }}</span>
            </div>
            @forelse($shares as $share)
                @php [$stateName, $stateTone] = $shareStates[$share->state]; @endphp
                <article class="ld-share-row" data-share-state="{{ $share->state }}">
                    <div class="ld-share-row-text">
                        <div class="row"><strong>{{ $share->title }}</strong><x-badge :tone="$stateTone">{{ $stateName }}</x-badge></div>
                        <small>Sent {{ DisplayTime::format($share->created_at, 'd M Y, g:i a', true) }}@if($share->sender) by {{ $share->sender }}@endif{{ $share->call_reference === null ? '' : ' with a call' }}</small>
                        <small>
                            @switch($share->state)
                                @case('answered') Answered {{ DisplayTime::format($share->answered_at, 'd M Y, g:i a', true) }} @break
                                @case('revoked') Revoked {{ DisplayTime::format($share->revoked_at, 'd M Y, g:i a', true) }}. The client can no longer open it. @break
                                @case('expired') Expired {{ DisplayTime::format($share->expires_at, 'd M Y, g:i a', true) }} without an answer. @break
                                @default Active link · expires {{ DisplayTime::format($share->expires_at, 'd M Y, g:i a', true) }}
                            @endswitch
                        </small>
                    </div>
                    <div class="ld-share-row-actions">
                        @if($share->state === 'answered')
                            <a class="button" href="#answers-{{ $share->public_id }}">Read answers</a>
                        @elseif($share->archived_at === null && $share->questionnaire_for_leads)
                            @can(App\Domain\Identity\Permission::EditLeads->value)
                                <form method="post" action="{{ route('workspace.leads.questionnaires.store', $lead->public_id) }}" data-submit-once>
                                    @csrf
                                    <input type="hidden" name="form" value="{{ $share->form_id }}">
                                    <x-button>New link</x-button>
                                </form>
                            @endcan
                        @endif
                        @if($share->state === 'waiting')
                            <form method="post" action="{{ route('workspace.leads.questionnaires.revoke', [$lead->public_id, $share->public_id]) }}" data-submit-once data-confirm="Revoke this link? The client can no longer open it.">
                                @csrf @method('DELETE')
                                <x-button>Revoke link</x-button>
                            </form>
                        @endif
                    </div>
                </article>
            @empty
                <div class="ld-empty-box">Nothing sent yet. Choose a questionnaire above and generate its link.</div>
            @endforelse
        </section>
        <section class="card lead-detail-card ld-pro-card">
            <div class="lead-detail-card-heading">
                <div class="ld-card-title-wrap">
                    <h2><x-icon name="list" />Project requirements &amp; Q&amp;A <x-info-tip text="Raw enquiry notes and form answers captured from this lead. Edit anytime via Edit profile." /></h2>
                    <p class="ld-card-sub">Structured brief compiled from initial enquiry and repeat submissions.</p>
                </div>
                <x-button type="button" data-dialog-open="lead-profile"><x-icon name="edit" />Edit requirements</x-button>
            </div>
            @if($requirementLines !== [])
                <div class="ld-req-list">
                    @foreach($requirementLines as $line)
                        @if($line['question'] !== null)
                            <div class="ld-req-item">
                                <span class="ld-req-key">{{ $line['question'] }}</span>
                                <span class="ld-req-val">{{ $line['answer'] }}</span>
                            </div>
                        @else
                            <p class="ld-req-note">{{ $line['answer'] }}</p>
                        @endif
                    @endforeach
                </div>
            @else
                <div class="ld-empty-box">No project requirements recorded yet.</div>
            @endif
        </section>
    </div>
    <section class="card lead-detail-card ld-pro-card" id="lead-questionnaire-answers">
        <div class="lead-detail-card-heading">
            <div class="ld-card-title-wrap">
                <h2><x-icon name="message" />Client responses ({{ $responses->total() }}) <x-info-tip text="Submitted client questionnaires appear here automatically with IST timestamps." /></h2>
                <p class="ld-card-sub">What the client answered, newest first.</p>
            </div>
        </div>
        @forelse($responses as $response)
            @php
                $answers = json_decode($response->answers, true) ?: [];
                [$answered, $open] = collect(json_decode($response->fields, true) ?: [])->partition(fn (array $field): bool => trim((string) ($answers[$field['key']] ?? '')) !== '');
            @endphp
            <details class="v61-prev-calls" @if($response->share_id !== null) id="answers-{{ $response->share_id }}" @endif @if($loop->first) open @endif>
                <summary class="v61-prev-calls-summary">
                    <span>{{ $response->title }} · {{ DisplayTime::format($response->created_at, 'd M Y, g:i a', true) }}</span>
                    <span class="ld-rcpt-count">{{ $answered->count() }} of {{ $answered->count() + $open->count() }} answered</span>
                </summary>
                <dl class="ld-req-list v61-prev-calls-list">
                    @foreach($answered as $field)
                        <div class="ld-req-item">
                            <dt class="ld-req-key">{{ $field['label'] }}</dt>
                            <dd class="ld-req-val">
                                @if(($field['type'] ?? '') === 'date' && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string) $answers[$field['key']]) === 1)
                                    <time datetime="{{ $answers[$field['key']] }}">{{ \Carbon\CarbonImmutable::parse($answers[$field['key']])->format('j M Y') }}</time>
                                @else
                                    {{ FormAnswer::readable($answers[$field['key']], $field['label']) }}
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
                @if($open->isNotEmpty())
                    <p class="ld-req-open">Left empty: {{ $open->pluck('label')->implode(', ') }}</p>
                @endif
            </details>
        @empty
            <div class="ld-empty-box">No questionnaire answers received yet. Generate a link above and share it with the client.</div>
        @endforelse
        @if($responses->total() > 0)
            {{ $responses->links() }}
        @endif
    </section>
</div>
