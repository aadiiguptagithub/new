<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Ai\AiBudget;
use App\Domain\Ai\AiCompanyControl;
use App\Domain\Ai\AiConnectionStore;
use App\Domain\Ai\AiFailure;
use App\Domain\Boq\BoqAccess;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\SiteVisitClientNotes;
use App\Domain\Crm\SiteVisitMeasurements;
use App\Domain\Crm\SiteVisitVoiceCopilot;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Identity\Panel;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class SiteVisitClientNotesController extends Controller
{
    public function destroyRemark(Request $request, string $lead, string $task, string $remark, SiteVisitClientNotes $notes): JsonResponse|RedirectResponse
    {
        $request->validate(['tenant_id' => ['prohibited']]);
        $notes->save($lead, $task, $request->user(), 'remark-delete', ['remark_id' => $remark]);

        return $request->expectsJson() ? response()->json(['deleted' => true])
            : redirect(route('workspace.site-visits.show', $this->visitParams($request, $lead, $task, 'remarks')).'#visit-remarks')->with('status', 'Visit remark deleted.');
    }

    public function destroyQuestionnaire(Request $request, string $lead, string $task, string $questionnaire, SiteVisitClientNotes $notes): JsonResponse|RedirectResponse
    {
        $request->validate(['tenant_id' => ['prohibited']]);
        $notes->save($lead, $task, $request->user(), 'questionnaire-delete', ['questionnaire_id' => $questionnaire]);

        return $request->expectsJson() ? response()->json(['deleted' => true])
            : redirect(route('workspace.site-visits.show', $this->visitParams($request, $lead, $task, 'questionnaires')).'#visit-questionnaires')
                ->with('status', 'Visit questionnaire deleted.');
    }

    public function storeMeasurement(Request $request, string $lead, string $task, SiteVisitMeasurements $measurements): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'room_title' => ['required', 'string', 'max:120'],
            'request_key' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.label' => ['nullable', 'string', 'max:120'],
            'items.*.formula' => ['required', 'string', 'in:'.implode(',', array_keys(SiteVisitMeasurements::FORMULAS))],
            'items.*.unit' => ['required', 'string', 'in:'.implode(',', array_keys(SiteVisitMeasurements::UNITS))],
            'items.*.length' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.width' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.height' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.deduction' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.qty' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'item_photos' => ['nullable', 'array', 'max:30'],
            'item_photos.*' => ['nullable', 'file', 'image', 'max:10240'],
            'tenant_id' => ['prohibited'],
        ]);

        $uploadedPhotos = $request->file('item_photos', []);
        $entry = $measurements->save($lead, $task, $request->user(), $data, is_array($uploadedPhotos) ? $uploadedPhotos : []);

        return $request->expectsJson()
            ? response()->json(['saved' => true, 'measurement' => $entry])
            : redirect()->route('workspace.site-visits.show', $this->visitParams($request, $lead, $task, 'measurements'))
                ->with('status', 'Measurements saved for '.$entry['room_title'].'.');
    }

    public function destroyMeasurement(Request $request, string $lead, string $task, string $measurement, SiteVisitMeasurements $measurements): JsonResponse|RedirectResponse
    {
        $request->validate(['tenant_id' => ['prohibited']]);
        $measurements->destroy($lead, $task, $measurement, $request->user());

        return $request->expectsJson()
            ? response()->json(['deleted' => true])
            : redirect()->route('workspace.site-visits.show', $this->visitParams($request, $lead, $task, 'measurements'))
                ->with('status', 'Measurement entry deleted.');
    }

    public function store(Request $request, string $lead, string $task, string $operation, SiteVisitClientNotes $notes): JsonResponse|RedirectResponse
    {
        $rules = match ($operation) {
            'remark' => ['body' => ['required', 'string', 'max:4000'], 'request_key' => ['required', 'uuid']],
            'questionnaire' => ['title' => ['nullable', 'string', 'max:150'], 'definition' => ['required_without:questions', 'nullable', 'string', 'max:6000'], 'questions' => ['required_without:definition', 'nullable', 'string', 'max:9000'], 'save_as_template' => ['nullable', 'boolean'], 'request_key' => ['required', 'uuid']],
            'template' => ['template' => ['required', 'ulid'], 'request_key' => ['required', 'uuid']],
            default => [
                'questionnaire_id' => ['required', 'ulid'],
                'revision' => ['required', 'integer', 'min:1'],
                'answers' => ['nullable', 'array', 'max:45'],
                'answers.*' => ['nullable', 'string', 'max:4000'],
                'question_labels' => ['nullable', 'array', 'max:45'],
                'question_labels.*' => ['nullable', 'string', 'max:255'],
                'removed_questions' => ['nullable', 'array', 'max:45'],
                'removed_questions.*' => ['integer', 'min:0'],
                'extra_questions' => ['nullable', 'array', 'max:15'],
                'extra_questions.*.label' => ['nullable', 'string', 'max:255'],
                'extra_questions.*.type' => ['nullable', 'in:text,textarea,number,date,select'],
                'extra_questions.*.options' => ['nullable', 'string', 'max:1500'],
                'extra_questions.*.answer' => ['nullable', 'string', 'max:4000'],
                'remark' => ['nullable', 'string', 'max:4000'],
            ],
        };
        $data = $request->validate($rules + ['tenant_id' => ['prohibited']]);
        if ($operation === 'questionnaire') {
            if (! empty($data['definition'])) {
                $data['fields'] = array_map(fn ($field) => array_replace($field, ['required' => false]), app(LeadFormSchema::class)->fields($data['definition']));
            }
            $questions = isset($data['fields']) ? array_column($data['fields'], 'label')
                : array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $data['questions']) ?: []), fn ($question) => $question !== ''));
            $reusable = (bool) ($data['save_as_template'] ?? false);
            $data['questions'] = Validator::make(['questions' => $questions, 'title' => $data['title'] ?? null], [
                'questions' => ['required', 'array', 'min:1', 'max:30'], 'questions.*' => ['required', 'string', 'max:'.($reusable ? 100 : 255), 'distinct:ignore_case'],
                'title' => ['nullable', 'string', 'max:'.($reusable ? 100 : 150)],
            ])->validate()['questions'];
        }
        $id = $notes->save($lead, $task, $request->user(), $operation, $data);

        return $request->expectsJson() ? response()->json(['saved' => true, 'id' => $id])
            : redirect()->route('workspace.site-visits.show', $this->visitParams($request, $lead, $task, $operation === 'remark' ? 'remarks' : 'questionnaires'))
                ->with('status', $operation === 'remark' ? 'Visit remark saved.' : 'Visit questionnaire saved.');
    }

    /** @return array<int|string, mixed> */
    private function visitParams(Request $request, string $lead, string $task, string $section): array
    {
        $params = [$lead, $task, 'section' => $section];
        if ($request->boolean('modal') || $request->header('X-Visit-Modal') === '1') {
            $params['modal'] = 1;
        }

        return $params;
    }

    /**
     * One voice or typed command for this visit. What it would change comes back as a list; it is saved when the person
     * confirms the list ("confirm"), or at once when they ticked "Auto-execute" ("auto") and nothing is deleted.
     * "undo" takes the last command back. This action runs outside of AuthorizeCrmWrite's transaction, because the AI
     * can need a minute: the copilot makes the same checks, and locks only while it saves.
     */
    public function aiCommand(
        Request $request,
        string $lead,
        string $task,
        AiConnectionStore $store,
        TenantContext $tenant,
        SiteVisitVoiceCopilot $copilot,
        AiBudget $budget,
    ): JsonResponse {
        abort_unless(AiConnectionStore::featureEnabled(), 404);
        $tenantId = $tenant->id();
        abort_unless($tenantId > 0, 403);
        $actor = $request->user();
        $copilot->authorize($actor);

        if ($request->boolean('undo')) {
            return $this->commandStep(function () use ($copilot, $lead, $task, $actor): JsonResponse {
                $section = $copilot->undo($lead, $task, $actor);

                return response()->json(['ok' => true, 'undone' => true, 'summary' => 'Undone. The remarks and questionnaires are as they were before the command.', 'redirect_url' => $this->commandUrl($lead, $task, $section)]);
            }, 'Aura could not undo this. Please try again.');
        }

        if (! app(AiCompanyControl::class)->enabled($tenantId)) {
            return response()->json(['ok' => false, 'code' => 'AI_SWITCHED_OFF', 'message' => AiCompanyControl::SWITCHED_OFF], 403);
        }
        if ($request->filled('confirm')) {
            $sealed = (string) $request->validate(['confirm' => ['required', 'string', 'max:'.SiteVisitVoiceCopilot::MAX_CONFIRM], 'tenant_id' => ['prohibited']])['confirm'];

            return $this->commandStep(fn (): JsonResponse => $this->commandAnswer($lead, $task, $copilot->confirm($lead, $task, $actor, $sealed)), 'Aura could not save this. Please try again.');
        }
        if (! app(BoqAccess::class)->allows()) {
            return response()->json(['ok' => false, 'message' => 'An active or trial workspace subscription is required to use the AI assistant.'], 403);
        }

        $validated = $request->validate([
            'command' => ['required_without:audio', 'nullable', 'string', 'max:4000'],
            'audio' => ['required_without:command', 'nullable', 'file', 'max:10240', 'mimes:mp3,wav,m4a,ogg,oga,webm,aac,mp4'],
            'auto' => ['nullable', 'boolean'],
            'tenant_id' => ['prohibited'],
        ]);

        $runtime = $store->resolveRuntime(Panel::Workspace, $tenantId);
        $refusal = $budget->refusal($tenantId, (int) $actor->id, $runtime ?? []);
        if ($refusal !== null) {
            return response()->json(['ok' => false, 'message' => $refusal], 429);
        }
        if ($runtime === null) {
            return response()->json([
                'ok' => false,
                'unconfigured' => true,
                'message' => 'Aura AI abhi connect nahi hai. Settings → AI Connect me API key enable karein.',
            ], 422);
        }

        app(AiCompanyControl::class)->count($tenantId, 1);
        $inlineAudio = null;
        if ($request->hasFile('audio')) {
            $file = $validated['audio'];
            $bytes = file_get_contents($file->getRealPath());
            if (! is_string($bytes) || $bytes === '') {
                return response()->json(['ok' => false, 'message' => 'Uploaded audio file is empty.'], 422);
            }
            $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'audio/webm');
            if ($mime === 'video/webm') {
                $mime = 'audio/webm';
            } elseif ($mime === 'video/mp4') {
                $mime = 'audio/mp4';
            }
            $inlineAudio = [
                'bytes' => $bytes,
                'mime_type' => $mime,
                'filename' => $file->getClientOriginalName() ?: 'voice-command.webm',
            ];
        }

        try {
            $plan = $copilot->plan($lead, $task, $actor, $runtime, isset($validated['command']) ? (string) $validated['command'] : null, $inlineAudio);

            return $this->commandAnswer($lead, $task, $copilot->settle($lead, $task, $actor, $plan, auto: $request->boolean('auto')));
        } catch (EntitlementDenied $e) {
            throw $e;
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => AiFailure::message($e, 'Aura AI could not execute this voice command.'),
            ], 422);
        }
    }

    /** @param  array{in_scope: bool, transcript: string, summary: string, planned: list<array{text: string, deletes: bool}>, applied: list<string>, skipped: list<string>, target_section: string, saved: bool, confirm: string|null, latency_ms: int}  $result */
    private function commandAnswer(string $lead, string $task, array $result): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'in_scope' => $result['in_scope'],
            'transcript' => $result['transcript'],
            'summary' => $result['summary'],
            'planned' => $result['planned'],
            'confirm' => $result['confirm'],
            'saved' => $result['saved'],
            'applied' => $result['applied'],
            'skipped' => $result['skipped'],
            'redirect_url' => $this->commandUrl($lead, $task, $result['target_section']),
            'latency_ms' => $result['latency_ms'],
        ]);
    }

    private function commandUrl(string $lead, string $task, string $section): string
    {
        $questionnaires = in_array($section, ['questionnaires', 'visitor_questionnaires'], true);

        return route('workspace.site-visits.show', [$lead, $task, 'section' => $questionnaires ? 'questionnaires' : 'remarks']).($questionnaires ? '#visit-questionnaires' : '#visit-remarks');
    }

    /** @param  Closure(): JsonResponse  $step */
    private function commandStep(Closure $step, string $fallback): JsonResponse
    {
        try {
            return $step();
        } catch (EntitlementDenied $e) {
            throw $e;
        } catch (Throwable $e) {
            $status = $e instanceof HttpExceptionInterface && in_array($e->getStatusCode(), [403, 404, 409], true) ? $e->getStatusCode() : 422;

            return response()->json(['ok' => false, 'message' => AiFailure::message($e, $fallback)], $status);
        }
    }
}
