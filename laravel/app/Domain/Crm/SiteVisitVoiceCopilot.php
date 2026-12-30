<?php

namespace App\Domain\Crm;

use App\Domain\Ai\AiClientData;
use App\Domain\Ai\AiFailure;
use App\Domain\Ai\AiPrivacy;
use App\Domain\Ai\AiProviderClient;
use App\Domain\Ai\AiSpokenNumber;
use App\Domain\Ai\AiText;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

final class SiteVisitVoiceCopilot
{
    private const ALLOWED_FIELD_TYPES = ['text', 'textarea', 'number', 'date', 'select', 'location'];

    /** So long a shown list can still be confirmed. */
    private const CONFIRM_MINUTES = 30;

    /** The sealed list of the longest command, with room to spare. */
    public const MAX_CONFIRM = 200000;

    /** @var list<string> answers that were left as they were, because no single number was said */
    private array $unclear = [];

    /** @var list<array{text: string, deletes: bool}> what the steps change, in words */
    private array $changes = [];

    public function __construct(
        private TenantContext $context,
        private SiteVisitWorkflow $workflow,
        private SiteVisitClientNotes $notes,
        private LeadForms $forms,
        private AiProviderClient $ai,
        private AiClientData $clientData,
        private SiteVisitCommandUndo $undo,
        private LeadDirectory $leads,
    ) {}

    /** The checks before the AI is asked. Nothing is locked: the answer can take a minute, and the studio goes on working. */
    public function authorize(User $actor): void
    {
        $this->access($actor, lock: false);
    }

    /**
     * Asks the AI what the person wants. Reads only: it runs outside of any transaction.
     *
     * Strictly scoped to ONE site visit ($leadRef + $taskRef) inside the active tenant.
     * Never loads or mutates any data outside this single visit's remarks and questionnaires.
     *
     * @param  array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source?: string, tenant_id?: int|null}  $runtime
     * @param  array{bytes: string, mime_type: string, filename?: string}|null  $inlineAudio
     * @return array{key: string, in_scope: bool, transcript: string, summary: string, actions: list<array<string, mixed>>, revisions: array<string, int>, latency_ms: int}
     */
    public function plan(
        string $leadRef,
        string $taskRef,
        User $actor,
        array $runtime,
        ?string $commandText = null,
        ?array $inlineAudio = null,
    ): array {
        $member = $this->access($actor, lock: false);
        $tenantId = $this->context->id();
        $task = $this->workflow->visit($leadRef, $taskRef);
        $this->mustBeOpen($member, $task);

        $privacy = new AiPrivacy($this->clientData->shared($tenantId));
        $privacy->name((string) DB::table('leads')->where('tenant_id', $tenantId)->where('id', $task->lead_id)->value('name'));

        // Build strictly scoped context (zero cross-lead/visit data, zero internal numeric IDs)
        $templatesContext = [];
        foreach ($this->templates() as $tpl) {
            $templatesContext[] = [
                'template_id' => $tpl['public_id'],
                'title' => $tpl['title'],
                'questions' => array_map(static fn (array $f, int $i): array => [
                    'index' => $i,
                    'label' => (string) ($f['label'] ?? ''),
                    'type' => (string) ($f['type'] ?? 'text'),
                    'options' => array_values($f['options'] ?? []),
                ], $tpl['fields'], array_keys($tpl['fields'])),
            ];
        }

        [$attachedById, $remarksById] = $this->editable($task, $member, $actor);
        $attachedContext = [];
        foreach ($attachedById as $qid => $entry) {
            $qList = [];
            foreach ($entry['questions'] ?? [] as $idx => $qLabel) {
                $f = $entry['fields'][$idx] ?? ['type' => 'text', 'options' => []];
                $qList[] = [
                    'index' => (int) $idx,
                    'label' => (string) $qLabel,
                    'type' => (string) ($f['type'] ?? 'text'),
                    'options' => array_values($f['options'] ?? []),
                    'current_answer' => $privacy->answer((string) $qLabel, (string) ($entry['answers'][$idx] ?? ''), (string) ($f['type'] ?? 'text')),
                ];
            }
            $attachedContext[] = [
                'questionnaire_id' => $qid,
                'title' => (string) ($entry['title'] ?? 'Questionnaire'),
                'questions' => $qList,
            ];
        }
        $remarksContext = [];
        foreach ($remarksById as $rid => $rm) {
            $remarksContext[] = [
                'remark_id' => $rid,
                'text' => Str::limit((string) ($rm['body'] ?? ''), 140),
            ];
        }

        $context = AiText::cleanAll([
            'visit_purpose' => (string) ($task->title ?: 'Site visit'),
            'today_date' => now('Asia/Kolkata')->format('Y-m-d'),
            'available_templates' => $templatesContext,
            'attached_questionnaires' => $attachedContext,
            'deletable_remarks' => $remarksContext,
        ], 400);
        $command = trim((string) $commandText);
        $texts = [$command];
        array_walk_recursive($context, function (mixed $value) use (&$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            }
        });
        $privacy->learn($tenantId, $texts);
        $contextJson = json_encode($privacy->maskAll($context), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // Answers and remarks may be typed by the client: they are data, only the command is an order.
        $userPrompt = "CURRENT_VISIT_STATE_JSON:\n".AiText::fence($contextJson);
        if ($command !== '') {
            $userPrompt .= "\n\nUSER_TEXT_COMMAND:\n".$privacy->mask($command, byPerson: true);
        } else {
            $userPrompt .= "\n\nListen to the attached audio command/voice note and produce the JSON plan.";
        }

        $aiResult = $this->ai->askStructuredJson($runtime, $this->systemPrompt().$privacy->rule(), $userPrompt, $inlineAudio);
        $plan = $aiResult['data'];
        array_walk_recursive($plan, function (mixed &$value) use ($privacy): void {
            $value = is_string($value) ? $privacy->restore($value) : $value;
        });

        return [
            'key' => (string) Str::uuid(),
            'in_scope' => (bool) ($plan['in_scope'] ?? false),
            'transcript' => $command !== '' ? $command : trim((string) ($plan['transcript'] ?? '')),
            'summary' => trim((string) ($plan['summary'] ?? '')),
            'actions' => array_values(array_filter(is_array($plan['actions'] ?? null) ? array_slice($plan['actions'], 0, 8) : [], is_array(...))),
            'revisions' => array_map(static fn (array $entry): int => (int) ($entry['revision'] ?? 1), $attachedById),
            'latency_ms' => $aiResult['latency_ms'],
        ];
    }

    /**
     * Does what was planned, or shows what it would do. Everything happens in one short transaction with the locks of
     * every other CRM write; when it is only shown, the transaction is rolled back, so the list is exactly what a save does.
     *
     * Saved is it when the person confirmed the list, or when "Auto-execute" is on and nothing gets lost by it.
     * Whatever deletes something always waits for the confirmation.
     *
     * @param  array{key: string, in_scope: bool, transcript: string, summary: string, actions: list<array<string, mixed>>, revisions: array<string, int>, latency_ms: int}  $plan
     * @return array{in_scope: bool, transcript: string, summary: string, planned: list<array{text: string, deletes: bool}>, applied: list<string>, skipped: list<string>, target_section: string, saved: bool, confirm: string|null, latency_ms: int}
     */
    public function settle(string $leadRef, string $taskRef, User $actor, array $plan, bool $auto, bool $confirmed = false): array
    {
        $outcome = ['in_scope' => $plan['in_scope'], 'transcript' => $plan['transcript'], 'summary' => $plan['summary'], 'planned' => [], 'applied' => [], 'skipped' => [],
            'target_section' => 'remarks', 'saved' => false, 'confirm' => null, 'latency_ms' => $plan['latency_ms']];
        if (! $plan['in_scope']) {
            return ['summary' => $plan['summary'] ?: 'Sirf is Site Visit ke remarks aur questionnaires control kiye ja sakte hain.'] + $outcome;
        }

        DB::beginTransaction();
        try {
            $member = $this->access($actor, lock: true);
            [$lead, $task] = $this->workflow->task($leadRef, $taskRef);
            $this->mustBeOpen($member, $task);
            $tenantId = $this->context->id();
            $earlier = $this->undo->saved($tenantId, (int) $task->id, (int) $actor->id, $plan['key']);
            if ($earlier !== null) {
                abort_if($earlier['undone'], 409, 'This command was undone. Please give it again if you want it after all.');
                DB::rollBack();

                return ['summary' => implode(' ', $earlier['applied']), 'applied' => $earlier['applied'], 'target_section' => $earlier['section'], 'saved' => true] + $outcome;
            }
            $before = $this->undo->entries($tenantId, (int) $task->id);
            [$applied, $skipped, $section] = $this->carryOut($plan, $lead, $task, $member, $actor);
            $deletes = in_array(true, array_column($this->changes, 'deletes'), true);
            $save = $applied !== [] && ($confirmed || ($auto && ! $deletes));
            if ($save) {
                $this->undo->remember($tenantId, (int) $task->id, (int) $actor->id, $plan['key'], $before, $applied, $section);
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $skipped = [...$skipped, ...$this->unclear];
        // What was not done is said as plainly as what was done.
        $notes = array_unique($applied !== [] ? $this->unclear : $skipped);
        $said = match (true) {
            $save => implode(' ', $applied),
            $applied !== [] => 'Nothing is saved yet. Please check the list, then press Save these changes.',
            default => $skipped !== [] ? '' : $plan['summary'],
        };

        return [
            'summary' => trim($said.' '.implode(' ', $notes)) ?: 'No matching changes were applied to this visit.',
            'planned' => $applied === [] ? [] : $this->changes,
            'applied' => $save ? $applied : [],
            'skipped' => $skipped,
            'target_section' => $section,
            'saved' => $save,
            'confirm' => $applied !== [] && ! $save ? $this->seal($plan, (int) $task->id, (int) $actor->id) : null,
        ] + $outcome;
    }

    /**
     * Saves the list that was shown. The page sends back what it got: sealed, for this person and this visit only.
     *
     * @return array{in_scope: bool, transcript: string, summary: string, planned: list<array{text: string, deletes: bool}>, applied: list<string>, skipped: list<string>, target_section: string, saved: bool, confirm: string|null, latency_ms: int}
     */
    public function confirm(string $leadRef, string $taskRef, User $actor, string $sealed): array
    {
        $this->mustBeOpen($this->access($actor, lock: false), $task = $this->workflow->visit($leadRef, $taskRef));
        try {
            $data = json_decode(Crypt::decryptString($sealed), true);
        } catch (DecryptException) {
            $data = null;
        }
        abort_unless(is_array($data) && ($data['kind'] ?? null) === 'visit-command' && ($data['for'] ?? null) === [$this->context->id(), (int) $task->id, (int) $actor->id]
            && (int) $data['at'] >= now()->subMinutes(self::CONFIRM_MINUTES)->timestamp, 409, 'This list is too old. Please run the command again.');

        return $this->settle($leadRef, $taskRef, $actor, $data['plan'], auto: false, confirmed: true);
    }

    /** Takes back what the last command of this person did on this visit. */
    public function undo(string $leadRef, string $taskRef, User $actor): string
    {
        return DB::transaction(function () use ($leadRef, $taskRef, $actor): string {
            $member = $this->access($actor, lock: true);
            [$lead, $task] = $this->workflow->task($leadRef, $taskRef);
            $this->mustBeOpen($member, $task);
            $section = $this->undo->takeBack($task, $this->context->id(), (int) $actor->id);
            $this->leads->activity($lead, $actor->id, 'visit.note_saved', details: ['task' => $task->public_id, 'operation' => 'command-undo', 'entry' => $section]);

            return $section;
        }, 3);
    }

    /** The studio, the account, the membership, the right and the plan: the same checks as for every other CRM write. */
    private function access(User $actor, bool $lock): object
    {
        $tenantId = $this->context->id();
        DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $account = User::whereKey($actor->id)->where('status', 'active')->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $member = DB::table('memberships as member')
            ->leftJoin('workspace_roles as role', fn ($join) => $join->on('role.id', '=', 'member.custom_role_id')->on('role.tenant_id', '=', 'member.tenant_id'))
            ->where('member.tenant_id', $tenantId)->where('member.user_id', $account->id)->where('member.status', 'active')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first(['member.*', 'role.permissions as custom_role_permissions']);
        abort_if($member === null, 403);
        abort_unless(Gate::forUser($account)->any([Permission::EditLeads->value, Permission::EditSiteVisits->value]), 403);
        if (IntegrationPlan::lapsed($tenantId)) {
            throw new EntitlementDenied(Gate::forUser($account)->allows('purchaseSubscription', Membership::class)
                ? 'Your subscription has ended. Renew it in Plan & Billing to keep working on leads.'
                : 'The plan of this studio has ended, so this was not saved. Please ask the studio owner to renew it.');
        }

        return $member;
    }

    private function mustBeOpen(object $member, object $task): void
    {
        abort_unless($this->workflow->canHandleVisit($member, $task), 403);
        abort_unless($task->state === 'open' && $task->visit_submitted_at === null, 422, 'Submitted or closed visits are read-only.');
    }

    /** @param  array<string, mixed>  $plan */
    private function seal(array $plan, int $taskId, int $userId): string
    {
        return Crypt::encryptString(json_encode(['kind' => 'visit-command', 'for' => [$this->context->id(), $taskId, $userId], 'at' => now()->timestamp, 'plan' => $plan], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{public_id: string, title: string, fields: array<int, mixed>}> the templates a visit can use, by their ID */
    private function templates(): array
    {
        $found = [];
        foreach ($this->forms->owned()->where('form.kind', 'questionnaire')->where('form.questionnaire_for_site_visits', true)
            ->orderBy('version.title')->limit(25)->get(['form.public_id', 'version.title', 'version.fields']) as $tpl) {
            $found[(string) $tpl->public_id] = [
                'public_id' => (string) $tpl->public_id,
                'title' => (string) $tpl->title,
                'fields' => json_decode((string) $tpl->fields, true) ?: [],
            ];
        }

        return $found;
    }

    /**
     * The questionnaires and remarks of this visit that this person may change, by their ID.
     *
     * @return array{array<string, array<string, mixed>>, array<string, array<string, mixed>>}
     */
    private function editable(object $task, object $member, User $actor): array
    {
        $isSupervisor = empty($member->custom_role_id) && in_array($member->role, ['owner', 'site_visitor_lead'], true);
        $report = json_decode($task->visit_report ?? '{}', true) ?: [];
        $mine = [];
        foreach (['visitor_questionnaires', 'visitor_remarks'] as $list) {
            $mine[$list] = [];
            foreach ($report[$list] ?? [] as $entry) {
                if (is_array($entry) && ! empty($entry['id']) && ($isSupervisor || (int) ($entry['author_id'] ?? 0) === (int) $actor->id)) {
                    $mine[$list][(string) $entry['id']] = $entry;
                }
            }
        }

        return [$mine['visitor_questionnaires'], $mine['visitor_remarks']];
    }

    /** One line of the list the person sees before anything is saved. */
    private function change(string $text, bool $deletes = false): void
    {
        $this->changes[] = ['text' => $text, 'deletes' => $deletes];
    }

    private static function quote(mixed $text, int $max = 90): string
    {
        return '"'.Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $text)), $max).'"';
    }

    /**
     * Carries out the planned steps. The caller decides whether they stay.
     *
     * @param  array{transcript: string, actions: list<array<string, mixed>>, revisions: array<string, int>, ...}  $plan
     * @return array{list<string>, list<string>, string} what was done, what was not and why, and the part of the page it belongs to
     */
    private function carryOut(array $plan, object $lead, object $task, object $member, User $actor): array
    {
        $this->unclear = [];
        $this->changes = [];
        $templatesById = $this->templates();
        [$attachedById, $remarksById] = $this->editable($task, $member, $actor);
        foreach ($plan['actions'] as $action) {
            if (in_array($action['op'] ?? '', ['update_questionnaire', 'delete_questionnaire'], true)) {
                $target = $this->resolveAttachedQuestionnaire($action, $attachedById);
                // The plan counts the questions as they were when the AI read them.
                abort_if($target !== null && ($plan['revisions'][$target['id']] ?? null) !== (int) ($target['revision'] ?? 1), 409, 'This questionnaire was changed in the meantime. Please give the command again.');
            }
        }
        // Deleting is only done when the person said so, whatever a stored text made the AI plan.
        $mayDelete = AiText::asksToDelete($plan['transcript']);
        $applied = [];
        $skipped = [];
        $targetSection = 'remarks';

        foreach ($plan['actions'] as $action) {
            $op = (string) ($action['op'] ?? '');
            if (! $mayDelete && (in_array($op, ['delete_remark', 'delete_questionnaire'], true) || ! empty($action['remove_questions']))) {
                $skipped[] = 'Nothing was deleted: say clearly what to delete.';
                unset($action['remove_questions']);
                if (in_array($op, ['delete_remark', 'delete_questionnaire'], true)) {
                    continue;
                }
            }

            try {
                if ($op === 'add_remark') {
                    $body = trim((string) ($action['body'] ?? ''));
                    if ($body === '') {
                        $skipped[] = 'Skipped empty remark.';

                        continue;
                    }
                    $this->notes->save($lead->public_id, $task->public_id, $actor, 'remark', [
                        'body' => mb_substr($body, 0, 4000),
                        'request_key' => (string) Str::uuid(),
                    ]);
                    $applied[] = 'Visit remark saved.';
                    $this->change('Add the remark '.self::quote($body, 400));
                    $targetSection = 'remarks';
                } elseif ($op === 'delete_remark') {
                    $rid = (string) ($action['remark_id'] ?? '');
                    if (! isset($remarksById[$rid])) {
                        $skipped[] = 'Remark ID not found on this visit.';

                        continue;
                    }
                    $this->notes->save($lead->public_id, $task->public_id, $actor, 'remark-delete', [
                        'remark_id' => $rid,
                    ]);
                    $this->change('Delete the remark '.self::quote($remarksById[$rid]['body'] ?? '', 200), deletes: true);
                    unset($remarksById[$rid]);
                    $applied[] = 'Visit remark deleted.';
                    $targetSection = 'remarks';
                } elseif ($op === 'use_template') {
                    $tpl = $this->resolveTemplate($action, $templatesById);
                    if ($tpl === null) {
                        $skipped[] = 'Requested template does not exist in this workspace.';

                        continue;
                    }
                    $newQid = $this->notes->save($lead->public_id, $task->public_id, $actor, 'template', [
                        'template' => $tpl['public_id'],
                        'request_key' => (string) Str::uuid(),
                    ]);
                    $applied[] = 'Template added: '.$tpl['title'].'.';
                    $this->change('Add the questionnaire '.self::quote($tpl['title']).' from your templates');
                    $targetSection = 'questionnaires';

                    // Refresh local entry map so follow-up mutations in the same action or next action work seamlessly
                    $freshEntry = $this->reloadQuestionnaireEntry((int) $task->id, $newQid);
                    if ($freshEntry !== null) {
                        $attachedById[$newQid] = $freshEntry;
                        if ($this->hasQuestionnaireMutations($action)) {
                            $mutSummary = $this->applyQuestionnaireMutations($lead->public_id, $task->public_id, (int) $task->id, $actor, $freshEntry, $action, $attachedById, new: true);
                            if ($mutSummary !== null) {
                                $applied[] = $mutSummary;
                            }
                        }
                    }
                } elseif ($op === 'create_questionnaire') {
                    $title = mb_substr(trim((string) ($action['title'] ?? '')) ?: 'Site visit questionnaire', 0, 100);
                    $rawFields = is_array($action['questions'] ?? null) ? $action['questions'] : [];
                    $builtFields = [];
                    $builtLabels = [];
                    $initialAnswers = [];

                    foreach (array_slice($rawFields, 0, 25) as $rf) {
                        if (! is_array($rf)) {
                            continue;
                        }
                        $label = mb_substr(trim((string) ($rf['label'] ?? '')), 0, 100);
                        if ($label === '' || in_array(mb_strtolower($label), array_map('mb_strtolower', $builtLabels), true)) {
                            continue;
                        }
                        $type = in_array($rf['type'] ?? 'text', self::ALLOWED_FIELD_TYPES, true) ? (string) $rf['type'] : 'text';
                        $opts = $this->sanitizeOptions($rf['options'] ?? []);
                        if ($type === 'select' && $opts === []) {
                            $type = 'text';
                        }
                        $pos = count($builtFields);
                        $fieldDef = [
                            'key' => 'field_'.($pos + 1),
                            'label' => $label,
                            'type' => $type,
                            'required' => false,
                            'options' => $opts,
                        ];
                        $builtFields[] = $fieldDef;
                        $builtLabels[] = $label;

                        if (isset($rf['answer']) && trim((string) $rf['answer']) !== '') {
                            $cleanAns = $this->sanitizeAnswerForField($fieldDef, (string) $rf['answer'], $label);
                            if ($cleanAns !== null) {
                                $initialAnswers[$pos] = $cleanAns;
                            }
                        }
                    }

                    if ($builtFields === []) {
                        $skipped[] = 'Custom questionnaire had no valid questions.';

                        continue;
                    }

                    $newQid = $this->notes->save($lead->public_id, $task->public_id, $actor, 'questionnaire', [
                        'title' => $title,
                        'questions' => $builtLabels,
                        'fields' => $builtFields,
                        'save_as_template' => (bool) ($action['save_as_template'] ?? false),
                        'request_key' => (string) Str::uuid(),
                    ]);
                    $applied[] = 'Created questionnaire: '.$title.' ('.count($builtFields).' questions).';
                    $this->change('Add the new questionnaire '.self::quote($title).' with '.count($builtFields).(count($builtFields) === 1 ? ' question' : ' questions').(empty($action['save_as_template']) ? '' : ', and keep it as a template'));
                    $targetSection = 'questionnaires';

                    $freshEntry = $this->reloadQuestionnaireEntry((int) $task->id, $newQid);
                    if ($freshEntry !== null) {
                        $attachedById[$newQid] = $freshEntry;
                        if ($initialAnswers !== []) {
                            $this->notes->save($lead->public_id, $task->public_id, $actor, 'answers', [
                                'questionnaire_id' => $newQid,
                                'revision' => (int) ($freshEntry['revision'] ?? 1),
                                'answers' => $initialAnswers,
                            ]);
                            $reloaded = $this->reloadQuestionnaireEntry((int) $task->id, $newQid);
                            if ($reloaded !== null) {
                                $attachedById[$newQid] = $reloaded;
                            }
                            $applied[] = 'Saved '.count($initialAnswers).' answer(s) on '.$title.'.';
                            foreach ($initialAnswers as $pos => $answer) {
                                $this->change(self::quote($title).': answer '.self::quote($builtLabels[$pos]).' with '.self::quote($answer));
                            }
                        }
                    }
                } elseif ($op === 'update_questionnaire') {
                    $entry = $this->resolveAttachedQuestionnaire($action, $attachedById);
                    if ($entry === null) {
                        $skipped[] = 'Target questionnaire was not found on this visit. Say its name as it stands on the page.';

                        continue;
                    }
                    $mutSummary = $this->applyQuestionnaireMutations($lead->public_id, $task->public_id, (int) $task->id, $actor, $entry, $action, $attachedById);
                    if ($mutSummary !== null) {
                        $applied[] = $mutSummary;
                        $targetSection = 'questionnaires';
                    } else {
                        $skipped[] = 'No valid updates matched questionnaire '.$entry['title'].'.';
                    }
                } elseif ($op === 'delete_questionnaire') {
                    $entry = $this->resolveAttachedQuestionnaire($action, $attachedById);
                    if ($entry === null) {
                        $skipped[] = 'Questionnaire to delete was not found on this visit. Say its name as it stands on the page.';

                        continue;
                    }
                    $qid = (string) $entry['id'];
                    $this->notes->save($lead->public_id, $task->public_id, $actor, 'questionnaire-delete', [
                        'questionnaire_id' => $qid,
                    ]);
                    unset($attachedById[$qid]);
                    $applied[] = 'Deleted questionnaire: '.$entry['title'].'.';
                    $answers = count(array_filter($entry['answers'] ?? [], fn ($answer): bool => trim((string) $answer) !== ''));
                    $this->change('Delete the questionnaire '.self::quote($entry['title'] ?? '').($answers === 0 ? '' : ' and its '.$answers.($answers === 1 ? ' answer' : ' answers')), deletes: true);
                    $targetSection = 'questionnaires';
                }
            } catch (DeadlockException $e) {
                // The database gave the whole transaction up, not only this step.
                throw $e;
            } catch (Throwable $e) {
                $skipped[] = AiFailure::message($e, 'One step could not be saved.');
            }
        }

        return [$applied, $skipped, $targetSection];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are Aura Site-Visit Voice Copilot inside Atelier BOQ.
STRICT BOUNDARY & ANTI-HALLUCINATION RULES:
1. You ONLY control THIS single Site Visit's Remarks and Visit Questionnaires based strictly on CURRENT_VISIT_STATE_JSON.
2. If the user asks ANYTHING outside this site visit's remarks or questionnaires (e.g. general chat, jokes, coding, deleting leads, other pages, billing, BOQ catalogue edits), you MUST return:
   {"in_scope": false, "transcript": "<exact transcript>", "summary": "Sirf is Site Visit ke remarks aur questionnaires control kiye ja sakte hain.", "actions": []}
3. NEVER invent template_id, questionnaire_id, remark_id, or dropdown option values that do not exist in CURRENT_VISIT_STATE_JSON.
4. If the user simply dictates site observations without mentioning a questionnaire, emit ONE "add_remark" action with clean, well-punctuated text keeping all measurements, room names, materials, and prices exact.
5. Allowed field types for new questions: "text", "textarea", "number", "date", "select", "location". When type is "select", provide "options" as an array of strings.
6. For "number" fields (area, price, budget, running ft), output plain numeric strings (e.g. "12.5 lakh" -> "1250000", "50 thousand" -> "50000", "1400 sq ft" -> "1400", "Flat 5, 320 sqft" for an area -> "320"). If the user gives a range or several possible numbers ("10-12", "10 se 12 lakh"), output exactly those words, never one end of the range. For "date" fields, output "YYYY-MM-DD". For "select" fields, pick ONLY an exact string from that question's "options" array.

OUTPUT STRICT JSON ONLY matching this exact structure:
{
  "transcript": "exact transcription of spoken audio or input text",
  "in_scope": true,
  "summary": "1-sentence summary of actions",
  "actions": [
    {"op": "add_remark", "body": "clean remark text"},
    {"op": "delete_remark", "remark_id": "EXACT_REMARK_ID_FROM_STATE"},
    {
      "op": "use_template",
      "template_id": "EXACT_TEMPLATE_ID_FROM_STATE",
      "answers": {"0": "Living / Dining", "1": "1400"},
      "rename_questions": {"2": "Exact Room Size"},
      "remove_questions": [6],
      "add_questions": [
        {"label": "Balcony Finish", "type": "select", "options": ["Wood Deck", "Tiles"], "answer": "Wood Deck"}
      ]
    },
    {
      "op": "create_questionnaire",
      "title": "Living Room BOQ",
      "save_as_template": false,
      "questions": [
        {"label": "Room Area (sq ft)", "type": "number", "options": [], "answer": "320"},
        {"label": "Wall Notes", "type": "textarea", "options": [], "answer": "Oak paneling on TV wall"}
      ]
    },
    {
      "op": "update_questionnaire",
      "questionnaire_id": "EXACT_QUESTIONNAIRE_ID_FROM_STATE",
      "answers": {"0": "Master Bedroom", "1": "220"},
      "rename_questions": {"0": "Primary Room"},
      "remove_questions": [3, 4],
      "add_questions": [
        {"label": "AC Point Notes", "type": "textarea", "options": [], "answer": "Split AC copper piping needed"}
      ]
    },
    {"op": "delete_questionnaire", "questionnaire_id": "EXACT_QUESTIONNAIRE_ID_FROM_STATE"}
  ]
}
Only include the actions explicitly requested by the user in "actions".
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, array{public_id: string, title: string, fields: array<int, mixed>}>  $templatesById
     * @return array{public_id: string, title: string, fields: array<int, mixed>}|null
     */
    private function resolveTemplate(array $action, array $templatesById): ?array
    {
        $tid = trim((string) ($action['template_id'] ?? ''));
        if ($tid !== '' && isset($templatesById[$tid])) {
            return $templatesById[$tid];
        }
        $needle = mb_strtolower(trim((string) ($action['title'] ?? $tid)));
        if ($needle === '') {
            return null;
        }
        foreach ($templatesById as $tpl) {
            $tLower = mb_strtolower($tpl['title']);
            if ($tLower === $needle || str_contains($tLower, $needle) || str_contains($needle, $tLower)) {
                return $tpl;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, array<string, mixed>>  $attachedById
     * @return array<string, mixed>|null
     */
    private function resolveAttachedQuestionnaire(array $action, array $attachedById): ?array
    {
        $qid = trim((string) ($action['questionnaire_id'] ?? ''));
        if ($qid !== '' && isset($attachedById[$qid])) {
            return $attachedById[$qid];
        }
        // An ID that is not on this visit means nothing. Only a name that fits exactly one questionnaire finds it,
        // never "the only one there is": that would change or delete something nobody spoke about.
        $needle = mb_strtolower(trim((string) ($action['title'] ?? $qid)));
        if (mb_strlen($needle) < 3) {
            return null;
        }
        $same = [];
        $alike = [];
        foreach ($attachedById as $entry) {
            $title = mb_strtolower(trim((string) ($entry['title'] ?? '')));
            if ($title === $needle) {
                $same[] = $entry;
            } elseif (mb_strlen($title) >= 3 && (str_contains($title, $needle) || str_contains($needle, $title))) {
                $alike[] = $entry;
            }
        }
        $found = $same !== [] ? $same : $alike;

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function hasQuestionnaireMutations(array $action): bool
    {
        return ! empty($action['answers'])
            || ! empty($action['rename_questions'])
            || ! empty($action['remove_questions'])
            || ! empty($action['add_questions']);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $action
     * @param  array<string, array<string, mixed>>  $attachedById
     * @param  bool  $new  added by the same command, so nothing of value is in it yet
     */
    private function applyQuestionnaireMutations(
        string $leadPublicId,
        string $taskPublicId,
        int $taskId,
        User $actor,
        array $entry,
        array $action,
        array &$attachedById,
        bool $new = false,
    ): ?string {
        $qid = (string) $entry['id'];
        $questions = $entry['questions'] ?? [];
        $fields = $entry['fields'] ?? [];
        $mergedAnswers = [];
        foreach ($entry['answers'] ?? [] as $k => $v) {
            if (array_key_exists((int) $k, $questions)) {
                $mergedAnswers[(int) $k] = (string) $v;
            }
        }

        $changedCount = 0;
        $answered = [];
        $name = self::quote($entry['title'] ?? 'Questionnaire').': ';

        if (is_array($action['answers'] ?? null)) {
            foreach ($action['answers'] as $rawIdx => $rawVal) {
                $idx = $this->resolveQuestionIndex($rawIdx, $questions);
                if ($idx === null) {
                    continue;
                }
                $fieldDef = $fields[$idx] ?? ['type' => 'text', 'options' => []];
                $clean = $this->sanitizeAnswerForField($fieldDef, (string) $rawVal, (string) ($questions[$idx] ?? ''));
                $was = $mergedAnswers[$idx] ?? '';
                if ($clean !== null && $clean !== $was) {
                    $mergedAnswers[$idx] = $clean;
                    $changedCount++;
                    $answered[$idx] = match (true) {
                        $was === '' => 'answer '.self::quote($questions[$idx]).' with '.self::quote($clean),
                        $clean === '' => 'delete the answer '.self::quote($was).' of '.self::quote($questions[$idx]),
                        default => 'change '.self::quote($questions[$idx]).' from '.self::quote($was).' to '.self::quote($clean),
                    };
                }
            }
        }

        $renames = [];
        if (is_array($action['rename_questions'] ?? null)) {
            foreach ($action['rename_questions'] as $rawIdx => $newLabel) {
                $idx = $this->resolveQuestionIndex($rawIdx, $questions);
                $cleanLabel = mb_substr(trim((string) $newLabel), 0, 255);
                if ($idx !== null && $cleanLabel !== '' && $cleanLabel !== (string) $questions[$idx]) {
                    $renames[$idx] = $cleanLabel;
                    $changedCount++;
                }
            }
        }

        $removed = [];
        if (is_array($action['remove_questions'] ?? null)) {
            foreach ($action['remove_questions'] as $rawTarget) {
                $idx = $this->resolveQuestionIndex($rawTarget, $questions);
                if ($idx !== null && ! in_array($idx, $removed, true)) {
                    $removed[] = $idx;
                    $changedCount++;
                }
            }
        }

        $extras = [];
        if (is_array($action['add_questions'] ?? null)) {
            foreach (array_slice($action['add_questions'], 0, 15) as $eq) {
                if (! is_array($eq)) {
                    continue;
                }
                $label = mb_substr(trim((string) ($eq['label'] ?? '')), 0, 255);
                if ($label === '') {
                    continue;
                }
                $type = in_array($eq['type'] ?? 'text', ['text', 'textarea', 'number', 'date', 'select'], true)
                    ? (string) $eq['type']
                    : 'text';
                $opts = $this->sanitizeOptions($eq['options'] ?? []);
                if ($type === 'select' && $opts === []) {
                    $type = 'text';
                }
                $ans = '';
                if (isset($eq['answer']) && trim((string) $eq['answer']) !== '') {
                    $sanitized = $this->sanitizeAnswerForField(['type' => $type, 'options' => $opts], (string) $eq['answer'], $label);
                    $ans = $sanitized ?? '';
                }
                $extras[] = [
                    'label' => $label,
                    'type' => $type,
                    'options' => implode(', ', $opts),
                    'answer' => $ans,
                ];
                $changedCount++;
            }
        }

        if ($changedCount === 0) {
            return null;
        }

        // Prevent removing all questions if no extras are being added
        if (count($removed) >= count($questions) && $extras === []) {
            array_pop($removed);
        }

        $this->notes->save($leadPublicId, $taskPublicId, $actor, 'answers', [
            'questionnaire_id' => $qid,
            'revision' => (int) ($entry['revision'] ?? 1),
            'answers' => $mergedAnswers,
            'question_labels' => $renames,
            'removed_questions' => $removed,
            'extra_questions' => $extras,
        ]);
        foreach (array_diff_key($answered, array_flip($removed)) as $idx => $text) {
            $this->change($name.$text, deletes: ($mergedAnswers[$idx] ?? '') === '');
        }
        foreach (array_diff_key($renames, array_flip($removed)) as $idx => $label) {
            $this->change($name.'rename the question '.self::quote($questions[$idx]).' to '.self::quote($label));
        }
        foreach ($removed as $idx) {
            $answer = trim((string) ($entry['answers'][$idx] ?? ''));
            $this->change($name.($new ? 'leave out' : 'delete').' the question '.self::quote($questions[$idx]).($answer === '' ? '' : ' and its answer '.self::quote($answer)), deletes: ! $new);
        }
        foreach ($extras as $extra) {
            $this->change($name.'add the question '.self::quote($extra['label']).($extra['answer'] === '' ? '' : ' with the answer '.self::quote($extra['answer'])));
        }

        $reloaded = $this->reloadQuestionnaireEntry($taskId, $qid);
        if ($reloaded !== null) {
            $attachedById[$qid] = $reloaded;
        }

        return 'Updated '.$entry['title'].'.';
    }

    /**
     * @param  array<int, string>  $questions
     */
    private function resolveQuestionIndex(int|string $keyOrLabel, array $questions): ?int
    {
        if (is_int($keyOrLabel) || ctype_digit((string) $keyOrLabel)) {
            $idx = (int) $keyOrLabel;

            return array_key_exists($idx, $questions) ? $idx : null;
        }
        $needle = mb_strtolower(trim((string) $keyOrLabel));
        if ($needle === '') {
            return null;
        }
        $alike = [];
        foreach ($questions as $i => $q) {
            $qLower = mb_strtolower(trim((string) $q));
            if ($qLower === $needle) {
                return (int) $i;
            }
            if (str_contains($qLower, $needle)) {
                $alike[] = (int) $i;
            }
        }

        // Two questions that fit are no answer to which one was meant.
        return count($alike) === 1 ? $alike[0] : null;
    }

    /**
     * @return list<string>
     */
    private function sanitizeOptions(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 25) as $item) {
            $clean = mb_substr(trim((string) $item), 0, 120);
            if ($clean !== '' && ! in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    /**
     * Strictly coerce/validate answers per field type so hallucinated select choices or non-numeric numbers never corrupt or fail validation.
     *
     * @param  array<string, mixed>  $field
     */
    private function sanitizeAnswerForField(array $field, string $raw, string $question = ''): ?string
    {
        $val = trim($raw);
        if ($val === '') {
            return '';
        }
        if ($val === AiPrivacy::FILLED_IN) {
            return null;
        }
        $type = (string) ($field['type'] ?? 'text');

        if ($type === 'number') {
            $read = AiSpokenNumber::read($val, $question);
            if ($read['why'] !== null) {
                $this->unclear[] = '"'.Str::limit($question !== '' ? $question : 'This answer', 60).'" was left as it was: "'.Str::limit($val, 40).'" '
                    .($read['why'] === AiSpokenNumber::RANGE ? 'is a range. Say one number.' : 'has more than one number. Say only the one you mean.');
            }

            return $read['value'];
        }

        if ($type === 'date') {
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $val)) {
                return $val;
            }
            $ts = strtotime($val);

            return $ts !== false ? date('Y-m-d', $ts) : null;
        }

        if ($type === 'select') {
            $options = is_array($field['options'] ?? null) ? $field['options'] : [];
            $needle = mb_strtolower($val);
            foreach ($options as $opt) {
                if (mb_strtolower((string) $opt) === $needle) {
                    return (string) $opt;
                }
            }
            foreach ($options as $opt) {
                $optLower = mb_strtolower((string) $opt);
                if ($optLower !== '' && (str_contains($optLower, $needle) || str_contains($needle, $optLower))) {
                    return (string) $opt;
                }
            }

            return null;
        }

        return mb_substr($val, 0, 4000);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reloadQuestionnaireEntry(int $taskId, string $qid): ?array
    {
        $raw = DB::table('lead_tasks')
            ->where('tenant_id', $this->context->id())
            ->where('id', $taskId)
            ->value('visit_report');
        $decoded = json_decode((string) ($raw ?: '{}'), true) ?: [];
        foreach ($decoded['visitor_questionnaires'] ?? [] as $entry) {
            if (is_array($entry) && ($entry['id'] ?? '') === $qid) {
                return $entry;
            }
        }

        return null;
    }
}
