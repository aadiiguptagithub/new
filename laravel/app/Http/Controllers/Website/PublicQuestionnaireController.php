<?php

namespace App\Http\Controllers\Website;

use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\QuestionnaireSubmission;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\StudioName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PublicQuestionnaireController extends Controller
{
    public function show(string $share): View
    {
        return view('website.questionnaire', ['share' => $share]);
    }

    public function fields(Request $request, string $share): JsonResponse
    {
        $record = $this->verified($request, $share);
        $alreadySubmitted = DB::table('lead_form_responses')
            ->where('tenant_id', $record->tenant_id)
            ->where('share_id', $record->id)
            ->exists();

        if ($alreadySubmitted) {
            return response()->json([
                'already_submitted' => true,
                'studio' => StudioName::of((int) $record->tenant_id),
                'title' => $record->title,
                'fields' => [],
            ]);
        }

        return response()->json([
            'already_submitted' => false,
            'studio' => StudioName::of((int) $record->tenant_id),
            'title' => $record->title,
            'fields' => $this->definitions($record),
        ]);
    }

    public function submit(Request $request, string $share, LeadFormSchema $schema, QuestionnaireSubmission $submissions): JsonResponse
    {
        $record = $this->verified($request, $share);
        $answers = $schema->answers($this->definitions($record), $request->input('answers'));
        $submissions->store($record, $answers);

        return response()->json(['received' => true]);
    }

    public function showStudio(string $studio, string $share): View
    {
        return $this->show($share);
    }

    public function fieldsStudio(Request $request, string $studio, string $share): JsonResponse
    {
        return $this->fields($request, $share);
    }

    public function submitStudio(Request $request, string $studio, string $share, LeadFormSchema $schema, QuestionnaireSubmission $submissions): JsonResponse
    {
        return $this->submit($request, $share, $schema, $submissions);
    }

    private function verified(Request $request, string $share): object
    {
        abort_unless($request->header('Origin') === $request->getSchemeAndHttpHost(), 403);
        abort_if(strlen($request->getContent()) > 131072, 413);
        $token = $request->input('token');
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 404);
        $query = DB::table('lead_questionnaire_shares as share')->join('tenants as tenant', 'tenant.id', '=', 'share.tenant_id')
            ->join('leads as lead', function ($join) {
                $join->on('lead.id', '=', 'share.lead_id')->on('lead.tenant_id', '=', 'share.tenant_id');
            })->join('lead_form_versions as version', function ($join) {
                $join->on('version.id', '=', 'share.version_id')->on('version.tenant_id', '=', 'share.tenant_id');
            })->join('lead_forms as form', 'form.id', '=', 'version.form_id')
            ->where('tenant.status', 'active')->where('form.kind', 'questionnaire')
            ->whereNull('form.archived_at')->whereNull('share.revoked_at')->where('share.expires_at', '>', now());
        $record = FriendlyUrl::where($query, $share, 'share')
            ->first(['share.id', 'share.tenant_id', 'share.public_id', 'share.version_id', 'share.token_hash',
                'lead.public_id as lead_public_id', 'version.fields', 'version.title']);
        abort_unless($record !== null && hash_equals($record->token_hash, hash('sha256', $token)), 404);

        return $record;
    }

    private function definitions(object $record): array
    {
        return json_decode($record->fields, true, flags: JSON_THROW_ON_ERROR);
    }
}
