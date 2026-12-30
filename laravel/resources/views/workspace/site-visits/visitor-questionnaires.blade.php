@php
    $templateCount = $siteVisitTemplates?->total() ?? 0;
    $questionnaireCount = count($visitorQuestionnaires);
    $openTemplates = request()->has('page') || $questionnaireCount === 0;
    $openBuilder = old('note_operation') === 'questionnaire';
@endphp
<div class="sv-crm-wrap">
    @if($questionnaireError = \App\Support\VisitFormErrors::for('questionnaires', $errors))
        <p class="field-error" role="alert" data-visit-form-error="questionnaires">{{ $questionnaireError }}</p>
    @endif

    @if($editableVisitNotes)
        <div class="sv-crm-accordions">
            <details class="sv-crm-acc" @if($openTemplates) open @endif>
                <summary class="sv-crm-acc-head">
                    <span class="sv-crm-acc-left">
                        <span class="sv-crm-acc-icon sv-crm-acc-icon--brief" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/><path d="M9 21V9"/></svg>
                        </span>
                        <span class="sv-crm-acc-title">
                            <strong>Existing Site Visit templates</strong>
                            <small>Marked templates only · Click to add to this visit</small>
                        </span>
                    </span>
                    <span class="sv-crm-acc-right">
                        <span class="sv-crm-badge sv-crm-badge--brand">{{ $templateCount }}</span>
                        <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </span>
                </summary>
                <div class="sv-crm-acc-body">
                    @if($siteVisitTemplates->isEmpty())
                        <p class="sv-crm-empty">No templates marked for Site Visit. Create a custom questionnaire below, or mark a template in Call Questionnaires.</p>
                    @else
                        <div class="sv-vq-template-list">
                            @foreach($siteVisitTemplates as $template)
                                @php $fieldCount = count(json_decode($template->fields, true) ?: []); @endphp
                                <div class="sv-vq-template-row">
                                    <div class="sv-vq-template-info">
                                        <strong>{{ $template->title }}</strong>
                                        <div class="sv-vq-template-meta">
                                            <span class="sv-crm-chip sv-crm-chip--neutral">v{{ $template->revision }} · Site Visit</span>
                                            <span class="sv-crm-chip sv-crm-chip--brand">{{ $fieldCount }} {{ \Illuminate\Support\Str::plural('field', $fieldCount) }}</span>
                                        </div>
                                    </div>
                                    <form method="post" action="{{ route('workspace.site-visits.notes.store', [$task->lead_public_id, $task->public_id, 'template']) }}" data-submit-once class="sv-vq-template-action">
                                        @csrf
                                        <input type="hidden" name="visit_form" value="questionnaires">
                                        <input type="hidden" name="template" value="{{ $template->public_id }}">
                                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        <x-button type="submit">Use template</x-button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                        @if($siteVisitTemplates->hasPages())<div class="sv-crm-pager">{{ $siteVisitTemplates->links() }}</div>@endif
                    @endif
                </div>
            </details>

            <details class="sv-crm-acc" @if($openBuilder) open @endif>
                <summary class="sv-crm-acc-head">
                    <span class="sv-crm-acc-left">
                        <span class="sv-crm-acc-icon sv-crm-acc-icon--responses" aria-hidden="true">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
                        </span>
                        <span class="sv-crm-acc-title">
                            <strong>Create custom visitor questionnaire</strong>
                            <small>Add text, dropdown, number, date, location or multi-line questions</small>
                        </span>
                    </span>
                    <span class="sv-crm-acc-right">
                        <span class="sv-crm-badge sv-crm-badge--success">Builder</span>
                        <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    </span>
                </summary>
                <div class="sv-crm-acc-body">
                    <form method="post" action="{{ route('workspace.site-visits.notes.store', [$task->lead_public_id, $task->public_id, 'questionnaire']) }}" class="sv-vq-builder-form" data-submit-once>
                        @csrf
                        <input type="hidden" name="visit_form" value="questionnaires">
                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="note_operation" value="questionnaire">
                        <div class="sv-vq-title-row">
                            <label for="visit-questionnaire-title">Questionnaire title <span class="muted">(optional)</span></label>
                            <input id="visit-questionnaire-title" name="title" maxlength="100" value="{{ old('title') }}" placeholder="e.g. Kitchen &amp; Wardrobe Measurements">
                        </div>
                        <x-questionnaire-field-builder :definition="old('definition', '')" step="2" visit />
                        <div class="sv-vq-builder-footer">
                            <input type="hidden" name="save_as_template" value="0">
                            <label class="sv-vq-checkbox">
                                <input type="checkbox" name="save_as_template" value="1" @checked(old('save_as_template', true))>
                                <span>Save as reusable template</span>
                            </label>
                            <x-button type="submit" primary>Create questionnaire</x-button>
                        </div>
                    </form>
                </div>
            </details>
        </div>
    @endif

    <div class="sv-vq-active-section">
        <div class="sv-vq-section-bar">
            <h3>Visit questionnaires</h3>
            <span class="sv-crm-badge {{ $questionnaireCount > 0 ? 'sv-crm-badge--brand' : '' }}">{{ $questionnaireCount }}</span>
        </div>

        <div class="sv-crm-accordions">
            @forelse($visitorQuestionnaires as $questionnaire)
                @php
                    $canEditAnswers = $editableVisitNotes && ((int) $questionnaire['author_id'] === (int) $account->id || request()->attributes->get('membership')?->role === 'owner');
                    $reopenAnswers = old('questionnaire_id') === $questionnaire['id'];
                    $totalQ = count($questionnaire['questions']);
                    $answeredQ = collect($questionnaire['answers'] ?? [])->filter(fn ($v) => trim((string) $v) !== '')->count();
                @endphp
                <details class="sv-crm-acc" @if($loop->first || $reopenAnswers) open @endif>
                    <summary class="sv-crm-acc-head">
                        <span class="sv-crm-acc-left">
                            <span class="sv-crm-acc-icon sv-crm-acc-icon--remarks" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 14l2 2 4-4"/></svg>
                            </span>
                            <span class="sv-crm-acc-title">
                                <strong>{{ $questionnaire['title'] }}</strong>
                                <small>{{ $questionnaire['author_name'] }} · {{ \App\Support\DisplayTime::format($questionnaire['created_at'], 'd M Y, g:i a', true) }}@if(isset($questionnaire['template_id'])) · Template v{{ $questionnaire['template_revision'] }}@endif</small>
                            </span>
                        </span>
                        <span class="sv-crm-acc-right">
                            <span class="sv-crm-chip {{ $answeredQ > 0 ? 'sv-crm-chip--success' : 'sv-crm-chip--neutral' }}">{{ $answeredQ }}/{{ $totalQ }} answered</span>
                            <svg class="sv-crm-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                        </span>
                    </summary>
                    <div class="sv-crm-acc-body">
                        @if(($questionnaire['revision'] ?? 1) > 1)
                            <p class="sv-crm-remark-meta">Last updated by {{ $questionnaire['updated_by'] ?? $questionnaire['author_name'] }}</p>
                        @endif

                        @if($canEditAnswers)
                            <form method="post" action="{{ route('workspace.site-visits.notes.store', [$task->lead_public_id, $task->public_id, 'answers']) }}" class="sv-vq-answers-form" data-submit-once>
                                @csrf
                                <input type="hidden" name="visit_form" value="questionnaires">
                                <input type="hidden" name="questionnaire_id" value="{{ $questionnaire['id'] }}">
                                <input type="hidden" name="revision" value="{{ $questionnaire['revision'] }}">
                                <div class="sv-vq-answers-grid" data-vq-existing-grid>
                                    @foreach($questionnaire['questions'] as $index => $question)
                                        @php
                                            $field = $questionnaire['fields'][$index] ?? ['type' => 'textarea'];
                                            $answer = $reopenAnswers ? old('answers.'.$index, $questionnaire['answers'][$index] ?? '') : ($questionnaire['answers'][$index] ?? '');
                                            $isWide = ! in_array($field['type'], ['select', 'text', 'number', 'date'], true);
                                        @endphp
                                        <div class="field sv-vq-q-item {{ $isWide ? 'sv-vq-field-wide' : '' }}" data-vq-question-row="{{ $index }}">
                                            <div class="sv-vq-q-head">
                                                <label for="q-{{ $questionnaire['id'] }}-{{ $index }}" data-vq-label-text>{{ $question }}</label>
                                                <input type="text" class="sv-vq-label-input" name="question_labels[{{ $index }}]" value="{{ $question }}" maxlength="255" aria-label="Edit question label" data-vq-label-input hidden>
                                                <div class="sv-vq-q-tools">
                                                    <button type="button" class="sv-vq-q-tool" data-vq-edit-label title="Rename question" aria-label="Rename question"><x-icon name="edit" class="icon-inline" /></button>
                                                    <button type="button" class="sv-vq-q-tool sv-vq-q-tool--danger" data-vq-delete-existing="{{ $index }}" title="Remove this question" aria-label="Remove question"><x-icon name="close" class="icon-inline" /></button>
                                                </div>
                                            </div>
                                            @if($field['type'] === 'select')
                                                <select id="q-{{ $questionnaire['id'] }}-{{ $index }}" name="answers[{{ $index }}]">
                                                    <option value="">Choose (optional)</option>
                                                    @foreach($field['options'] ?? [] as $option)
                                                        <option value="{{ $option }}" @selected($answer === $option)>{{ $option }}</option>
                                                    @endforeach
                                                </select>
                                            @elseif(in_array($field['type'], ['text', 'number', 'date'], true))
                                                <input id="q-{{ $questionnaire['id'] }}-{{ $index }}" type="{{ $field['type'] }}" name="answers[{{ $index }}]" value="{{ $answer }}" @if($field['type'] === 'number') step="any" @else maxlength="4000" @endif>
                                            @else
                                                <textarea id="q-{{ $questionnaire['id'] }}-{{ $index }}" name="answers[{{ $index }}]" rows="2" maxlength="4000">{{ $answer }}</textarea>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                <div data-vq-removed-inputs hidden></div>
                                <div class="sv-vq-extra-list" data-vq-extra-list></div>
                                <div class="sv-vq-answers-footer">
                                    <button type="button" class="button sv-vq-add-q-btn" data-vq-add-question><x-icon name="add" />Add question</button>
                                    <div class="sv-vq-footer-btns">
                                        <span class="sv-crm-remark-meta">All fields optional</span>
                                        <x-button type="submit" primary>Save answers</x-button>
                                    </div>
                                </div>
                            </form>
                            <form method="post" action="{{ route('workspace.site-visits.questionnaires.destroy', [$task->lead_public_id, $task->public_id, $questionnaire['id']]) }}" class="sv-vq-delete-form" data-submit-once data-confirm="Delete this questionnaire and its saved answers from this visit?">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="button sv-remark-delete">Delete questionnaire</button>
                            </form>
                        @else
                            <dl class="sv-crm-qa-grid">
                                @foreach($questionnaire['questions'] as $index => $question)
                                    <div class="sv-crm-qa-item">
                                        <dt>{{ $question }}</dt>
                                        <dd>{{ $questionnaire['answers'][$index] ?? 'Not answered' }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                            @if(! empty($questionnaire['remark']))
                                <div class="sv-crm-feedback-note">
                                    <strong>Questionnaire remark</strong>
                                    <p>{{ $questionnaire['remark'] }}</p>
                                </div>
                            @endif
                        @endif
                    </div>
                </details>
            @empty
                <p class="sv-crm-empty">No visitor questionnaires added yet.@if($editableVisitNotes) Pick a BOQ template or create a custom questionnaire above.@endif</p>
            @endforelse
        </div>
    </div>

    @if(! $editableVisitNotes)
        <p class="sv-crm-remark-meta">Questionnaires are read-only. The assigned visitor can add and answer questionnaires before Final Submit.</p>
    @endif
</div>
