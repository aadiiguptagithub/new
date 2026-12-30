<?php

namespace App\Domain\Crm;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class QuestionnaireSubmission
{
    public function __construct(private LeadDirectory $leads, private TenantContext $context) {}

    public function store(object $share, array $answers): void
    {
        $this->context->set((int) $share->tenant_id);
        try {
            DB::transaction(function () use ($share, $answers): void {
                $lead = $this->leads->find($share->lead_public_id, lock: true);
                DB::table('lead_questionnaire_shares')->where('tenant_id', $share->tenant_id)->where('id', $share->id)
                    ->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
                $fingerprint = hash('sha256', json_encode($answers, JSON_THROW_ON_ERROR));
                $prior = DB::table('lead_form_responses')->where('tenant_id', $share->tenant_id)->where('share_id', $share->id)->first(['fingerprint']);
                if ($prior !== null) {
                    if (! hash_equals($prior->fingerprint, $fingerprint)) {
                        throw new PlanConflict('This questionnaire has already been answered.');
                    }

                    return;
                }
                DB::table('lead_form_responses')->insert([
                    'tenant_id' => $share->tenant_id, 'lead_id' => $lead->id, 'version_id' => $share->version_id, 'share_id' => $share->id,
                    'submission_key' => hash('sha256', 'questionnaire:'.$share->public_id), 'fingerprint' => $fingerprint,
                    'answers' => json_encode($answers, JSON_THROW_ON_ERROR),
                    // The app clock (UTC), never the database default: the server's own time zone may differ.
                    'created_at' => now(),
                ]);
                $this->syncPinnedSiteLocation($lead, $share, $answers);
                $this->leads->activity($lead, null, 'questionnaire.received', details: ['questionnaire' => $share->title]);
            }, 3);
        } finally {
            $this->context->clear();
        }
    }

    private function syncPinnedSiteLocation(object $lead, object $share, array $answers): void
    {
        $fields = json_decode((string) ($share->fields ?? '[]'), true);
        if (! is_array($fields)) {
            return;
        }
        foreach ($fields as $field) {
            $key = $field['key'] ?? '';
            $type = $field['type'] ?? 'text';
            $label = (string) ($field['label'] ?? '');
            $rawVal = trim((string) ($answers[$key] ?? ''));
            if ($rawVal === '') {
                continue;
            }
            // Only a real address answer may replace the property address: "Site visit date" or
            // "Site area" are not addresses.
            $looksLikeAddress = in_array($type, ['text', 'textarea'], true)
                && preg_match('/\b(address|location|map link|google map)\b/i', $label) === 1;
            if ($type === 'location' || $looksLikeAddress) {
                $intake = json_decode((string) ($lead->intake ?? '{}'), true) ?: [];
                $cleanAddress = $rawVal;
                if (preg_match('/\[(-?\d{1,2}\.\d{3,8})\s*,\s*(-?\d{1,3}\.\d{3,8})\]\s*\z/', $rawVal, $m)) {
                    $lat = round((float) $m[1], 6);
                    $lng = round((float) $m[2], 6);
                    if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
                        $intake['property_lat'] = $lat;
                        $intake['property_lng'] = $lng;
                    }
                    $stripped = trim(substr($rawVal, 0, -strlen($m[0])));
                    if ($stripped !== '') {
                        $cleanAddress = $stripped;
                    }
                }
                $intake['property_address'] = mb_substr($cleanAddress, 0, 240);
                DB::table('leads')
                    ->where('tenant_id', $lead->tenant_id)
                    ->where('id', $lead->id)
                    ->update(['intake' => json_encode($intake, JSON_THROW_ON_ERROR), 'revision' => DB::raw('revision + 1'), 'updated_at' => now()]);
                break;
            }
        }
    }
}
