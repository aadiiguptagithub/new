<?php

namespace App\Domain\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The Instant Forms of a Facebook page: reading them from Meta and keeping their question mapping. */
final class MetaForms
{
    /** Asked for in this order: some accounts refuse the longer lists. */
    private const FIELDS = [
        'id,name,status,leads_count,locale,created_time,questions',
        'id,name,status,leads_count,questions',
        'id,name,status,leads_count',
    ];

    /**
     * Name, status and lead total of every form of a page: one small request for up to 100 forms.
     *
     * @return array{forms: array<int|string, array{name: string, status: string, count: ?int}>, trouble: ?array{kind: string, message: string}}
     */
    public static function totals(string $pageId, string $token): array
    {
        $forms = [];
        $url = MetaGraph::url($pageId, 'leadgen_forms');
        $query = ['fields' => self::FIELDS[2], 'limit' => 100];
        try {
            for ($step = 0; $step < 10 && $url !== ''; $step++) {
                $request = MetaGraph::client($token, 10);
                $response = $step === 0 ? $request->get($url, $query) : $request->get($url);
                if (! $response->successful() || ! is_array($response->json('data'))) {
                    return ['forms' => $forms, 'trouble' => MetaGraph::trouble($response)];
                }
                foreach ($response->json('data') as $form) {
                    if (is_array($form) && ! empty($form['id'])) {
                        $forms[(string) $form['id']] = [
                            'name' => trim((string) ($form['name'] ?? '')),
                            'status' => strtoupper((string) ($form['status'] ?? 'ACTIVE')),
                            'count' => isset($form['leads_count']) ? (int) $form['leads_count'] : null,
                        ];
                    }
                }
                $url = MetaGraph::nextPage($response);
            }
        } catch (ConnectionException $exception) {
            return ['forms' => $forms, 'trouble' => MetaGraph::unreachable($exception)];
        }

        return ['forms' => $forms, 'trouble' => null];
    }

    /**
     * Every form of a page with its questions, on top of what is already saved. A form seen for the first time
     * is captured from the start; a form that was switched off stays off.
     *
     * @param  array<int|string, array<string, mixed>>  $saved
     * @return array<int|string, array<string, mixed>>
     */
    public static function read(int $tenantId, int $connectionId, string $pageId, string $token, array $saved): array
    {
        $url = MetaGraph::url($pageId, 'leadgen_forms');
        for ($step = 0; $step < 10 && $url !== ''; $step++) {
            if ($step === 0) {
                foreach (self::FIELDS as $fields) {
                    $response = MetaGraph::client($token)->get($url, ['fields' => $fields, 'limit' => 100]);
                    if ($response->status() !== 400 || MetaGraph::trouble($response)['kind'] !== 'other') {
                        break;
                    }
                }
            } else {
                $response = MetaGraph::client($token)->get($url);
            }
            if (! $response->successful() || ! is_array($response->json('data'))) {
                break;
            }
            foreach ($response->json('data') as $form) {
                if (! is_array($form) || empty($form['id'])) {
                    continue;
                }
                $id = (string) $form['id'];
                $old = is_array($saved[$id] ?? null) ? $saved[$id] : [];
                $questions = is_array($old['questions'] ?? null) ? $old['questions'] : [];
                foreach (is_array($form['questions'] ?? null) ? $form['questions'] : [] as $question) {
                    if (is_array($question) && ! empty($question['key'])) {
                        $questions[(string) $question['key']] = trim((string) ($question['label'] ?? '')) ?: (string) $question['key'];
                    }
                }
                $saved[$id] = [
                    'id' => $id,
                    'name' => trim((string) ($form['name'] ?? '')) ?: 'Instant Form · '.$id,
                    'status' => strtoupper((string) ($form['status'] ?? 'ACTIVE')),
                    'leads_count' => (int) ($form['leads_count'] ?? 0),
                    'locale' => (string) ($form['locale'] ?? ($old['locale'] ?? '')),
                    'created_time' => (string) ($form['created_time'] ?? ($old['created_time'] ?? '')),
                    'capture' => (bool) ($old['capture'] ?? true),
                    'questions' => $questions,
                ];
                self::saveMapping($tenantId, $connectionId, $saved[$id]);
            }
            $url = MetaGraph::nextPage($response);
        }

        return $saved;
    }

    /** Keeps the form's mapping row in step with its capture switch, so a lead is never skipped by an old "paused". */
    public static function switchMapping(int $tenantId, int $connectionId, string $formId, bool $on): void
    {
        DB::table('integration_form_mappings')->where('tenant_id', $tenantId)->where('connection_id', $connectionId)
            ->where('external_form_id', $formId)->update(['status' => $on ? 'creating_leads' : 'paused', 'updated_at' => now()]);
    }

    /**
     * Every question of the form gets a place on the lead. What is already mapped stays as it is.
     *
     * @param  array<string, mixed>  $form
     */
    private static function saveMapping(int $tenantId, int $connectionId, array $form): void
    {
        $questions = $form['questions'] ?: ['full_name' => 'Full name', 'phone_number' => 'Phone number', 'email' => 'Email'];
        $mappings = DB::table('integration_form_mappings')->where('tenant_id', $tenantId)->where('connection_id', $connectionId);
        $row = (clone $mappings)->where('external_form_id', $form['id'])->first();
        $values = [
            'form_name' => Str::limit($form['name'], 140, ''),
            'status' => $form['capture'] ? 'creating_leads' : 'paused',
            'field_map' => json_encode(IntegrationCatalog::mapFields($questions, json_decode((string) ($row->field_map ?? ''), true) ?: []), JSON_THROW_ON_ERROR),
            'sample_payload' => json_encode((json_decode((string) ($row->sample_payload ?? ''), true) ?: []) + $questions, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ];
        if ($row !== null) {
            (clone $mappings)->where('id', $row->id)->update($values);

            return;
        }
        // Another request may add the same form at this very moment: the first one wins.
        DB::table('integration_form_mappings')->insertOrIgnore($values + [
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'connection_id' => $connectionId,
            'external_form_id' => $form['id'], 'version' => 1, 'created_at' => now(),
        ]);
    }
}
