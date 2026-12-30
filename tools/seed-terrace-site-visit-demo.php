<?php

declare(strict_types=1);

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$options = getopt('', ['apply']);
$connection = DB::connection()->getConfig();
if (PHP_SAPI !== 'cli' || ! app()->environment('local') || DB::connection()->getDatabaseName() !== 'atelier_local'
    || ! in_array($connection['host'], ['127.0.0.1', 'localhost'], true) || (int) $connection['port'] !== 3307) {
    throw new RuntimeException('This demo script requires the local atelier_local MySQL database.');
}
$tenant = DB::table('tenants')->where('public_id', '01M8TZT12WQ4DAD1SQPQXFKN9X')->where('status', 'active')->firstOrFail();
$lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('public_id', '01MA90MER1VAKA40JMETAKE73H')
    ->where('name', '[Demo] Terrace Studio')->firstOrFail();
$scope = fn () => DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->where('kind', 'site_visit');
$ids = ['01MAKVTH57TA09GT44PWARA8XQ', '01MAKTSNGBHTBRCHH4W9JXY55J', '01MAKQ6Y854XFVF92GFBKEH4PA'];
$tasks = $scope()->whereIn('public_id', $ids)->get()->keyBy('public_id');
if ($tasks->count() !== 3) {
    throw new RuntimeException('Expected three known Terrace Studio demo visits. No records changed.');
}
$visitor = DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
    ->where('member.tenant_id', $tenant->id)->where('member.status', 'active')->where('user.status', 'active')
    ->where('member.role', 'site_visitor')->where('user.name', 'Site Visitor Demo')->firstOrFail(['member.id', 'user.id as user_id', 'user.name']);
$owner = DB::table('memberships')->where('tenant_id', $tenant->id)->where('status', 'active')->where('role', 'owner')->orderBy('id')->firstOrFail();
$summary = ['client' => $lead->name, 'existing_visits' => $scope()->count(), 'visits_to_enrich' => 3, 'fictional_contact' => 'terrace.studio@example.test'];
if (! array_key_exists('apply', $options)) {
    echo json_encode($summary + ['mode' => 'preview; pass --apply to populate'], JSON_PRETTY_PRINT).PHP_EOL;
    exit(0);
}
$backup = __DIR__.'/../.tools/terrace-site-visit-before.json';
if (! file_exists($backup)) {
    file_put_contents($backup, json_encode(['lead' => $lead, 'visits' => $tasks->values()->all()], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}
app(TenantContext::class)->set((int) $tenant->id);
$result = DB::transaction(function () use ($tenant, $lead, $scope, $ids, $visitor, $owner): array {
    DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->firstOrFail();
    DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead->id)->lockForUpdate()->firstOrFail();
    $at = fn (string $value) => CarbonImmutable::parse($value, 'Asia/Kolkata')->utc();
    $address = 'Demo Apartment 4B, Sample Heights, Kalyani Nagar, Pune 411006';
    DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $lead->id)->update([
        'email' => 'terrace.studio@example.test', 'phone' => '+1 202-555-0147', 'phone_normalized' => '12025550147',
        'requirements' => "Fictional UI demo client. Contact: Aarav Mehta.\n2 BHK apartment, 1,250 sq ft; living / dining room, modular kitchen and master bedroom storage.\nBudget: INR 12,50,000 including finishes and lighting. Preferred style: warm contemporary, oak laminate and ivory walls.\nFamily of three; retain the existing sofa and dining table. Child-safe corners and easy-clean finishes required.\nTarget handover: 15 February 2027. Site access: weekdays 10 am-6 pm, lift available; noisy work after 11 am.\nSite: ".$address.".\nThe phone number and email are fictional demo contacts; do not contact.",
        'updated_at' => now(), 'revision' => DB::raw('revision + 1'),
    ]);
    $forms = app(LeadForms::class);
    $schema = app(LeadFormSchema::class);
    $publish = function (string $title, string $definition) use ($forms, $schema): object {
        return $forms->owned()->where('form.kind', 'questionnaire')->where('version.title', $title)->first()
            ?? $forms->publish(['kind' => 'questionnaire', 'title' => $title, 'fields' => $schema->fields($definition),
                'questionnaire_for_leads' => true, 'questionnaire_for_site_visits' => true]);
    };
    $survey = $publish('[Demo] Terrace room measurements', "Room / zone | text\nMeasured floor area (sq ft) | number\nCeiling height (ft) | number\nWall and moisture condition | textarea\nFinish preference | select | | Oak laminate, Walnut veneer, Matte acrylic\nNext inspection date | date");
    $materials = $publish('[Demo] Terrace materials and lighting', "Kitchen shutter finish | select | | Matte ivory, Oak laminate, Walnut veneer\nCountertop and backsplash | textarea\nLighting temperature | select | | Warm 3000K, Neutral 4000K, Cool 6000K\nClient approval notes | textarea");
    $brief = $publish('[Demo] Terrace client design brief', "Property and area | text\nRooms in scope | textarea\nTarget budget | number\nPreferred style and must-haves | textarea\nTarget handover | date");
    $responseKey = hash('sha256', 'terrace-ui-v1-client-brief');
    DB::table('lead_form_responses')->insertOrIgnore([
        'tenant_id' => $tenant->id, 'lead_id' => $lead->id, 'version_id' => $brief->version_id,
        'submission_key' => $responseKey, 'fingerprint' => $responseKey,
        'answers' => json_encode(['field_1' => '2 BHK apartment - 1,250 sq ft', 'field_2' => 'Living / dining, modular kitchen, master bedroom wardrobes',
            'field_3' => '1250000', 'field_4' => 'Warm contemporary; oak, ivory and brass; retain sofa; child-safe storage.', 'field_5' => '2027-02-15'], JSON_THROW_ON_ERROR),
        'created_at' => $at('2026-12-20 17:30'),
    ]);
    $pendingKey = hash('sha256', 'terrace-ui-v1-materials-pending');
    if (! DB::table('lead_questionnaire_shares')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->where('call_reference', $pendingKey)->exists()) {
        DB::table('lead_questionnaire_shares')->insert([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'lead_id' => $lead->id, 'version_id' => $materials->version_id,
            'call_reference' => $pendingKey, 'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => $at('2027-01-15 18:00'), 'created_at' => $at('2026-12-24 16:00'),
        ]);
    }
    $scenarios = [
        ['id' => $ids[0], 'title' => '[Demo] Initial survey and design brief', 'schedule' => '2026-12-21 10:00', 'start' => '2026-12-21 10:05', 'end' => '2026-12-21 11:20',
            'review' => 'approved', 'notes' => 'Meet the client, inspect all rooms, confirm scope and access, and capture initial measurements.',
            'remarks' => 'Initial survey completed with the client. Living / dining measured at 12 x 15 ft; kitchen 8 x 10 ft. Retain the sofa and dining table. No structural alterations proposed.',
            'observation' => 'Client prefers warm lighting and concealed storage. Protect the existing flooring during execution. Society work hours confirmed.',
            'answers' => ['Living / dining', '180', '10', 'Minor plaster repair on the north wall; no active seepage observed.', 'Oak laminate', '2026-12-24']],
        ['id' => $ids[1], 'title' => '[Demo] Detailed measurements and services check', 'schedule' => '2026-12-24 14:30', 'start' => '2026-12-24 14:35', 'end' => '2026-12-24 16:10',
            'review' => 'pending', 'notes' => 'Verify kitchen cabinetry dimensions, electrical point locations, plumbing offsets and bedroom wardrobe clearances.',
            'remarks' => 'Detailed measurements and service checks completed. Kitchen base run: 10 ft 6 in; wardrobe niche: 7 ft 8 in wide x 9 ft high. Two additional sockets required near the worktop. Design team to verify the refrigerator opening before drawings.',
            'observation' => 'Water inlet is 18 in from the east corner. Keep a 3 ft clear walkway. North wall plaster needs patching before the final finish.',
            'answers' => ['Kitchen and master bedroom', '230', '9.5', 'Kitchen service wall needs local plaster repair. Plumbing lines require pressure testing.', 'Oak laminate', '2026-12-28']],
        ['id' => $ids[2], 'title' => '[Demo] Materials selection and layout sign-off', 'schedule' => '2026-12-28 11:00', 'start' => null, 'end' => null,
            'review' => null, 'notes' => 'Bring oak and ivory laminate samples, quartz samples and 3000K lighting options. Review the kitchen layout and wardrobe internals with the client.',
            'remarks' => null, 'observation' => 'Preparation: sample kit reserved; updated floor plan and electrical point list ready. Client requested a 45-minute materials discussion.',
            'answers' => []],
    ];
    $links = [];
    foreach ($scenarios as $index => $scenario) {
        $task = $scope()->where('public_id', $scenario['id'])->lockForUpdate()->firstOrFail();
        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $seedKey = 'terrace-ui-v1-visit-'.$index;
        $existing = collect($report['visitor_questionnaires'] ?? [])->firstWhere('demo_seed', $seedKey);
        $template = $index === 2 ? $materials : $survey;
        $fields = array_map(fn ($field) => array_replace($field, ['required' => false]), json_decode($template->fields, true, flags: JSON_THROW_ON_ERROR));
        $stamp = $at($scenario['end'] ?? '2026-12-25 10:00')->toIso8601String();
        if ($existing === null) {
            $report['visitor_questionnaires'][] = ['id' => (string) Str::ulid(), 'demo_seed' => $seedKey, 'title' => $template->title,
                'questions' => array_column($fields, 'label'), 'fields' => $fields, 'answers' => $scenario['answers'],
                'author_id' => $visitor->user_id, 'author_name' => $visitor->name, 'created_at' => $stamp, 'updated_at' => $stamp,
                'revision' => 1, 'template_id' => $template->public_id, 'template_revision' => $template->revision];
        }
        if (collect($report['visitor_remarks'] ?? [])->firstWhere('demo_seed', $seedKey) === null) {
            $report['visitor_remarks'][] = ['id' => (string) Str::ulid(), 'demo_seed' => $seedKey, 'body' => $scenario['observation'],
                'author_id' => $visitor->user_id, 'author_name' => $visitor->name, 'created_at' => $stamp, 'updated_at' => $stamp, 'revision' => 1];
        }
        $report['remarks'] = $scenario['remarks'];
        $start = $scenario['start'] === null ? null : $at($scenario['start']);
        $end = $scenario['end'] === null ? null : $at($scenario['end']);
        $scope()->where('id', $task->id)->update([
            'title' => $scenario['title'], 'location' => $address, 'assignee_id' => $visitor->id, 'starts_at' => $at($scenario['schedule']),
            'notes' => $scenario['notes'], 'state' => $end === null ? 'open' : 'complete', 'visit_status_id' => null,
            'visit_started_at' => $start, 'visit_submitted_at' => $end, 'finished_at' => $end,
            'visit_duration_seconds' => $start === null ? null : (int) $start->diffInSeconds($end),
            'visit_review_state' => $scenario['review'], 'visit_reviewed_at' => $scenario['review'] === 'approved' ? $at('2026-12-21 15:00') : null,
            'visit_reviewed_by' => $scenario['review'] === 'approved' ? $owner->user_id : null,
            'visit_review_remarks' => $scenario['review'] === 'approved' ? 'Survey checked. Scope and room sizes accepted; proceed with detailed drawings.' : null,
            'visit_report' => json_encode($report, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
        $links[] = ['title' => $scenario['title'], 'state' => $end === null ? 'scheduled' : $scenario['review'],
            'url' => 'http://app.atelier.test:8000/site-visits/demo-terrace-studio/'.$scenario['id']];
    }
    foreach ([
        ['lead.conversation', 'Client confirmed an INR 12.5 lakh budget for living / dining, kitchen and master bedroom storage. Prefer oak and ivory; retain existing furniture.', '2026-12-20 17:45'],
        ['lead.call', 'Materials review confirmed for 28 December at 11 am. Bring physical laminate and quartz samples. Send the updated layout to the design team for internal review.', '2026-12-24 17:00'],
    ] as $index => [$kind, $body, $date]) {
        $key = 'terrace-ui-v1-crm-'.$index;
        if (! DB::table('lead_activity')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->where('details->demo_seed', $key)->exists()) {
            DB::table('lead_activity')->insert(['tenant_id' => $tenant->id, 'lead_id' => $lead->id, 'user_id' => $owner->user_id,
                'kind' => $kind, 'body' => $body, 'details' => json_encode(['demo_seed' => $key, 'channel' => 'phone'], JSON_THROW_ON_ERROR), 'created_at' => $at($date)]);
        }
    }

    return ['visits' => $links, 'total_history' => $scope()->count(), 'client_responses' => 1, 'pending_questionnaires' => 1];
}, 3);
app(TenantContext::class)->clear();
echo json_encode($summary + $result + ['mode' => 'populated; existing files and other visits preserved'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
