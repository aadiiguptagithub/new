<?php

namespace App\Domain\Crm;

use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SiteVisitClientNotes
{
    public function __construct(private TenantContext $context, private SiteVisitWorkflow $workflow, private LeadDirectory $leads) {}

    public function crmContext(int $leadId): array
    {
        $tenant = $this->context->id();
        $responses = DB::table('lead_form_responses as response')
            ->join('lead_form_versions as version', fn ($join) => $join->on('version.id', '=', 'response.version_id')->on('version.tenant_id', '=', 'response.tenant_id'))
            ->where('response.tenant_id', $tenant)->where('response.lead_id', $leadId)
            ->orderByDesc('response.id')->paginate(10, ['response.answers', 'response.created_at', 'version.title', 'version.fields'], 'crm_responses_page')->withQueryString();
        $questionnaires = DB::table('lead_questionnaire_shares as share')
            ->join('lead_form_versions as version', fn ($join) => $join->on('version.id', '=', 'share.version_id')->on('version.tenant_id', '=', 'share.tenant_id'))
            ->where('share.tenant_id', $tenant)->where('share.lead_id', $leadId)->whereNull('share.revoked_at')->where('share.expires_at', '>', now())
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('lead_form_responses as response')
                ->whereColumn('response.tenant_id', 'share.tenant_id')->whereColumn('response.share_id', 'share.id'))
            ->orderByDesc('share.id')->paginate(10, ['version.title', 'version.fields', 'share.created_at'], 'crm_questionnaires_page')->withQueryString();
        $remarks = DB::table('lead_activity as activity')->leftJoin('users as author', 'author.id', '=', 'activity.user_id')
            ->where('activity.tenant_id', $tenant)->where('activity.lead_id', $leadId)->whereIn('activity.kind', ['lead.conversation', 'lead.call'])
            ->where(fn ($query) => $query->where(fn ($body) => $body->whereNotNull('activity.body')->where('activity.body', '<>', ''))
                ->orWhereNotNull('activity.details->internal_feedback'))
            ->orderByDesc('activity.id')->paginate(10, ['activity.kind', 'activity.body', 'activity.details', 'activity.created_at', 'author.name as author_name'], 'crm_notes_page')->withQueryString();

        return compact('responses', 'questionnaires', 'remarks');
    }

    public static function answerText(mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_filter(array_map(self::answerText(...), $value), fn ($text) => $text !== ''));
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    public function save(string $leadRef, string $taskRef, User $actor, string $operation, array $data): string
    {
        return DB::transaction(function () use ($leadRef, $taskRef, $actor, $operation, $data): string {
            $tenant = $this->context->id();
            DB::table('tenants')->where('id', $tenant)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $member = DB::table('memberships as member')->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
                ->where('member.tenant_id', $tenant)->where('member.user_id', $actor->id)->where('member.status', 'active')
                ->lockForUpdate()->firstOrFail(['member.*', 'role.permissions as custom_role_permissions']);
            [$lead, $task] = $this->workflow->task($leadRef, $taskRef);
            abort_unless($this->workflow->canHandleVisit($member, $task), 403);
            $isSupervisor = empty($member->custom_role_id) && in_array($member->role, ['owner', 'site_visitor_lead'], true);
            abort_unless($task->state === 'open' && $task->visit_submitted_at === null, 422, 'Submitted visit questionnaires and remarks are read-only.');
            $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $collectionKey = in_array($operation, ['remark', 'remark-delete'], true) ? 'visitor_remarks' : 'visitor_questionnaires';
            $entries = $report[$collectionKey] ?? [];
            $timestamp = now('UTC')->toIso8601String();
            if ($operation === 'remark-delete') {
                $index = array_search($data['remark_id'], array_column($entries, 'id'), true);
                abort_if($index === false, 404);
                abort_unless($isSupervisor || (int) $entries[$index]['author_id'] === (int) $actor->id, 403,
                    'Only the remark author, Site Visitor Lead, or Owner/Admin can delete this remark.');
                $id = $entries[$index]['id'];
                array_splice($entries, $index, 1);
            } elseif ($operation === 'questionnaire-delete') {
                $index = array_search($data['questionnaire_id'], array_column($entries, 'id'), true);
                abort_if($index === false, 404);
                abort_unless($isSupervisor || (int) $entries[$index]['author_id'] === (int) $actor->id, 403,
                    'Only the questionnaire author, Site Visitor Lead, or Owner/Admin can delete this questionnaire.');
                $id = $entries[$index]['id'];
                array_splice($entries, $index, 1);
            } elseif ($operation === 'answers') {
                $index = array_search($data['questionnaire_id'], array_column($entries, 'id'), true);
                abort_if($index === false, 404);
                abort_unless($isSupervisor || (int) $entries[$index]['author_id'] === (int) $actor->id, 403, 'Only the questionnaire author, Site Visitor Lead, or Owner/Admin can edit these answers.');
                if ((int) $entries[$index]['revision'] !== (int) $data['revision']) {
                    abort(409, 'The questionnaire changed. Reload before saving.');
                }
                $removedSet = array_fill_keys(array_map('intval', $data['removed_questions'] ?? []), true);
                $answers = $data['answers'] ?? [];
                if (array_diff(array_map('strval', array_keys($answers)), array_map('strval', array_keys($entries[$index]['questions']))) !== []) {
                    throw ValidationException::withMessages(['answers' => 'Use the questions in this visit questionnaire.']);
                }
                $rules = [];
                foreach ($entries[$index]['fields'] ?? [] as $fieldIndex => $field) {
                    if (isset($removedSet[(int) $fieldIndex])) {
                        continue;
                    }
                    $rules['answers.'.$fieldIndex] = match ($field['type']) {
                        'number' => ['nullable', 'numeric'],
                        'date' => ['nullable', 'date_format:Y-m-d'],
                        'select' => ['nullable', Rule::in($field['options'] ?? [])],
                        default => ['nullable', 'string'],
                    };
                }
                Validator::make(['answers' => $answers], $rules)->validate();

                $editedLabels = $data['question_labels'] ?? [];
                $newQuestions = [];
                $newFields = [];
                $newAnswers = [];
                foreach ($entries[$index]['questions'] as $oldIdx => $oldQuestion) {
                    if (isset($removedSet[(int) $oldIdx])) {
                        continue;
                    }
                    $label = trim((string) ($editedLabels[$oldIdx] ?? $oldQuestion));
                    if ($label === '') {
                        $label = (string) $oldQuestion;
                    }
                    $fieldDef = $entries[$index]['fields'][$oldIdx] ?? ['type' => 'textarea', 'required' => false, 'options' => []];
                    $newPos = count($newQuestions);
                    $newQuestions[] = $label;
                    $newFields[] = array_replace($fieldDef, [
                        'key' => 'field_'.($newPos + 1),
                        'label' => $label,
                    ]);
                    $newAnswers[$newPos] = $answers[$oldIdx] ?? ($entries[$index]['answers'][$oldIdx] ?? '');
                }

                foreach ($data['extra_questions'] ?? [] as $extra) {
                    $label = trim((string) ($extra['label'] ?? ''));
                    if ($label === '' || count($newQuestions) >= 45) {
                        continue;
                    }
                    $type = in_array($extra['type'] ?? 'text', ['text', 'textarea', 'number', 'date', 'select'], true)
                        ? (string) $extra['type']
                        : 'text';
                    $options = $type === 'select'
                        ? array_values(array_filter(array_map('trim', explode(',', (string) ($extra['options'] ?? ''))), fn ($o) => $o !== ''))
                        : [];
                    if ($type === 'select' && $options === []) {
                        $type = 'text';
                    }
                    $newPos = count($newQuestions);
                    $newQuestions[] = $label;
                    $newFields[] = [
                        'key' => 'field_'.($newPos + 1),
                        'label' => $label,
                        'type' => $type,
                        'required' => false,
                        'options' => $options,
                    ];
                    $newAnswers[$newPos] = trim((string) ($extra['answer'] ?? ''));
                }

                if ($newQuestions === []) {
                    throw ValidationException::withMessages(['answers' => 'Keep at least one question, or delete the questionnaire.']);
                }

                $entries[$index]['questions'] = $newQuestions;
                $entries[$index]['fields'] = $newFields;
                $entries[$index]['answers'] = $newAnswers;
                $entries[$index]['remark'] = trim((string) ($data['remark'] ?? ($entries[$index]['remark'] ?? '')));
                $entries[$index]['revision']++;
                $entries[$index]['updated_at'] = $timestamp;
                $entries[$index]['updated_by'] = $actor->name;
                $id = $entries[$index]['id'];
            } else {
                $key = hash('sha256', strtolower($data['request_key']));
                if ($operation === 'template') {
                    $template = app(LeadForms::class)->owned()->where('form.public_id', $data['template'])->where('form.kind', 'questionnaire')
                        ->where('form.questionnaire_for_site_visits', true)->firstOrFail();
                    $fields = json_decode($template->fields, true, flags: JSON_THROW_ON_ERROR);
                    $fields = array_map(fn ($field) => array_replace($field, ['required' => false]), $fields);
                    $payload = ['title' => $template->title, 'questions' => array_column($fields, 'label'), 'fields' => $fields,
                        'template_id' => $template->public_id, 'template_revision' => (int) $template->revision];
                } else {
                    $payload = $operation === 'remark' ? ['body' => trim($data['body'])]
                        : ['title' => trim($data['title'] ?? '') ?: 'Site visit questionnaire', 'questions' => $data['questions'],
                            'fields' => $data['fields'] ?? array_map(fn ($question) => ['label' => $question, 'type' => 'textarea', 'required' => false, 'options' => []], $data['questions']),
                            'save_as_template' => (bool) ($data['save_as_template'] ?? false)];
                }
                $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
                foreach ($entries as $entry) {
                    if (($entry['request_key'] ?? null) === $key) {
                        abort_unless($entry['fingerprint'] === $fingerprint, 409, 'This request was already used for different content.');

                        return $entry['id'];
                    }
                }
                $limit = $operation === 'remark' ? 100 : 10;
                if (count($entries) >= $limit) {
                    throw ValidationException::withMessages([$operation => 'This visit has reached its '.($operation === 'remark' ? 'remark' : 'questionnaire').' limit.']);
                }
                if ($operation === 'questionnaire' && $payload['save_as_template']) {
                    $fields = [];
                    foreach ($payload['fields'] as $questionIndex => $field) {
                        $fields[] = array_replace($field, ['key' => 'field_'.($questionIndex + 1)]);
                    }
                    $template = app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => mb_substr($payload['title'], 0, 100), 'fields' => $fields,
                        'questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => true]);
                    $payload['fields'] = $fields;
                    $payload += ['template_id' => $template->public_id, 'template_revision' => (int) $template->revision];
                }
                $id = (string) Str::ulid();
                $entries[] = $payload + ['id' => $id, 'author_id' => $actor->id, 'author_name' => $actor->name,
                    'created_at' => $timestamp, 'updated_at' => $timestamp, 'request_key' => $key, 'fingerprint' => $fingerprint,
                    'answers' => [], 'revision' => 1];
            }
            $report[$collectionKey] = $entries;
            DB::table('lead_tasks')->where('tenant_id', $tenant)->where('id', $task->id)->update(['visit_report' => json_encode($report, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $activityKind = match ($operation) {
                'remark-delete' => 'visit.remark_deleted',
                'questionnaire-delete' => 'visit.note_deleted',
                default => 'visit.note_saved',
            };
            $this->leads->activity($lead, $actor->id, $activityKind, details: ['task' => $task->public_id, 'operation' => $operation, 'entry' => $id]);

            return $id;
        }, 3);
    }
}
