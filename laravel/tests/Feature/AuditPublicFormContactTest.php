<?php

// Contact details on an existing lead and submissions from outside the studio.
//  1. A submission typed by an outsider (enquiry form, website script, website webhook, Google or Meta lead form) that
//     matches an existing lead never changes that lead's phone, email or WhatsApp number, and never fills an empty one.
//  2. What the outsider gave is kept on the lead's timeline as "New details given on the form" for the team to decide.
//  3. A new contact still becomes a lead with everything they typed.
//  4. Signed-in staff keep changing contact details as before.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\LeadIntake;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\QueuePump;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const AUDIT_CONTACT_APP = 'http://app.atelier.test';
const AUDIT_CONTACT_FORMS = 'http://forms.atelier.test';
const AUDIT_CONTACT_SOURCES = ['enquiry form', 'website script', 'website webhook', 'google lead form', 'meta lead form'];

// The client's own details, and the ones an outsider types.
const AUDIT_CONTACT_PHONE = '+919811100001';
const AUDIT_CONTACT_EMAIL = 'client@example.test';
const AUDIT_CONTACT_WHATSAPP = '+919822200001';
const AUDIT_CONTACT_NEW_PHONE = '+919811100002';
const AUDIT_CONTACT_NEW_EMAIL = 'stranger@example.test';
const AUDIT_CONTACT_NEW_WHATSAPP = '+919833300002';

/**
 * A studio that receives enquiries every way an outsider can send one: a published enquiry form, a website with the
 * capture script and its signed webhook, a Google lead form and a Meta lead form. The Owner is signed in.
 *
 * @return array<string, mixed>
 */
function auditContactStudio(TestCase $test): array
{
    $fixture = (fn () => $this->integrationFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    $website = 'https://studio-'.$tenant.'.example';
    $test->withCredentials();
    $test->withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    (fn () => $this->signIntoPanel($fixture['user']))->call($test);

    $test->post(AUDIT_CONTACT_APP.'/integrations/website/sites', ['origin' => $website, 'name' => 'Studio website'])->assertRedirect();
    $test->get(AUDIT_CONTACT_APP.'/integrations/google_ads')->assertOk();
    $test->post(AUDIT_CONTACT_APP.'/integrations/google_ads/save', [
        'customer_id' => '123-456-7890', 'form_id' => '200000000001', 'google_key' => 'audit-google-key',
    ])->assertRedirect();
    $test->get(AUDIT_CONTACT_APP.'/integrations/meta_ads')->assertOk();
    $test->post(AUDIT_CONTACT_APP.'/integrations/meta_ads/save', [
        'page_id' => '100000000000001', 'form_id' => '100000000000002', 'app_id' => '100000000000003',
        'app_secret' => 'audit-meta-app-secret', 'verify_token' => 'audit-meta-verify', 'access_token' => 'AUDIT_SYSTEM_USER_TOKEN',
    ])->assertRedirect();
    $connection = fn (string $provider): object => DB::table('integration_connections')->where('tenant_id', $tenant)->where('provider', $provider)->firstOrFail();
    $site = $connection('website');

    app(TenantContext::class)->set($tenant);
    $form = app(LeadForms::class)->publish([
        'kind' => 'lead', 'title' => 'Consultation form', 'origins' => [$website], 'theme' => 'orange',
        'fields' => app(LeadFormSchema::class)->fields("Project scope | text | required\nWhatsApp number | text"),
    ]);
    app(TenantContext::class)->clear();

    // Meta sends only a lead ID; the details are fetched from its Graph API, faked here.
    Http::fake(['https://graph.facebook.com/*/leads*' => Http::response(['data' => []]), 'https://graph.facebook.com/*' => fn () => Http::response(auditContactMetaPayload()->getArrayCopy())]);

    return [
        'tenant' => $tenant, 'fixture' => $fixture, 'owner' => $fixture['user'], 'form' => $form->public_id, 'website' => $website,
        'site_key' => $site->site_key, 'site' => $site->public_id,
        'site_secret' => app(IntegrationCredentialVault::class)->decrypt($site->credentials_encrypted)['webhook_secret'],
        'google' => $connection('google_ads')->public_id, 'meta' => $connection('meta_ads')->public_id,
    ];
}

/** The lead the faked Graph API answers with. */
function auditContactMetaPayload(): ArrayObject
{
    static $payload;

    return $payload ??= new ArrayObject;
}

/** Adds an active member with the given role to the studio. */
function auditContactMember(array $studio, string $role): object
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $id = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'user_id' => $user->id, 'role' => $role,
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (object) ['id' => $id, 'user' => $user];
}

/**
 * A lead the studio already has, saved by the Owner with the given phone, email and WhatsApp number.
 *
 * @param  array{phone?: string, email?: string, whatsapp?: string}  $contact
 */
function auditContactLead(array $studio, array $contact, ?int $handler = null): object
{
    app(TenantContext::class)->set($studio['tenant']);
    $lead = app(LeadDirectory::class)->record(array_filter([
        'name' => 'Meera Shah', 'source' => 'manual', 'phone' => $contact['phone'] ?? null, 'email' => $contact['email'] ?? null,
        'intake' => LeadIntake::encode(['whatsapp' => $contact['whatsapp'] ?? null]), 'assignee_id' => $handler,
    ]), 'manual:'.Str::uuid(), $studio['owner']->id);
    app(TenantContext::class)->clear();

    return $lead;
}

/**
 * An outsider sends the given details through one of the studio's sources.
 *
 * @param  array{phone?: string, email?: string, whatsapp?: string}  $given
 */
function auditContactSubmit(TestCase $test, array $studio, string $source, array $given): void
{
    $fields = array_filter(['name' => 'Meera Shah', 'phone' => $given['phone'] ?? null, 'email' => $given['email'] ?? null]);
    $whatsapp = $given['whatsapp'] ?? null;
    $inbound = $fields + array_filter(['whatsapp' => $whatsapp]);
    $capture = ['form_id' => 'contact-enquiry', 'page_url' => $studio['website'].'/contact', 'fields' => $inbound];

    match ($source) {
        'enquiry form' => $test->withHeaders(['Origin' => $studio['website']])->postJson(AUDIT_CONTACT_FORMS.'/widget/'.$studio['form'], $fields + [
            'consent' => '1', 'request_key' => (string) Str::uuid(), 'answers' => array_filter(['field_1' => 'Kitchen', 'field_2' => $whatsapp]),
        ])->assertCreated(),
        'website script' => $test->withHeaders(['Origin' => $studio['website']])
            ->postJson(AUDIT_CONTACT_FORMS.'/lead-capture/'.$studio['site_key'], $capture + ['request_key' => (string) Str::ulid()])
            ->assertOk()->assertJsonPath('status', 'processed'),
        'website webhook' => $test->withHeaders(['X-Atelier-Webhook-Key' => $studio['site_secret']])
            ->postJson(AUDIT_CONTACT_FORMS.'/webhooks/lead-intake/website/'.$studio['site'], $capture + ['submission_id' => (string) Str::ulid()])
            ->assertOk()->assertJsonPath('status', 'processed'),
        'google lead form' => $test->postJson(AUDIT_CONTACT_FORMS.'/webhooks/lead-intake/google-ads/'.$studio['google'], [
            'lead_id' => 'GLEAD'.Str::upper(Str::random(12)), 'form_id' => '200000000001', 'google_key' => 'audit-google-key',
            'user_column_data' => collect(['FULL_NAME' => $fields['name'], 'PHONE_NUMBER' => $given['phone'] ?? null, 'EMAIL' => $given['email'] ?? null, 'WHATSAPP_NUMBER' => $whatsapp])
                ->filter()->map(fn (string $value, string $column): array => ['column_id' => $column, 'string_value' => $value])->values()->all(),
        ])->assertOk()->assertJsonPath('status', 'processed'),
        'meta lead form' => auditContactMetaLead($test, $studio, $inbound),
    };
    $test->flushHeaders();
}

/** Meta's signed webhook announces a lead, then the queued job reads its details from the Graph API. */
function auditContactMetaLead(TestCase $test, array $studio, array $fields): void
{
    $leadgenId = '9'.random_int(10000000000000, 99999999999999);
    auditContactMetaPayload()->exchangeArray([
        'id' => $leadgenId, 'form_id' => '100000000000002',
        'field_data' => collect(['full_name' => $fields['name'], 'phone_number' => $fields['phone'] ?? null, 'email' => $fields['email'] ?? null, 'whatsapp_number' => $fields['whatsapp'] ?? null])
            ->filter()->map(fn (string $value, string $name): array => ['name' => $name, 'values' => [$value]])->values()->all(),
    ]);
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '100000000000001', 'changes' => [[
        'field' => 'leadgen', 'value' => ['leadgen_id' => $leadgenId, 'page_id' => '100000000000001', 'form_id' => '100000000000002'],
    ]]]]], JSON_THROW_ON_ERROR);
    $test->call('POST', AUDIT_CONTACT_FORMS.'/webhooks/lead-intake/meta/'.$studio['meta'], [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'audit-meta-app-secret'),
    ], $body)->assertOk()->assertJsonPath('queued', 1);
    QueuePump::run('integrations', 30);
}

/**
 * The contact details now stored on a lead, and what its latest repeat-enquiry entry says was offered.
 *
 * @return array{phone: ?string, email: ?string, whatsapp: ?string, other_phones: array, other_emails: array, offered: array, submissions: int}
 */
function auditContactState(int $leadId): array
{
    $lead = DB::table('leads')->where('id', $leadId)->firstOrFail();
    $repeat = DB::table('lead_activity')->where('lead_id', $leadId)->where('kind', 'lead.resubmitted')->orderByDesc('id')->value('details');

    return [
        'phone' => $lead->phone, 'email' => $lead->email,
        'whatsapp' => json_decode((string) ($lead->intake ?? '{}'), true)['whatsapp'] ?? null,
        'other_phones' => json_decode((string) ($lead->alternate_phones ?? '[]'), true) ?: [],
        'other_emails' => json_decode((string) ($lead->alternate_emails ?? '[]'), true) ?: [],
        'offered' => json_decode((string) ($repeat ?? '{}'), true)['contact_offered'] ?? [],
        'submissions' => (int) $lead->submission_count,
    ];
}

/** Every case below once for each outside source. */
function auditContactMatrix(array $cases): array
{
    $matrix = [];
    foreach (AUDIT_CONTACT_SOURCES as $source) {
        foreach ($cases as $name => $case) {
            $matrix[$source.' · '.$name] = [$source, ...$case];
        }
    }

    return $matrix;
}

// ── Rule 1 and 2: an outsider's details are noted, never applied ───────────────────────────────────────────────────

it('keeps the stored contact details and notes what the outsider gave', function (string $source, array $stored, array $given, array $offered, array $otherPhones, array $otherEmails) {
    $studio = auditContactStudio($this);
    $lead = auditContactLead($studio, $stored);

    auditContactSubmit($this, $studio, $source, $given);

    expect(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(1)
        ->and(auditContactState($lead->id))->toEqual([
            'phone' => $stored['phone'] ?? null, 'email' => $stored['email'] ?? null, 'whatsapp' => $stored['whatsapp'] ?? null,
            'other_phones' => $otherPhones, 'other_emails' => $otherEmails, 'offered' => $offered, 'submissions' => 2,
        ]);
})->with(auditContactMatrix([
    // name => [stored on the lead, typed by the outsider, noted on the timeline, alternate phones, alternate emails]
    'another WhatsApp number for a lead that has one' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_WHATSAPP], ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP],
        ['whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP], [], [],
    ],
    'a WhatsApp number for a lead that has none' => [
        ['phone' => AUDIT_CONTACT_PHONE], ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP],
        ['whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP], [], [],
    ],
    'an email for a lead that has none' => [
        ['phone' => AUDIT_CONTACT_PHONE], ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL],
        ['email' => AUDIT_CONTACT_NEW_EMAIL], [], [AUDIT_CONTACT_NEW_EMAIL],
    ],
    'another email for a lead that has one' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL], ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL],
        ['email' => AUDIT_CONTACT_NEW_EMAIL], [], [AUDIT_CONTACT_NEW_EMAIL],
    ],
    'another phone for a lead found by its email' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL], ['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_EMAIL],
        ['phone' => AUDIT_CONTACT_NEW_PHONE], [AUDIT_CONTACT_NEW_PHONE], [],
    ],
    'a phone for a lead that has only an email' => [
        ['email' => AUDIT_CONTACT_EMAIL], ['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_EMAIL],
        ['phone' => AUDIT_CONTACT_NEW_PHONE], [AUDIT_CONTACT_NEW_PHONE], [],
    ],
    'a new email and a new WhatsApp number together' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_WHATSAPP], ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP],
        ['email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP], [], [AUDIT_CONTACT_NEW_EMAIL],
    ],
    'the same details again: nothing to note' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP], ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP],
        [], [], [],
    ],
    'the stored WhatsApp number written another way: nothing to note' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => '9822200001'], ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => '+91 98222 00001'],
        [], [], [],
    ],
]));

it('does not note the same alternate twice when the outsider repeats the submission', function (string $source) {
    $studio = auditContactStudio($this);
    $lead = auditContactLead($studio, ['phone' => AUDIT_CONTACT_PHONE]);
    $given = ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP];

    auditContactSubmit($this, $studio, $source, $given);
    auditContactSubmit($this, $studio, $source, $given);

    // The email is already listed as an alternate; the WhatsApp number is still not on the lead, so it is noted again.
    expect(auditContactState($lead->id))->toEqual([
        'phone' => AUDIT_CONTACT_PHONE, 'email' => null, 'whatsapp' => null, 'other_phones' => [], 'other_emails' => [AUDIT_CONTACT_NEW_EMAIL],
        'offered' => ['whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP], 'submissions' => 3,
    ]);
})->with(AUDIT_CONTACT_SOURCES);

it('shows the offered details on the lead timeline for the team to decide', function (string $source, array $given, array $shown, array $hidden) {
    $studio = auditContactStudio($this);
    $lead = auditContactLead($studio, ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP]);

    auditContactSubmit($this, $studio, $source, $given);

    $page = $this->get(AUDIT_CONTACT_APP.'/leads/'.DB::table('leads')->where('id', $lead->id)->value('url_reference'))->assertOk();
    foreach ($shown as $text) {
        $page->assertSeeText($text);
    }
    foreach ($hidden as $text) {
        $page->assertDontSeeText($text);
    }
})->with(auditContactMatrix([
    // name => [typed by the outsider, text on the page, text not on the page]
    'a WhatsApp number' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP],
        ['New details given on the form (not applied to this lead):', 'WhatsApp number '.AUDIT_CONTACT_NEW_WHATSAPP], [],
    ],
    'an email' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL],
        ['New details given on the form (not applied to this lead):', 'Email '.AUDIT_CONTACT_NEW_EMAIL], ['WhatsApp number '.AUDIT_CONTACT_NEW_WHATSAPP],
    ],
    'a phone' => [
        ['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_EMAIL],
        ['New details given on the form (not applied to this lead):', 'Phone '.AUDIT_CONTACT_NEW_PHONE], [],
    ],
    'nothing new' => [
        ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP],
        ['Repeat enquiry received'], ['New details given on the form'],
    ],
]));

it('never lets a submission to one studio touch the lead of another studio', function (string $source) {
    $other = auditContactStudio($this);
    $lead = auditContactLead($other, ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_WHATSAPP]);
    $studio = auditContactStudio($this);

    auditContactSubmit($this, $studio, $source, ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP]);

    expect(auditContactState($lead->id))->toEqual([
        'phone' => AUDIT_CONTACT_PHONE, 'email' => null, 'whatsapp' => AUDIT_CONTACT_WHATSAPP, 'other_phones' => [], 'other_emails' => [], 'offered' => [], 'submissions' => 1,
    ])->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(1);
})->with(AUDIT_CONTACT_SOURCES);

// ── Rule 3: a new contact is saved in full ──────────────────────────────────────────────────────────────────────────

it('saves everything a new contact typed as a new lead', function (string $source, array $given) {
    $studio = auditContactStudio($this);
    $existing = auditContactLead($studio, ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP]);

    auditContactSubmit($this, $studio, $source, $given);

    $new = DB::table('leads')->where('tenant_id', $studio['tenant'])->where('id', '<>', $existing->id)->sole();
    expect(auditContactState($new->id))->toEqual([
        'phone' => $given['phone'] ?? null, 'email' => $given['email'] ?? null, 'whatsapp' => $given['whatsapp'] ?? null,
        'other_phones' => [], 'other_emails' => [], 'offered' => [], 'submissions' => 1,
    ])->and(auditContactState($existing->id)['submissions'])->toBe(1);
})->with(auditContactMatrix([
    'phone, email and WhatsApp number' => [['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP]],
    'phone and WhatsApp number' => [['phone' => AUDIT_CONTACT_NEW_PHONE, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP]],
    'phone and email' => [['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL]],
    'email only' => [['email' => AUDIT_CONTACT_NEW_EMAIL]],
]));

// ── Rule 4: signed-in staff still change contact details ────────────────────────────────────────────────────────────

it('lets signed-in staff update a matching lead when they save an enquiry for the same contact', function (string $role, bool $handlesLead, int $status, array $expected) {
    $studio = auditContactStudio($this);
    $member = $role === 'owner' ? (object) ['id' => null, 'user' => $studio['owner']] : auditContactMember($studio, $role);
    $lead = auditContactLead($studio, ['phone' => AUDIT_CONTACT_PHONE, 'whatsapp' => AUDIT_CONTACT_WHATSAPP], $handlesLead ? $member->id : null);
    $this->signIntoPanel($member->user);

    $this->post(AUDIT_CONTACT_APP.'/leads', [
        'name' => 'Meera Shah', 'phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'source' => 'manual',
        'intake' => ['whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP], 'request_key' => (string) Str::uuid(),
    ])->assertStatus($status);

    expect(array_intersect_key(auditContactState($lead->id), $expected))->toEqual($expected);
})->with([
    // role, handles the lead, response, what the lead holds afterwards
    'Owner' => ['owner', false, 302, ['email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP, 'other_emails' => [], 'offered' => [], 'submissions' => 2]],
    'Manager' => ['manager', false, 302, ['email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP, 'other_emails' => [], 'offered' => [], 'submissions' => 2]],
    'Sales on their own lead' => ['sales', true, 302, ['email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP, 'other_emails' => [], 'offered' => [], 'submissions' => 2]],
    'Sales on a lead they do not handle: refused' => ['sales', false, 409, ['email' => null, 'whatsapp' => AUDIT_CONTACT_WHATSAPP, 'other_emails' => [], 'offered' => [], 'submissions' => 1]],
]);

it('lets signed-in staff edit the contact details on the lead itself', function (string $role, bool $handlesLead, int $status, array $expected) {
    $studio = auditContactStudio($this);
    $member = $role === 'owner' ? (object) ['id' => null, 'user' => $studio['owner']] : auditContactMember($studio, $role);
    $lead = auditContactLead($studio, ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP], $handlesLead ? $member->id : null);
    $this->signIntoPanel($member->user);

    $this->patchJson(AUDIT_CONTACT_APP.'/leads/'.$lead->public_id.'/profile', [
        'name' => 'Meera Shah', 'phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL,
        'intake' => ['whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP], 'revision' => $lead->revision,
    ])->assertStatus($status);

    expect(array_intersect_key(auditContactState($lead->id), $expected))->toEqual($expected);
})->with([
    // role, handles the lead, response, what the lead holds afterwards
    'Owner' => ['owner', false, 200, ['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP]],
    'Manager' => ['manager', false, 200, ['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP]],
    'Sales on their own lead' => ['sales', true, 200, ['phone' => AUDIT_CONTACT_NEW_PHONE, 'email' => AUDIT_CONTACT_NEW_EMAIL, 'whatsapp' => AUDIT_CONTACT_NEW_WHATSAPP]],
    'Sales on a lead they do not handle: refused' => ['sales', false, 403, ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP]],
    'Estimator: refused' => ['estimator', false, 403, ['phone' => AUDIT_CONTACT_PHONE, 'email' => AUDIT_CONTACT_EMAIL, 'whatsapp' => AUDIT_CONTACT_WHATSAPP]],
]);
