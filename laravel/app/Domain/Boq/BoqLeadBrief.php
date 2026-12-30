<?php

namespace App\Domain\Boq;

use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the lead's handler gathered before asking for the BOQ, for the BOQ team to read: the project
 * profile and requirements, the client's questionnaire answers, and the remarks written after calls
 * and conversations. Nothing here can be changed; the lead itself is worked on in CRM & Leads.
 */
final class BoqLeadBrief
{
    /** The intake details a BOQ is built on, in reading order. Marketing and tracking fields are left out. */
    private const PROFILE = [
        'service' => 'Service', 'property_type' => 'Property type', 'property_area' => 'Property area',
        'property_address' => 'Property address', 'city' => 'City', 'budget' => 'Budget',
    ];

    /** The kinds of lead history that are a remark of the handler: a conversation note or a call outcome. */
    private const REMARK_KINDS = ['lead.conversation', 'lead.call'];

    public function __construct(private TenantContext $context) {}

    /**
     * The project profile, the requirement lines and the handler's own note on the lead.
     *
     * @return array{profile: array<string, string>, requirements: list<array{label: string|null, text: string}>, note: string|null}
     */
    public function requirements(object $lead): array
    {
        $row = DB::table('leads')->where('tenant_id', $this->context->id())->where('id', $lead->id)->first(['requirements', 'intake']);
        $intake = json_decode((string) ($row->intake ?? '{}'), true) ?: [];
        $profile = [];
        foreach (self::PROFILE as $key => $label) {
            $value = is_scalar($intake[$key] ?? null) ? trim((string) $intake[$key]) : '';
            if ($value !== '') {
                $profile[$label] = $key === 'budget' && is_numeric($value) ? '₹'.DisplayTime::formatInr((float) $value) : $value;
            }
        }
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($row->requirements ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Form answers are stored as "key: value"; anything else is a line the handler typed.
            $lines[] = preg_match('/^([^:]{1,64}):\s*(.+)$/u', $line, $pair)
                ? ['label' => Str::headline(str_replace(['_', '-'], ' ', $pair[1])), 'text' => $pair[2]]
                : ['label' => null, 'text' => $line];
        }

        return [
            'profile' => $profile,
            'requirements' => $lines,
            'note' => is_string($intake['internal_notes'] ?? null) && trim($intake['internal_notes']) !== '' ? trim($intake['internal_notes']) : null,
        ];
    }

    /**
     * The questionnaires the client or the handler filled in for this lead, newest first, each as question and answer.
     *
     * @return Collection<int, object{title: mixed, answered_at: mixed, answers: list<array{question: string, answer: string}>}&\stdClass>
     */
    public function questionnaires(object $lead, int $limit = 25): Collection
    {
        return $this->responses($lead)->latest('response.id')->limit($limit)
            ->get(['response.answers', 'response.created_at', 'version.title', 'version.fields'])
            ->map(function (object $response): object {
                $answers = json_decode((string) $response->answers, true) ?: [];
                $pairs = [];
                foreach (json_decode((string) $response->fields, true) ?: [] as $field) {
                    $answer = $answers[$field['key'] ?? ''] ?? null;
                    if ($answer !== null && $answer !== '' && $answer !== []) {
                        $pairs[] = ['question' => (string) ($field['label'] ?? $field['key']), 'answer' => is_array($answer) ? implode(', ', $answer) : (string) $answer];
                    }
                }

                return (object) ['title' => $response->title, 'answered_at' => $response->created_at, 'answers' => $pairs];
            });
    }

    /** The handler's remarks after calls and conversations, newest first, with who wrote each. */
    public function remarks(object $lead, int $perPage = 20): LengthAwarePaginator
    {
        return $this->remarkRows($lead)->leftJoin('users as author', 'author.id', '=', 'note.user_id')->latest('note.id')
            ->paginate($perPage, ['note.kind', 'note.body', 'note.details', 'note.created_at', 'author.name as author_name'], 'remarks_page')
            ->withQueryString();
    }

    /**
     * How much there is to read, for the tab labels.
     *
     * @return array{questionnaires: int, remarks: int}
     */
    public function counts(object $lead): array
    {
        return ['questionnaires' => $this->responses($lead)->count(), 'remarks' => $this->remarkRows($lead)->count()];
    }

    private function responses(object $lead): Builder
    {
        return DB::table('lead_form_responses as response')
            ->join('lead_form_versions as version', fn ($join) => $join->on('version.id', '=', 'response.version_id')->on('version.tenant_id', '=', 'response.tenant_id'))
            ->where('response.tenant_id', $this->context->id())->where('response.lead_id', $lead->id);
    }

    private function remarkRows(object $lead): Builder
    {
        return DB::table('lead_activity as note')->where('note.tenant_id', $this->context->id())->where('note.lead_id', $lead->id)
            ->whereIn('note.kind', self::REMARK_KINDS);
    }
}
